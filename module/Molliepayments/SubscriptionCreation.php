<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Molliepayments\Support\Timestamps;
use Box\Mod\Order\Entity\Order;
use Mollie\Api\Http\Data\Date;
use Mollie\Api\Http\Data\Money;
use Mollie\Api\Http\Requests\CancelSubscriptionRequest;
use Mollie\Api\Http\Requests\CreateSubscriptionRequest;
use Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest;
use Mollie\Api\Http\Requests\GetSubscriptionRequest;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Payment;
use Mollie\Api\Resources\Subscription;

/** @internal Called with the attempt lock and verified Customer lease held. */
final class SubscriptionCreation
{
    public function __construct(private readonly \Pimple\Container $di, private readonly AttemptRepository $attempts)
    {
    }

    public function register(array $attempt, PayGateway $gateway, Order $order, array $mapping, MollieApiClient $client, array $request, \Closure $recheck): void
    {
        if ($this->attempts->connection->isTransactionActive() || !$gateway->isTestMode() || $mapping['environment'] !== 'test') {
            throw new \Payment_Exception('Subscription creation requires a committed Test context.');
        }
        $id = $attempt['id'];
        $request += [
            'customer' => $mapping['customer_id'],
            'profile' => $mapping['profile_id'],
            'description' => 'Renewal for order #' . $order->getId(),
            'metadata' => ['subscription_attempt' => $id,
                'invoice_id' => (string) $attempt['invoice_id'], 'order_id' => (string) $order->getId(),
                'gateway_id' => (string) $gateway->getId()],
        ];
        $encoded = json_encode($request, JSON_THROW_ON_ERROR);
        $service = $this->di['mod_service']('Invoice', 'Subscription');
        $owner = $this->di['em']->find(Client::class, (int) $attempt['client_id']);
        if ($owner instanceof Client) {
            $this->di['em']->refresh($owner);
        }
        if (!$owner instanceof Client || $owner->getCurrency() !== $request['currency']) {
            throw new \Payment_Exception('Subscription owner or currency changed.', [], 409);
        }
        if ($attempt['subscription_request'] !== null) {
            $saved = json_decode($attempt['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
            $saved += ['method' => 'creditcard'];
            ksort($saved);
            $current = $request;
            ksort($current);
            if ($attempt['error'] !== 'subscription_rejected' || $saved !== $current || $attempt['subscription_id'] !== null) {
                throw new \Payment_Exception('Subscription retry requires the original rejected request.');
            }
            $sid = $this->recoverId($client, $request);
            if ($sid !== null) {
                $this->attempts->update($id, ['subscription_id' => $sid, 'error' => null]);
                $this->recover($this->attempts->find($id), $gateway, $client);

                return;
            }
            $recheck();
            // Consume the rejected state before I/O. A crash or uncertain reply stays read-only.
            $this->attempts->update($id, ['error' => null]);
        } else {
            $recheck();
            // The native order reservation survives uncertain provider outcomes and other attempts.
            $reserved = $this->attempts->connection->executeStatement(
                'UPDATE molliepayments_attempt SET subscription_order_id = ?, subscription_request = ?, error = NULL WHERE id = ? AND subscription_request IS NULL',
                [$order->getId(), $encoded, $id],
            );
            if ($reserved !== 1) {
                return;
            }
        }

        $context = ['order_id' => $order->getId(), 'invoice_id' => $attempt['invoice_id'], 'attempt_id' => $id];
        $this->di['logger']->info('MolliePayments provider creation started for order {order_id}, invoice {invoice_id}, attempt {attempt_id}.', $context);
        $operation = 'POST';
        try {
            $client->setIdempotencyKey('subscription-mandate-' . $id);
            $remote = $client->send(new CreateSubscriptionRequest(
                customerId: $request['customer'], amount: new Money($request['currency'], $request['amount']),
                interval: $request['interval'], description: $request['description'], startDate: new Date($request['date']),
                metadata: $request['metadata'], webhookUrl: $request['webhook'], mandateId: $request['mandate'],
            ));
            $this->assertIdentity($remote, $request, false);
            $sid = $remote->id;
            $this->attempts->update($id, ['subscription_id' => $sid]);

            $operation = 'GET';
            $remote = $client->send(new GetSubscriptionRequest($request['customer'], $sid));
            $this->assertIdentity($remote, $request);
            if ($remote->id !== $sid || !$remote->isActive() || $remote->nextPaymentDate !== $request['date']) {
                throw new \UnexpectedValueException();
            }
        } catch (\Mollie\Api\Exceptions\ApiException $error) {
            $code = $error->getStatusCode();
            if ($error instanceof \Mollie\Api\Exceptions\TooManyRequestsException) {
                $this->attempts->extendSubscriptionRetry($id, $error->retryAfterSeconds ?? 0);
            }
            $body = $error->getResponse()->json();
            $classification = Support\CallbackFailure::providerReason($error);
            $rejected = $operation === 'POST' && $classification === 'provider_rejected';
            if ($rejected) {
                $this->attempts->update($id, ['error' => 'subscription_rejected', 'subscription_failure' => $classification]);
            } elseif (!Support\CallbackFailure::transient($classification)) {
                $this->attempts->blockSubscriptionRecovery($id, $classification);
            }
            $field = $body->field ?? null;
            $detail = strtolower((string) ($body->detail ?? ''));
            $reason = match (true) {
                str_contains($detail, 'mutually exclusive') && str_contains($detail, 'mandateid') && str_contains($detail, 'method') => 'The method and mandateId parameters are mutually exclusive',
                str_contains($detail, 'idempotency') => 'Idempotency conflict',
                str_contains($detail, 'webhook') => 'Webhook URL rejected',
                str_contains($detail, 'start date'), str_contains($detail, 'startdate') => 'Start date rejected',
                str_contains($detail, 'mandate') => 'Mandate rejected',
                str_contains($detail, 'method') => 'Payment method rejected',
                str_contains($detail, 'interval') => 'Interval rejected',
                str_contains($detail, 'amount') => 'Amount rejected',
                default => 'See Mollie Dashboard or support for provider detail',
            };
            $requestId = $error->getResponse()->getPsrResponse()->getHeaderLine('X-Request-Id');
            $this->di['logger']->warning('Mollie subscription {operation} for order {order_id}, invoice {invoice_id}, attempt {attempt_id}: HTTP {status}, field {field}, {outcome}. {detail}. Request ID {request_id}. {action}', [
                'operation' => $operation, ...$context,
                'status' => $code, 'field' => in_array($field, ['amount', 'amount.value', 'amount.currency', 'interval', 'description', 'startDate', 'method', 'mandateId', 'webhookUrl', 'profileId', 'testmode', 'metadata'], true) ? $field : 'unreported',
                'detail' => $reason, 'request_id' => preg_match('/^(?:req_|request_|[a-f0-9]{8}-)[a-zA-Z0-9-]{8,80}$/D', $requestId) ? $requestId : 'unreported',
                'outcome' => $rejected ? 'rejected' : 'requires verification',
                'action' => $rejected ? 'Review the reported field and provider settings.' : 'Recover by authenticated reads.',
            ]);
            throw new \Payment_Exception('Mollie subscription could not be verified. Reconcile the saved creation request before continuing.', [], 409);
        } catch (\Throwable $error) {
            $this->di['logger']->warning('Mollie subscription {operation} requires verification for order {order_id}, invoice {invoice_id}, attempt {attempt_id}. {reason}', [
                'operation' => $operation, ...$context,
                'reason' => $error instanceof \UnexpectedValueException ? 'The response did not match the saved subscription request.' : $error::class,
            ]);
            throw new \Payment_Exception('Mollie subscription could not be verified. Reconcile the saved creation request before continuing.', [], 409);
        }

        $this->di['logger']->info('MolliePayments provider creation verified for order {order_id}, invoice {invoice_id}, attempt {attempt_id}.', $context);
        if ($this->orderEnded($order->getId())) {
            $this->cancelRemote($client, $request, $sid);
            $this->attempts->update($id, ['subscription_terminated_at' => Timestamps::now(), 'error' => null]);

            return;
        }
        $this->createNative($service, $owner, $gateway, $attempt, $request, $sid);
    }

    public function recover(array $attempt, PayGateway $gateway, MollieApiClient $client): void
    {
        try {
            $request = json_decode($attempt['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
            $sid = $attempt['subscription_id'] ?? $this->recoverId($client, $request);
            if ($sid === null) {
                throw new Support\ProviderUnavailableException('Mollie has not returned a matching subscription for the saved request.', [], 503);
            }
            $remote = $this->read($client, $request, $sid);
            $this->attempts->update($attempt['id'], ['subscription_id' => $sid]);
            $attempt['subscription_id'] = $sid;
            $service = $this->di['mod_service']('Invoice', 'Subscription');
            $native = $service->getSubscriptionRepository()->findOneBy(['sid' => $sid, 'payGateway' => $gateway]);
            if ($native !== null && ($native->getRelType() !== 'invoice' || $native->getRelId() !== (int) $attempt['invoice_id']
                || $native->getClientId() !== (int) $attempt['client_id'])) {
                throw new \UnexpectedValueException();
            }
            $status = $this->nativeStatus($remote);
            $endedAtProvider = $status === 'canceled';
            if ($status !== 'canceled' && ($this->orderEnded((int) $attempt['subscription_order_id']) || $native?->getStatus() === 'canceled' || in_array($attempt['error'], ['subscription_cancellation_pending', 'subscription_cancel_expired', 'subscription_cancel_blocked'], true))) {
                $this->cancelRemote($client, $request, $sid);
                $status = 'canceled';
            }
            if ($native !== null) {
                if ($status === 'canceled') {
                    $this->confirmTermination($attempt, $native, $endedAtProvider);
                } elseif ($native->getStatus() !== $status) {
                    $service->updateStatusForGatewayLink($native->getId(), $sid, (int) $gateway->getId(), $status);
                }

                return;
            }
            if ($status === 'canceled') {
                $this->attempts->update($attempt['id'], ['subscription_terminated_at' => Timestamps::now(), 'error' => null]);

                return;
            }
            $this->assertIdentity($remote, $request);
        } catch (Support\ProviderUnavailableException $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->recoveryFailure($attempt['id'], $error);
        }
        $owner = $this->di['em']->find(Client::class, (int) $attempt['client_id']);
        if (!$owner instanceof Client || $owner->getCurrency() !== $request['currency']) {
            $this->attempts->blockSubscriptionRecovery($attempt['id'], 'integrity_check_failed');
            throw new \Payment_Exception('Subscription owner or currency changed.', [], 409);
        }
        $this->createNative($service, $owner, $gateway, $attempt, $request, $sid, $status);
    }

    public function recoveryFailure(string $id, \Throwable $error): never
    {
        if ($error instanceof Support\ProviderUnavailableException) {
            throw $error;
        }
        $reason = Support\CallbackFailure::providerReason($error);
        if (Support\CallbackFailure::transient($reason) || $error instanceof \Doctrine\DBAL\Exception\RetryableException) {
            if ($error instanceof \Mollie\Api\Exceptions\TooManyRequestsException) {
                $this->attempts->extendSubscriptionRetry($id, $error->retryAfterSeconds ?? 0);
            }
            throw Support\ProviderUnavailableException::forProvider('Mollie subscription recovery is temporarily unavailable.', $error);
        }
        $this->attempts->blockSubscriptionRecovery($id, $reason);
        throw new \Payment_Exception('Mollie subscription recovery requires review of the saved request and provider schedule.', [], 409);
    }

    public function confirmTermination(array $attempt, \Box\Mod\Invoice\Entity\Subscription $native, bool $notify, ?Payment $failure = null): void
    {
        $service = $this->di['mod_service']('Invoice', 'Subscription');
        $gatewayId = (int) $attempt['gateway_id'];
        $sid = $attempt['subscription_id'];
        if ($notify) {
            $service->finalizeCancellationFromGateway($native->getId(), $sid, $gatewayId);
        }
        $service->confirmCancellationFromGateway($native->getId(), $sid, $gatewayId);
        if ($notify) {
            (new SubscriptionNotice($this->di))->terminated($native, $attempt, $failure);
        }
        if ($attempt['subscription_terminated_at'] === null) {
            $this->attempts->update($attempt['id'], ['subscription_terminated_at' => Timestamps::now(), 'error' => null]);
        }
        RecoveryService::resolve($this->attempts->connection, 'payment', $attempt['id'], 'cancellation', 'subscription_status', 'provisioning');
    }

    private function orderEnded(int $orderId): bool
    {
        $status = $this->attempts->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$orderId]);

        return $status === false || $status === Order::STATUS_CANCELED;
    }

    public function status(array $attempt, MollieApiClient $client, bool $cancel): string
    {
        $request = json_decode($attempt['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
        $sid = $attempt['subscription_id'];
        $remote = $this->read($client, $request, $sid);
        $status = $this->nativeStatus($remote);
        if ($cancel && $status !== 'canceled') {
            $this->cancelRemote($client, $request, $sid);

            return 'canceled';
        }

        return $status;
    }

    private function cancelRemote(MollieApiClient $client, array $request, string $sid): void
    {
        $failure = null;
        try {
            $client->send(new CancelSubscriptionRequest($request['customer'], $sid));
        } catch (\Mollie\Api\Exceptions\TooManyRequestsException $error) {
            throw $error;
        } catch (\Throwable $error) {
            // A failed response can follow a successful DELETE. The GET decides the outcome.
            $failure = $error;
        }
        if ($this->nativeStatus($this->read($client, $request, $sid)) !== 'canceled') {
            throw $failure ?? new Support\ProviderUnavailableException('Mollie has not confirmed subscription cancellation.', [], 503);
        }
    }

    private function read(MollieApiClient $client, array $request, string $sid): Subscription
    {
        if (!preg_match('/^sub_[a-zA-Z0-9]{1,124}$/D', $sid) || !preg_match('/^cst_[a-zA-Z0-9_]+$/D', $request['customer'])) {
            throw new \UnexpectedValueException();
        }
        $remote = $client->send(new GetSubscriptionRequest($request['customer'], $sid));
        $this->assertIdentity($remote, $request, false);
        if ($remote->id !== $sid) {
            throw new \UnexpectedValueException();
        }

        return $remote;
    }

    private function nativeStatus(Subscription $remote): string
    {
        $status = $remote->status instanceof \BackedEnum ? $remote->status->value : $remote->status;

        return match ($status) {
            'active', 'pending', 'suspended' => $status,
            'canceled', 'completed' => 'canceled',
            default => throw new \UnexpectedValueException(),
        };
    }

    private function createNative(\Box\Mod\Invoice\ServiceSubscription $service, Client $owner, PayGateway $gateway, array $attempt, array $request, string $sid, string $status = 'active'): void
    {
        try {
            $service->create($owner, $gateway, [
                'sid' => $sid, 'status' => $status, 'period' => $request['period'],
                'currency' => $request['currency'], 'amount' => $request['amount'],
                'rel_type' => 'invoice', 'rel_id' => (int) $attempt['invoice_id'],
            ]);
        } catch (\Throwable) {
            $this->di['logger']->warning('MolliePayments native registration failed for order {order_id}, invoice {invoice_id}, attempt {attempt_id}. Recover the saved provider subscription.', ['order_id' => $attempt['subscription_order_id'] ?? $request['metadata']['order_id'] ?? null, 'invoice_id' => $attempt['invoice_id'], 'attempt_id' => $attempt['id']]);
            throw new \Payment_Exception('Native registration could not finish. Recover the saved Mollie subscription.', [], 409);
        }
        RecoveryService::resolve($this->attempts->connection, 'payment', $attempt['id'], 'provisioning');
        $this->di['logger']->info('MolliePayments native subscription registered for order {order_id}, invoice {invoice_id}, attempt {attempt_id}.', ['order_id' => $attempt['subscription_order_id'] ?? $request['metadata']['order_id'] ?? null, 'invoice_id' => $attempt['invoice_id'], 'attempt_id' => $attempt['id']]);
    }

    private function recoverId(MollieApiClient $client, array $request): ?string
    {
        $matches = [];
        $pages = Support\ProviderPages::items(
            static fn (?string $from) => $client->send(new GetPaginatedSubscriptionsRequest($request['customer'], from: $from, limit: 50)),
            '/v2/customers/' . $request['customer'] . '/subscriptions',
            'sub_',
        );
        foreach ($pages as $candidate) {
            if (($candidate->metadata->subscription_attempt ?? null) === $request['metadata']['subscription_attempt']) {
                $this->assertIdentity($candidate, $request, false);
                $matches[] = $candidate->id;
            }
        }

        if (count($matches) > 1) {
            throw new \UnexpectedValueException();
        }

        return $matches[0] ?? null;
    }

    private function assertIdentity(Subscription $remote, array $request, bool $terms = true): void
    {
        $metadata = (array) $remote->metadata;
        $expected = $request['metadata'];
        ksort($metadata);
        ksort($expected);
        if ($remote->resource !== 'subscription' || !preg_match('/^sub_[a-zA-Z0-9]{1,124}$/D', $remote->id)
            || $remote->customerId !== $request['customer'] || $remote->mode !== 'test'
            || ($remote->_links->profile->href ?? null) !== 'https://api.mollie.com/v2/profiles/' . $request['profile']
            || $metadata !== $expected) {
            throw new \UnexpectedValueException();
        }
        if ($terms && ($remote->mandateId !== $request['mandate'] || ($remote->method !== null && $remote->method !== ($request['method'] ?? 'creditcard'))
            || $remote->amount->currency !== $request['currency'] || Amount::minor($remote->amount->value) !== Amount::minor($request['amount'])
            || $remote->interval !== $request['interval'] || $remote->startDate !== $request['date']
            || $remote->webhookUrl !== $request['webhook'] || $remote->times !== null)) {
            throw new \UnexpectedValueException();
        }
    }
}

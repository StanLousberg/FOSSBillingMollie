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
use Mollie\Api\Resources\Subscription;

/** @internal Called with the attempt lock and verified Customer lease held. */
final class SubscriptionCreation
{
    public function __construct(private readonly \Pimple\Container $di, private readonly AttemptRepository $attempts)
    {
    }

    public function register(array $attempt, PayGateway $gateway, Order $order, array $mapping, MollieApiClient $client, array $request): void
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
        // The native order reservation survives uncertain provider outcomes and other attempts.
        $reserved = $this->attempts->connection->executeStatement(
            'UPDATE molliepayments_attempt SET subscription_order_id = ?, subscription_request = ? WHERE id = ? AND subscription_request IS NULL',
            [$order->getId(), $encoded, $id],
        );
        if ($reserved !== 1) {
            return;
        }

        try {
            $client->setIdempotencyKey('subscription-' . $id);
            $remote = $client->send(new CreateSubscriptionRequest(
                customerId: $request['customer'], amount: new Money($request['currency'], $request['amount']),
                interval: $request['interval'], description: $request['description'], startDate: new Date($request['date']),
                method: 'creditcard', metadata: $request['metadata'], webhookUrl: $request['webhook'], mandateId: $request['mandate'],
            ));
            $this->assertIdentity($remote, $request, false);
            $sid = $remote->id;
            $this->attempts->update($id, ['subscription_id' => $sid]);

            $remote = $client->send(new GetSubscriptionRequest($request['customer'], $sid));
            $this->assertIdentity($remote, $request);
            if ($remote->id !== $sid || !$remote->isActive() || $remote->nextPaymentDate !== $request['date']) {
                throw new \UnexpectedValueException();
            }
            $this->attempts->update($id, ['subscription_id' => $sid]);
        } catch (\Mollie\Api\Exceptions\ApiException $error) {
            $code = $error->getCode();
            if ($code >= 400 && $code < 500 && !in_array($code, [408, 409, 425, 429], true)) {
                $this->di['logger']->warning('Mollie rejected subscription creation or verification for attempt {attempt_id}. Review the Test gateway and saved enrollment.', ['attempt_id' => $id]);
            }
            throw new \Payment_Exception('Mollie subscription could not be verified. Reconcile the saved creation request before continuing.', [], 409);
        } catch (\Throwable) {
            throw new \Payment_Exception('Mollie subscription could not be verified. Reconcile the saved creation request before continuing.', [], 409);
        }

        if ($this->orderEnded($order->getId())) {
            $this->cancelRemote($client, $request, $sid);
            $this->attempts->update($id, ['subscription_terminated_at' => Timestamps::now()]);

            return;
        }
        $this->createNative($service, $owner, $gateway, $attempt, $request, $sid);
    }

    public function recover(array $attempt, PayGateway $gateway, MollieApiClient $client): void
    {
        $request = json_decode($attempt['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
        try {
            $sid = $attempt['subscription_id'] ?? $this->recoverId($client, $request);
            if ($sid === null) {
                throw new \UnexpectedValueException();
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
            if ($status !== 'canceled' && ($this->orderEnded((int) $attempt['subscription_order_id']) || $native?->getStatus() === 'canceled')) {
                $this->cancelRemote($client, $request, $sid);
                $status = 'canceled';
            }
            if ($native !== null) {
                if ($status === 'canceled') {
                    $service->confirmCancellationFromGateway($native->getId(), $sid, (int) $gateway->getId());
                    $this->attempts->update($attempt['id'], ['subscription_terminated_at' => Timestamps::now()]);
                } elseif ($native->getStatus() !== $status) {
                    $service->updateStatusForGatewayLink($native->getId(), $sid, (int) $gateway->getId(), $status);
                }

                return;
            }
            if ($status === 'canceled') {
                $this->attempts->update($attempt['id'], ['subscription_terminated_at' => Timestamps::now()]);

                return;
            }
            $this->assertIdentity($remote, $request);
        } catch (\Throwable) {
            throw new \Payment_Exception('Mollie subscription recovery requires review of the saved request and provider schedule.', [], 409);
        }
        $owner = $this->di['em']->find(Client::class, (int) $attempt['client_id']);
        if (!$owner instanceof Client || $owner->getCurrency() !== $request['currency']) {
            throw new \Payment_Exception('Subscription owner or currency changed.', [], 409);
        }
        $this->createNative($service, $owner, $gateway, $attempt, $request, $sid, $status);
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
        try {
            $client->send(new CancelSubscriptionRequest($request['customer'], $sid));
        } catch (\Throwable) {
            // A failed response can follow a successful DELETE. The GET decides the outcome.
        }
        if ($this->nativeStatus($this->read($client, $request, $sid)) !== 'canceled') {
            throw new \UnexpectedValueException();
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
        $service->create($owner, $gateway, [
            'sid' => $sid, 'status' => $status, 'period' => $request['period'],
            'currency' => $request['currency'], 'amount' => $request['amount'],
            'rel_type' => 'invoice', 'rel_id' => (int) $attempt['invoice_id'],
        ]);
        $this->di['logger']->info('MolliePayments subscription registered for invoice {invoice_id}, attempt {attempt_id}.', ['invoice_id' => $attempt['invoice_id'], 'attempt_id' => $attempt['id']]);
    }

    private function recoverId(MollieApiClient $client, array $request): ?string
    {
        $matches = [];
        foreach ($client->send(new GetPaginatedSubscriptionsRequest($request['customer'], limit: 50)) as $candidate) {
            if (($candidate->metadata->subscription_attempt ?? null) === $request['metadata']['subscription_attempt']) {
                $this->assertIdentity($candidate, $request, false);
                $matches[] = $candidate->id;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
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
        if ($terms && ($remote->mandateId !== $request['mandate'] || $remote->method !== 'creditcard'
            || $remote->amount->currency !== $request['currency'] || Amount::minor($remote->amount->value) !== Amount::minor($request['amount'])
            || $remote->interval !== $request['interval'] || $remote->startDate !== $request['date']
            || $remote->webhookUrl !== $request['webhook'] || $remote->times !== null)) {
            throw new \UnexpectedValueException();
        }
    }
}

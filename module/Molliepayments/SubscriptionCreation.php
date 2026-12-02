<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Order\Entity\Order;
use Mollie\Api\Http\Data\Date;
use Mollie\Api\Http\Data\Money;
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
        } catch (\Throwable) {
            throw new \Payment_Exception('Mollie subscription could not be verified. Reconcile the saved creation request before continuing.', [], 409);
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
            $remote = $client->send(new GetSubscriptionRequest($request['customer'], $sid));
            $this->assertIdentity($remote, $request, false);
            if ($remote->id !== $sid) {
                throw new \UnexpectedValueException();
            }
            $this->attempts->update($attempt['id'], ['subscription_id' => $sid]);
            $this->assertIdentity($remote, $request);
            if (!$remote->isActive()) {
                throw new \UnexpectedValueException();
            }
        } catch (\Throwable) {
            throw new \Payment_Exception('Mollie subscription recovery requires review of the saved request and provider schedule.', [], 409);
        }
        $service = $this->di['mod_service']('Invoice', 'Subscription');
        $owner = $this->di['em']->find(Client::class, (int) $attempt['client_id']);
        if (!$owner instanceof Client || $owner->getCurrency() !== $request['currency']) {
            throw new \Payment_Exception('Subscription owner or currency changed.', [], 409);
        }
        if ($service->getSubscriptionRepository()->findOneBy(['sid' => $sid, 'payGateway' => $gateway]) === null) {
            $this->createNative($service, $owner, $gateway, $attempt, $request, $sid);
        }
    }

    private function createNative(\Box\Mod\Invoice\ServiceSubscription $service, Client $owner, PayGateway $gateway, array $attempt, array $request, string $sid): void
    {
        $service->create($owner, $gateway, [
            'sid' => $sid, 'status' => 'active', 'period' => $request['period'],
            'currency' => $request['currency'], 'amount' => $request['amount'],
            'rel_type' => 'invoice', 'rel_id' => (int) $attempt['invoice_id'],
        ]);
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

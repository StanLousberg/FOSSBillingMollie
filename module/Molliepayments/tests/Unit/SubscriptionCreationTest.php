<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Subscription;

require_once dirname(__DIR__) . '/SubscriptionContext.php';

test('native eligibility is shared by checkout, consent and custom checkout', function (string $case): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    match ($case) {
        'combined' => mollieExtraOrder($ctx),
        'mixed' => mollieExtraOrder($ctx, null),
        'price' => $ctx->order->setPrice('20.00'),
        'interval' => [$ctx->order->setPeriod('2Y'), $ctx->item->setPeriod('2Y')],
        'active' => $ctx->services['invoice/subscription']->create($ctx->client, $ctx->gateway, [
            'sid' => 'sub_prior', 'status' => 'active', 'period' => '1M', 'currency' => 'EUR', 'amount' => '12.34',
            'rel_type' => 'invoice', 'rel_id' => $ctx->invoice->getId(),
        ]),
    };
    $ctx->invoice->setGateway($ctx->gateway);
    $ctx->em->flush();
    $notice = $ctx->payments->consentNotice($ctx->invoice->getId());
    expect($notice['can_authorize'])->toBeFalse()->and($notice['can_pay_once'])->toBeTrue();
    expect(fn () => $ctx->payments->cartCheckout($ctx->invoice->getHash(), true, $notice['consent_digest'], $notice['scope_hash']))
        ->toThrow(Payment_Exception::class, 'ineligible');
    mollieSetPaymentMode($ctx, 'recurring_only');
    expect(fn () => $ctx->payments->checkoutRoute($ctx->invoice->getId(), $ctx->gateway->getId()))
        ->toThrow(Payment_Exception::class, 'ineligible');
    mollieSetPaymentMode($ctx, 'both');
    $ctx->payments->checkoutRoute($ctx->invoice->getId(), $ctx->gateway->getId());
    expect($ctx->payload['sequenceType'])->toBe('oneoff')->and($ctx->customerRequests)->toBeEmpty();
})->with(['combined', 'mixed', 'price', 'interval', 'active']);

test('settled first payment creates one exact future subscription and registers it natively', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieWebhook($ctx);
    mollieProvisionSubscription($ctx); // Native order task is still pending.
    expect($ctx->subscriptionRequests)->toBeEmpty();
    mollieSubscriptionActivate($ctx);
    $ctx->payments->retrySubscriptionCreation(); // Runtime gate stays closed.
    expect($ctx->subscriptionRequests)->toBeEmpty();
    mollieProvisionSubscription($ctx);
    mollieProvisionSubscription($ctx);

    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET']);
    $post = $ctx->subscriptionRequests[0];
    $payload = json_decode((string) $post->getBody(), true);
    expect($post->getHeaderLine('Idempotency-Key'))->toBe('subscription-' . mollieAttempt($ctx)['id'])
        ->and($post->getUri()->getPath())->toEndWith('/customers/cst_disposable/subscriptions')
        ->and($payload['amount'])->toBe(['currency' => 'EUR', 'value' => '12.34'])
        ->and($payload['interval'])->toBe('1 month')
        ->and($payload['startDate'])->toBe($ctx->order->getExpiresAt()->format('Y-m-d'))
        ->and($payload['mandateId'])->toBe($ctx->mandateId)
        ->and($payload['method'])->toBe('creditcard')
        ->and($payload['webhookUrl'])->toBe($ctx->gatewayService->getCallbackUrl($ctx->gateway, $ctx->invoice))
        ->and($payload)->not->toHaveKeys(['testmode', 'profileId']);
    $native = $ctx->em->getRepository(Subscription::class)->findOneBy([]);
    expect($native->getSid())->toBe('sub_disposable')
        ->and($native->getClientId())->toBe($ctx->client->getId())
        ->and($native->getPayGateway()->getId())->toBe($ctx->gateway->getId())
        ->and($native->getRelId())->toBe($ctx->invoice->getId())
        ->and($native->getRelType())->toBe('invoice')
        ->and($native->getStatus())->toBe('active')
        ->and($native->getCurrency())->toBe('EUR')
        ->and($native->getAmount())->toBe('12.34')
        ->and($native->getPeriod())->toBe('1M')
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1)
        ->and((int) $ctx->db->fetchOne("SELECT COUNT(*) FROM client_balance WHERE type = 'transaction'"))->toBe(1);
});

test('missing or invalid mandate, unsafe date or changed context prevents creating a schedule', function (string $case): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    match ($case) {
        'missing' => $ctx->mandateId = null,
        'invalid' => $ctx->mandateStatus = 'invalid',
        'date' => $ctx->order->setExpiresAt(mollieSubscriptionDate($ctx->order, 'setExpiresAt', 'yesterday')),
        'gateway' => $ctx->gateway->setGateway('Custom'),
        'mode' => $ctx->gateway->setTestMode(false),
        'currency' => $ctx->client->setCurrency('USD'),
    };
    $ctx->em->flush();
    if (in_array($case, ['gateway', 'mode', 'currency'], true)) {
        expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class);
    } else {
        mollieProvisionSubscription($ctx);
    }
    expect($ctx->subscriptionRequests)->toBeEmpty()->and(mollieAttempt($ctx)['subscription_request'])->toBeNull();
})->with(['missing', 'invalid', 'date', 'gateway', 'mode', 'currency']);

test('a lost subscription response is recovered via authenticated list and get without a second post', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx, static function (): never {
        throw new RuntimeException('fixture lost response');
    });
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class, 'Reconcile the saved creation request');
    expect(mollieAttempt($ctx)['subscription_id'])->toBeNull();
    mollieProvisionSubscription($ctx);
    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET', 'GET'])
        ->and(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
});

test('provider success survives interrupted native subscription registration', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);

    $service = $ctx->services['invoice/subscription'];
    $failing = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class)->makePartial();
    $failing->setDi($ctx->di);
    $failing->shouldReceive('create')->once()->andThrow(new RuntimeException('Fixture registration interrupted'));
    $ctx->services['invoice/subscription'] = $failing;
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(RuntimeException::class, 'Fixture registration interrupted');
    expect(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable');
    $ctx->services['invoice/subscription'] = $service;

    mollieProvisionSubscription($ctx);
    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET', 'GET'])
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
});

test('a contradictory authenticated subscription is never registered', function (string $field): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    $ctx->changeSubscription = static function (array $response) use ($field): array {
        match ($field) {
            'customer' => $response['customerId'] = 'cst_foreign',
            'environment' => $response['mode'] = 'live',
            'merchant' => $response['_links']['profile']['href'] = 'https://api.mollie.com/v2/profiles/pfl_foreign',
            'mandate' => $response['mandateId'] = 'mdt_other',
            'gateway' => $response['metadata']['gateway_id'] = '999',
            'date' => $response['nextPaymentDate'] = '2000-01-01',
            'amount' => $response['amount']['value'] = '99.00',
        };

        return $response;
    };

    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class)
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(0);
})->with(['customer', 'environment', 'merchant', 'mandate', 'gateway', 'date', 'amount']);

test('reserved recovery remembers the provider identity despite changed local and remote terms', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx, static function (): never {
        throw new RuntimeException('fixture lost response');
    });
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class);
    $ctx->order->setPrice('20.00')->setStatus('canceled')
        ->setExpiresAt(mollieSubscriptionDate($ctx->order, 'setExpiresAt', 'yesterday'));
    $ctx->mandateStatus = 'invalid';
    $ctx->em->flush();
    $ctx->changeSubscription = static function (array $response): array {
        $response['status'] = 'canceled';
        $response['nextPaymentDate'] = null;
        $response['amount']['value'] = '20.00';

        return $response;
    };

    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class, 'review')
        ->and(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET', 'GET'])
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(0);
});

test('historical first authorization never enrolls an order', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    $original = $ctx->payload;
    mollieSubscriptionProvider($ctx);
    $ctx->payload = $original;
    $ctx->db->update('molliepayments_attempt', ['request' => json_encode($original, JSON_THROW_ON_ERROR)], ['id' => mollieAttempt($ctx)['id']]);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);

    expect(mollieAttempt($ctx)['onboarding_status'])->toBe('ready')
        ->and(mollieAttempt($ctx)['subscription_request'])->toBeNull()
        ->and($ctx->subscriptionRequests)->toBeEmpty();
});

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
    mollieProvisionSubscription($ctx);
    mollieProvisionSubscription($ctx);

    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET']);
    $post = $ctx->subscriptionRequests[0];
    $payload = json_decode((string) $post->getBody(), true);
    expect($post->getHeaderLine('Idempotency-Key'))->toBe('subscription-mandate-' . mollieAttempt($ctx)['id'])
        ->and($post->getUri()->getPath())->toEndWith('/customers/cst_disposable/subscriptions')
        ->and($payload['amount'])->toBe(['currency' => 'EUR', 'value' => '12.34'])
        ->and($payload['interval'])->toBe('1 month')
        ->and($payload['startDate'])->toBe($ctx->order->getExpiresAt()->format('Y-m-d'))
        ->and($payload['mandateId'])->toBe($ctx->mandateId)
        ->and($payload)->not->toHaveKey('method')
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

test('an unusable mandate, unsafe date or changed context prevents creating a schedule', function (string $case): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    match ($case) {
        'missing' => $ctx->mandateId = null,
        'pending' => $ctx->mandateStatus = 'pending',
        'invalid' => $ctx->mandateStatus = 'invalid',
        'unsupported' => $ctx->mutateMandate = static fn (array $mandate): array => array_replace($mandate, ['method' => 'banktransfer']),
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
})->with(['missing', 'pending', 'invalid', 'unsupported', 'date', 'gateway', 'mode', 'currency']);

test('native cron provisions as soon as both activation prerequisites are complete', function (string $activation): void {
    if (!Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
        test()->markTestSkipped('Requires native subscription checkout.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    $ctx->gateway->setAllowRecurrent(true);
    $ctx->em->flush();
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);

    $orders = Mockery::mock(Box\Mod\Order\Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $orders->setDi($ctx->di);
    $orders->shouldReceive('getOrderService')->andReturn(new stdClass());
    $orders->shouldReceive('_callOnService')->with($ctx->order, Box\Mod\Order\Entity\Order::ACTION_ACTIVATE)->once()->andReturn([]);
    $orders->shouldReceive('saveStatusChange')->andReturnNull();
    $ctx->services['order'] = $orders;
    $ctx->di['period'] = $ctx->di->protect(static fn (string $period) => new FOSSBilling\Core\Period($period));
    $ctx->item->setTask(Box\Mod\Invoice\Entity\InvoiceItem::TASK_ACTIVATE);
    $product = $ctx->services['product']->findProductById((int) $ctx->order->getProductId());
    $product->setSetup(str_starts_with($activation, 'manual') ? Box\Mod\Product\Service::SETUP_MANUAL : Box\Mod\Product\Service::SETUP_AFTER_PAYMENT);
    $ctx->em->flush();
    $module = new Box\Mod\Molliepayments\Service(paymentFactory: fn () => $ctx->payments);
    $module->setDi($ctx->di);
    $ctx->di['event_dispatcher']->addListener(Box\Mod\Order\Event\AfterAdminOrderActivateEvent::class, $module->provisionActivatedSubscription(...));
    $ctx->di['event_dispatcher']->addListener(Box\Mod\Order\Event\AfterAdminOrderActivateEvent::class, function () use ($ctx, $activation): void {
        if ($activation === 'manual after task') {
            expect($ctx->subscriptionRequests)->toHaveCount(2);

            return;
        }
        expect($ctx->item->getStatus())->not->toBe(Box\Mod\Invoice\Entity\InvoiceItem::STATUS_EXECUTED);
        $ctx->payments->retrySubscriptionCreation();
        expect($ctx->subscriptionRequests)->toBeEmpty();
    });
    if ($activation === 'immediate') {
        $ctx->di['event_dispatcher']->addListener(Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent::class, fn () => $ctx->itemService->executeTask($ctx->item));
    }
    mollieWebhook($ctx);
    if ($activation !== 'immediate') {
        $wait = mollieAttempt($ctx);
        $mandateRequests = count($ctx->mandateRequests);
        $ctx->payments->retrySubscriptionCreation();
        expect($wait['error'])->toBe('subscription_activation_pending')
            ->and(mollieAttempt($ctx)['updated_at'])->toBe($wait['updated_at'])
            ->and($ctx->mandateRequests)->toHaveCount($mandateRequests)
            ->and($ctx->subscriptionRequests)->toBeEmpty();

        if ($activation === 'batch') {
            $ctx->db->update('invoice', ['paid_at' => '2025-01-01 00:00:00'], ['id' => $ctx->invoice->getId()]);
            $ctx->invoiceService->doBatchPaidInvoiceActivation();
        } elseif ($activation === 'manual after task') {
            $ctx->itemService->executeTask($ctx->item);
            expect($ctx->subscriptionRequests)->toBeEmpty();
            $orders->activateOrder($ctx->order);
        } else {
            $orders->activateOrder($ctx->order);
            $ctx->payments->retrySubscriptionCreation();
            expect($ctx->subscriptionRequests)->toBeEmpty();
            $ctx->itemService->executeTask($ctx->item);
        }
        $ctx->payments->retrySubscriptionCreation();
    }

    $ctx->payments->retrySubscriptionCreation();
    mollieWebhook($ctx);
    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET'])
        ->and(mollieAttempt($ctx)['error'])->toBeNull()
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
})->with(['immediate', 'manual', 'manual after task', 'batch']);

test('activation readiness does not bypass provider and mandate backoff', function (string $condition): void {
    if (!Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
        test()->markTestSkipped('Requires native subscription checkout.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    $ctx->gateway->setAllowRecurrent(true);
    $ctx->em->flush();
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx, static fn () => throw new RuntimeException('provider outcome unknown'));
    $ctx->mandateStatus = $condition === 'mandate pending' ? 'pending' : 'valid';
    $ctx->di['event_dispatcher']->addListener(Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent::class, fn () => mollieSubscriptionActivate($ctx));
    mollieWebhook($ctx);
    $mandateRequests = count($ctx->mandateRequests);
    $ctx->payments->retrySubscriptionCreation();

    expect($ctx->mandateRequests)->toHaveCount($mandateRequests)
        ->and($ctx->subscriptionRequests)->toHaveCount($condition === 'mandate pending' ? 0 : 1)
        ->and(mollieAttempt($ctx)['error'])->not->toBe('subscription_activation_pending');
})->with(['mandate pending', 'provider failure']);

test('a lost subscription response permits authenticated recovery without a second post', function (bool $found): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx, static function (): never {
        throw new RuntimeException('fixture lost response');
    });
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class, 'Reconcile the saved creation request');
    expect(mollieAttempt($ctx)['subscription_id'])->toBeNull();
    if (!$found) {
        $ctx->responses[Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest::class] = static fn ($pending) => Mollie\Api\Fake\MockResponse::ok([
            'count' => 0, '_embedded' => ['subscriptions' => []],
            '_links' => ['self' => ['href' => (string) $pending->createPsrRequest()->getUri()]],
        ]);
        expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class, 'requires review')
            ->and(mollieAttempt($ctx)['error'])->toBeNull()
            ->and($ctx->subscriptionRequests)->toHaveCount(1)
            ->and(mollieAttempt($ctx)['subscription_id'])->toBeNull();

        return;
    }
    mollieProvisionSubscription($ctx);
    expect(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET', 'GET'])
        ->and(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
})->with([true, false]);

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
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class, 'Native registration could not finish');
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
    $ctx->order->setPrice('20.00')
        ->setExpiresAt(mollieSubscriptionDate($ctx->order, 'setExpiresAt', 'yesterday'));
    $ctx->mandateStatus = 'invalid';
    $ctx->em->flush();
    $ctx->changeSubscription = static function (array $response): array {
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
    unset($original['metadata']['subscription_enrollment']);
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

test('subscription cron selects fresh enrollment evidence before historical onboarding rows', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    $row = mollieAttempt($ctx);
    $repo = new Box\Mod\Molliepayments\Repository\AttemptRepository($ctx->db);
    $row['active_invoice'] = null;
    $oldPayload = json_decode($row['request'], true, 512, JSON_THROW_ON_ERROR);
    unset($oldPayload['metadata']['subscription_enrollment']);
    $row['request'] = json_encode($oldPayload, JSON_THROW_ON_ERROR);
    $row['payment_id'] = null;
    $row['status'] = 'paid';
    $row['settled_transaction_id'] = 1;
    $row['onboarding_status'] = 'ready';
    for ($i = 1; $i <= 6; ++$i) {
        $ctx->db->insert('molliepayments_attempt', array_replace($row, [
            'id' => str_repeat((string) $i, 32), 'idempotency_key' => str_repeat((string) ($i + 1), 32),
            'updated_at' => '2025-01-01 00:00:00',
        ]));
    }
    $request = json_decode($row['request'], true, 512, JSON_THROW_ON_ERROR);
    $request['metadata']['subscription_enrollment'] = '1';
    $ctx->db->update('molliepayments_attempt', [
        'request' => json_encode($request, JSON_THROW_ON_ERROR), 'status' => 'paid', 'onboarding_status' => 'ready',
        'settled_transaction_id' => 1, 'updated_at' => '2025-01-02 00:00:00',
    ], ['id' => $row['id']]);
    $version = Box\Mod\Molliepayments\PaymentService::CONSENT_VERSION;

    expect($repo->subscriptionCandidates($version, true))->toBe([$row['id']])
        ->and($repo->subscriptionCandidates($version, false))->toBe([]);
    $repo->update($row['id'], ['subscription_request' => '{}']);
    expect($repo->subscriptionCandidates($version, true))->toBe([]);
});

test('native Mollie cancellation verifies provider status and leaves the shared mandate alone', function (string $outcome): void {
    if (!method_exists(Box\Mod\Invoice\ServiceSubscription::class, 'confirmCancellationFromGateway')) {
        test()->markTestSkipped('Requires the native gateway cancellation confirmation contract.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $adapter = $ctx->gatewayService->getPaymentAdapter($ctx->gateway);
    $native = $ctx->em->getRepository(Subscription::class)->findOneBy([]);
    $service = $ctx->services['invoice/subscription'];
    $remote = $outcome === 'completed' ? 'completed' : 'active';
    $deletes = 0;
    $ctx->changeSubscription = static function (array $resource) use (&$remote): array {
        $resource['status'] = $remote;
        $resource['amount']['value'] = '99.00';

        return $resource;
    };
    $ctx->responses[Mollie\Api\Http\Requests\CancelSubscriptionRequest::class] = static function ($pending) use ($outcome, &$remote, &$deletes) {
        ++$deletes;
        expect($pending->createPsrRequest()->getUri()->getPath())->toEndWith('/customers/cst_disposable/subscriptions/sub_disposable');
        if ($outcome === 'verified') {
            $remote = 'canceled';
        }
        throw new RuntimeException('fixture lost DELETE response');
    };
    if ($outcome === 'states') {
        foreach (['pending', 'suspended', 'active'] as $remote) {
            expect($adapter->getSubscriptionStatus('sub_disposable'))->toBe($remote)
                ->and($native->getStatus())->toBe($remote);
        }
        expect($deletes)->toBe(0);

        return;
    }
    if ($outcome !== 'completed') {
        $get = Mollie\Api\Http\Requests\GetSubscriptionRequest::class;
        $response = $ctx->responses[$get];
        $ctx->responses[$get] = new Mollie\Api\Fake\SequenceMockResponse($response, $response);
    }
    expect(method_exists($adapter, 'cancelSubscriptionAtPeriodEnd'))->toBeFalse();
    if ($outcome === 'unverified') {
        expect(fn () => $service->cancel($native))->toThrow(Payment_Exception::class)
            ->and($native->getStatus())->toBe('active')
            ->and(mollieAttempt($ctx)['subscription_terminated_at'])->toBeNull();
    } else {
        $service->cancel($native);
        $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = static fn () => Mollie\Api\Fake\MockResponse::ok(mollieSubscriptionResource($ctx));
        $service->cancel($native);
        expect($adapter->getSubscriptionStatus('sub_disposable'))->toBe('canceled')
            ->and($native->hasGatewayCancellationConfirmation())->toBeTrue()
            ->and(mollieAttempt($ctx)['subscription_terminated_at'])->not->toBeNull();
    }
    expect($deletes)->toBe($outcome === 'completed' ? 0 : 1)
        ->and(mollieAttempt($ctx)['mandate_status'])->toBe('valid')
        ->and(mollieAttempt($ctx)['subscription_order_id'])->toBe($ctx->order->getId());
})->with(['verified', 'unverified', 'completed', 'states']);

test('cron cancels a recovered schedule for a canceled or deleted order without registering it', function (bool $deleted): void {
    if (!method_exists(Box\Mod\Invoice\ServiceSubscription::class, 'confirmCancellationFromGateway')) {
        test()->markTestSkipped('Requires the native gateway cancellation confirmation contract.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx, static fn () => throw new RuntimeException('fixture lost POST response'));
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class);
    if ($deleted) {
        $ctx->em->remove($ctx->order);
    } else {
        $ctx->order->setStatus('canceled');
    }
    $ctx->em->flush();
    $remote = 'active';
    $ctx->changeSubscription = static function (array $resource) use (&$remote): array {
        $resource['status'] = $remote;
        $resource['amount']['value'] = '99.00';

        return $resource;
    };
    $ctx->responses[Mollie\Api\Http\Requests\CancelSubscriptionRequest::class] = static function () use ($ctx, &$remote) {
        $remote = 'canceled';

        return Mollie\Api\Fake\MockResponse::ok(mollieSubscriptionResource($ctx));
    };
    $get = Mollie\Api\Http\Requests\GetSubscriptionRequest::class;
    $response = $ctx->responses[$get];
    $ctx->responses[$get] = new Mollie\Api\Fake\SequenceMockResponse($response, $response);
    $ctx->db->update('molliepayments_attempt', ['updated_at' => '2025-01-01 00:00:00'], ['id' => mollieAttempt($ctx)['id']]);
    $ctx->payments->retrySubscriptionCreation();

    expect($remote)->toBe('canceled')
        ->and(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and(mollieAttempt($ctx)['subscription_terminated_at'])->not->toBeNull()
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(0);
})->with([false, true]);

test('native Test subscriptions enroll with fresh explicit consent', function (bool $allowSingle, string $firstMethod, string $mandateMethod): void {
    if (!Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
        test()->markTestSkipped('Requires the native gateway receipt and cancellation contracts.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieSetPaymentMode($ctx, 'both');
    $ctx->gateway->setAllowSingle($allowSingle)->setAllowRecurrent(false);
    $ctx->invoice->setGateway($ctx->gateway);
    $ctx->em->flush();
    $old = $ctx->payments->consentNotice($ctx->invoice->getId());
    expect($old['collection_enabled'])->toBeFalse()->and($old['can_authorize'])->toBeFalse();
    $ctx->gatewayService->update($ctx->gateway, ['allow_recurrent' => true]);
    $adapter = $ctx->gatewayService->getPaymentAdapter($ctx->gateway);
    expect($adapter->getConfig()['supports_subscriptions'])->toBeTrue()
        ->and($adapter->getHtml(null, $ctx->invoice->getId(), true))->toContain('/molliepayments/onboarding/');
    $page = $ctx->payments->consentNotice($ctx->invoice->getId());
    expect($page['collection_enabled'])->toBeTrue()
        ->and($page['consent_notice_text'])->toContain('recurring payment authorization');
    expect(fn () => $ctx->payments->cartCheckout($ctx->invoice->getHash(), true, $old['consent_digest'], $old['scope_hash']))->toThrow(Payment_Exception::class);
    expect(fn () => $ctx->payments->cartCheckout($ctx->invoice->getHash(), false, $page['consent_digest'], $page['scope_hash']))->toThrow(Payment_Exception::class);
    expect($ctx->payments->cartCheckout($ctx->invoice->getHash(), true, $page['consent_digest'], $page['scope_hash']))->toContain('https://www.mollie.com/checkout/');
    expect($ctx->payload['metadata']['subscription_enrollment'])->toBe('1')
        ->and($ctx->payload)->not->toHaveKey('method');
    mollieSubscriptionProvider($ctx, firstMethod: $firstMethod, mandateMethod: $mandateMethod);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    $ctx->db->update('molliepayments_attempt', ['updated_at' => '2025-01-01 00:00:00'], ['id' => mollieAttempt($ctx)['id']]);
    $ctx->payments->retrySubscriptionCreation();
    $ctx->payments->retrySubscriptionCreation();
    expect(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1)
        ->and(json_decode(mollieAttempt($ctx)['subscription_request'], true)['method'])->toBe($mandateMethod)
        ->and(array_map(fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET']);
})->with([[true, 'creditcard', 'creditcard'], [false, 'ideal', 'directdebit'], [true, 'paypal', 'paypal'], [true, 'applepay', 'creditcard']]);

test('Live subscription selection cannot start enrollment', function (): void {
    if (!Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
        test()->markTestSkipped('Requires the native subscription checkout contract.');
    }
    $ctx = mollieOnboarding(molliePaymentContext('live'));
    $adapter = $ctx->gatewayService->getPaymentAdapter($ctx->gateway);
    expect(fn () => $adapter->getHtml(null, $ctx->invoice->getId(), true))->toThrow(Payment_Exception::class, 'Test-mode only')
        ->and(fn () => mollieFirst($ctx))->toThrow(Payment_Exception::class)
        ->and($ctx->requests)->toBeEmpty();
    expect($adapter->getHtml(null, $ctx->invoice->getId(), false))->toContain('https://www.mollie.com/checkout/');
});

test('definite rejection preserves the reservation and permits an authenticated retry', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    $class = Mollie\Api\Http\Requests\CreateSubscriptionRequest::class;
    $accepted = $ctx->responses[$class];
    $ctx->responses[$class] = Mollie\Api\Fake\MockResponse::error(422, 'Unprocessable Entity', 'The method and mandateId parameters are mutually exclusive.');
    expect(fn () => mollieProvisionSubscription($ctx))->toThrow(Payment_Exception::class);
    $before = mollieAttempt($ctx);
    expect($before['error'])->toBe('subscription_rejected')
        ->and($before['subscription_order_id'])->toBe($ctx->order->getId())
        ->and($before['subscription_id'])->toBeNull();

    $ctx->responses[$class] = $accepted;
    $ctx->responses[Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest::class] = static fn ($pending) => Mollie\Api\Fake\MockResponse::ok([
        'count' => 0, '_embedded' => ['subscriptions' => []],
        '_links' => ['self' => ['href' => (string) $pending->createPsrRequest()->getUri()]],
    ]);
    mollieProvisionSubscription($ctx);
    mollieProvisionSubscription($ctx);
    $after = mollieAttempt($ctx);
    expect($after['subscription_request'])->toBe($before['subscription_request'])
        ->and($after['consent_scope'])->toBe($before['consent_scope'])
        ->and($after['subscription_id'])->toBe('sub_disposable')
        ->and($after['error'])->toBeNull()
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
});

test('historical fixed-card consent cannot enroll a direct debit mandate', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    $before = mollieAttempt($ctx);
    $scope = json_decode($before['consent_scope'], true, 512, JSON_THROW_ON_ERROR);
    unset($scope['subscription_method_choice']);
    $scope['test_subscription'] = true;
    $orderText = explode('. I authorize ', $scope['text'], 2)[0];
    $scope['text'] = $orderText . '. I authorize Example Hosting to collect fixed card payments through Mollie for future renewals of the listed order at the stated interval. Each scheduled charge equals this invoice total.';
    $ctx->payload['method'] = 'creditcard';
    $snapshot = json_encode($scope, JSON_THROW_ON_ERROR);
    $ctx->payload['metadata']['scope_hash'] = hash('sha256', $snapshot);
    $ctx->db->update('molliepayments_attempt', ['consent_scope' => $snapshot, 'consent_text' => $scope['text']], ['id' => $before['id']]);
    mollieSubscriptionProvider($ctx, firstMethod: 'ideal', mandateMethod: 'directdebit');
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    expect(mollieAttempt($ctx)['subscription_request'])->toBeNull()
        ->and(mollieAttempt($ctx)['consent_scope'])->toBe($snapshot)
        ->and($ctx->subscriptionRequests)->toBeEmpty();
});

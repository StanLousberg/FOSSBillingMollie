<?php

declare(strict_types=1);

use Box\Mod\Molliepayments\RecoveryService;
use Box\Mod\Molliepayments\Support\Timestamps;

require_once dirname(__DIR__) . '/SubscriptionContext.php';

test('recovery lists an aged reservation and a verified unsettled payment without exposing saved requests', function (): void {
    $ctx = molliePaymentContext();
    $ctx->payments->checkout($ctx->invoice->getId(), $ctx->gateway->getId());
    $id = mollieAttempt($ctx)['id'];
    $recovery = new RecoveryService($ctx->db);
    expect($recovery->page(1))->toBe([]);
    $ctx->db->update('molliepayments_attempt', ['payment_id' => null, 'created_at' => Timestamps::now(-2701)], ['id' => $id]);
    expect($recovery->page(1))->toHaveCount(1)
        ->and($recovery->detail('payment', $id))->toHaveKey('problem', 'creation')
        ->and(json_encode($recovery->page(1)))->not->toContain($ctx->key)
        ->and($recovery->detail('customer', $id))->toBeNull();
    $ctx->db->update('molliepayments_attempt', ['payment_id' => 'tr_disposable123', 'status' => 'paid'], ['id' => $id]);
    expect($recovery->detail('payment', $id))->toHaveKey('problem', 'settlement')->not->toHaveKey('request');
});

test('healthy native subscription is excluded even when its attempt is old', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $id = mollieAttempt($ctx)['id'];
    $ctx->db->update('molliepayments_attempt', ['updated_at' => Timestamps::now(-7200)], ['id' => $id]);
    $repo = new Box\Mod\Molliepayments\Repository\AttemptRepository($ctx->db);
    expect($repo->subscriptionRecoveryCandidates(Box\Mod\Molliepayments\PaymentService::CONSENT_VERSION))->toBe([])
        ->and((new RecoveryService($ctx->db))->detail('payment', $id))->toBeNull();
});

test('recovery read routes require both native staff permissions', function (string $denied): void {
    $ctx = molliePaymentContext();
    $ctx->di['is_admin_logged'] = true;
    $staff = Mockery::mock(Box\Mod\Staff\Service::class);
    $ctx->services['staff'] = $staff;
    $permission = new FOSSBilling\Core\Exception\InformationException('Access denied');
    $recovery = $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('molliepayments', 'view_recovery');
    if ($denied === 'recovery') {
        $recovery->andThrow($permission);
    } else {
        $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('invoice', 'view')->andThrow($permission);
    }
    $controller = new Box\Mod\Molliepayments\Controller\Admin();
    $controller->setDi($ctx->di);
    $app = Mockery::mock(FOSSBilling\Core\Http\App::class);
    $app->shouldNotReceive('render');
    expect(fn () => $controller->get_recovery($app))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Access denied');
})->with(['recovery', 'invoice']);

test('subscription recovery selects one due record per customer and leaves scheduled and blocked records alone', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    $original = mollieAttempt($ctx);
    $rows = [];
    foreach ([1, 1, 2, 3, 4, 5, 6, 7] as $i => $clientId) {
        $row = array_replace($original, [
            'id' => str_pad((string) $i, 32, '0', STR_PAD_LEFT), 'client_id' => $clientId,
            'active_invoice' => null, 'payment_id' => null, 'idempotency_key' => 'recovery-fixture-' . $i,
            'subscription_request' => '{}', 'updated_at' => Timestamps::now(-3600 + $i),
            'error' => $i === 6 ? 'subscription_recovery_expired' : null,
            'subscription_retry_at' => $i === 7 ? Timestamps::now(300) : null,
        ]);
        $ctx->db->insert('molliepayments_attempt', $row);
        $rows[] = $row['id'];
    }
    $repo = new Box\Mod\Molliepayments\Repository\AttemptRepository($ctx->db);
    expect($repo->subscriptionRecoveryCandidates(Box\Mod\Molliepayments\PaymentService::CONSENT_VERSION))
        ->toBe([$rows[0], $rows[2], $rows[3], $rows[4], $rows[5]]);
});

test('failed native cancellation preserves verified cancellation intent for cron recovery', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $id = mollieAttempt($ctx)['id'];
    $cancel = Mollie\Api\Http\Requests\CancelSubscriptionRequest::class;
    $ctx->responses[$cancel] = Mollie\Api\Fake\MockResponse::error(503, 'Unavailable', 'Temporary');
    $current = Mollie\Api\Fake\MockResponse::ok(mollieSubscriptionResource($ctx));
    $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = new Mollie\Api\Fake\SequenceMockResponse($current, $current);
    expect(fn () => $ctx->payments->subscriptionStatus($ctx->gateway->getId(), 'sub_disposable', cancel: true))
        ->toThrow(Payment_Exception::class)
        ->and(mollieAttempt($ctx)['error'])->toBe('subscription_cancellation_pending');
    $recovery = new RecoveryService($ctx->db);
    expect($recovery->detail('payment', $id))->toHaveKey('problem', 'cancellation')
        ->and($recovery->detail('payment', $id)['retry_at'])->not->toBeNull();
    $ctx->db->update('molliepayments_attempt', ['subscription_retry_at' => Timestamps::now(-1), 'subscription_recovery_started_at' => Timestamps::now(-604801)], ['id' => $id]);
    $requests = count($ctx->subscriptionRequests);
    $ctx->payments->provisionSubscription($id, reconcile: true);
    expect(mollieAttempt($ctx)['error'])->toBe('subscription_cancel_expired')
        ->and($recovery->detail('payment', $id)['retry_at'])->toBeNull()
        ->and(count($ctx->subscriptionRequests))->toBe($requests);
});

test('cancellation and each blocked renewal remain independently actionable', function (): void {
    if (!method_exists(Box\Mod\Invoice\Entity\Transaction::class, 'getOriginalInvoiceId')) {
        test()->markTestSkipped('Requires native renewal receipts.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $id = mollieAttempt($ctx)['id'];
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancel_expired'], ['id' => $id]);
    $transactions = [];
    foreach (['tr_renewalA', 'tr_renewalB'] as $pid) {
        $tx = (new Box\Mod\Invoice\Entity\Transaction())->setGateway($ctx->gateway)
            ->setOriginalInvoiceId($ctx->invoice->getId())->setSId('sub_disposable')->setTxnId($pid)
            ->setTxnStatus('paid')->setStatus('error');
        $ctx->em->persist($tx);
        $ctx->em->flush();
        $transactions[$pid] = $tx->getId();
    }
    $recovery = new RecoveryService($ctx->db);
    expect(array_column($recovery->page(1), 'problem'))->toContain('cancellation', 'renewal_settlement')
        ->and($recovery->page(1))->toHaveCount(3)
        ->and($recovery->detail('payment', $id, 'cancellation')['transaction_id'])->toBeNull()
        ->and($recovery->detail('payment', $id, 'renewal_settlement', $transactions['tr_renewalB'])['renewal_payment_id'])->toBe('tr_renewalB');
});

test('enrollment before freezing a subscription stays visible and classifies blocked prerequisites', function (string $case, string $reason): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    if ($case !== 'activation') {
        mollieSubscriptionActivate($ctx);
    }
    $attempt = mollieAttempt($ctx);
    match ($case) {
        'missing_order' => $ctx->em->remove($ctx->order),
        'missing_invoice' => $ctx->invoice->setStatus('unpaid'),
        'date' => $ctx->order->setExpiresAt(mollieSubscriptionDate($ctx->order, 'setExpiresAt', 'yesterday')),
        'consent' => $ctx->db->update('molliepayments_attempt', ['consent_text' => 'Changed'], ['id' => $attempt['id']]),
        'credentials' => $ctx->db->update('molliepayments_attempt', ['credential_fingerprint' => str_repeat('0', 64)], ['id' => $attempt['id']]),
        'disabled' => $ctx->gateway->setAllowRecurrent(false),
        default => null,
    };
    $ctx->em->flush();
    try {
        mollieProvisionSubscription($ctx);
    } catch (Payment_Exception) {
        // Credential and consent failures are also visible to the native caller.
    }
    $row = (new RecoveryService($ctx->db))->detail('payment', $attempt['id'], 'provisioning');
    expect($row)->toHaveKey('reason', $reason)
        ->and($row['scheduled'])->toBe($case === 'activation' ? 1 : 0)
        ->and($ctx->subscriptionRequests)->toBeEmpty()
        ->and(mollieAttempt($ctx)['subscription_request'])->toBeNull();
})->with([
    ['activation', 'order_activation'], ['missing_order', 'missing_order'], ['missing_invoice', 'missing_invoice'],
    ['date', 'collection_date'], ['consent', 'consent_conflict'], ['credentials', 'provider_context_conflict'],
    ['disabled', 'gateway_disabled'],
]);

test('subscription rate limits extend the original retry without resetting the counter', function (): void {
    $ctx = molliePaymentContext();
    $ctx->payments->checkout($ctx->invoice->getId(), $ctx->gateway->getId());
    $id = mollieAttempt($ctx)['id'];
    $existing = Timestamps::now(43200);
    $ctx->db->update('molliepayments_attempt', ['subscription_retry_at' => $existing, 'subscription_retries' => 6], ['id' => $id]);
    $repo = new Box\Mod\Molliepayments\Repository\AttemptRepository($ctx->db);
    $repo->extendSubscriptionRetry($id, 60);
    expect($repo->find($id)['subscription_retry_at'])->toBe($existing);
    $repo->extendSubscriptionRetry($id, 96000);
    expect($repo->find($id)['subscription_retry_at'])->toBeGreaterThan($existing)
        ->and((int) $repo->find($id)['subscription_retries'])->toBe(6);
});

test('subscription recovery backs off temporary reads while definitive provider failures stop automatic work', function (int $status, ?string $reason): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $id = mollieAttempt($ctx)['id'];
    $ctx->db->update('molliepayments_attempt', [
        'error' => 'subscription_status_pending', 'updated_at' => Timestamps::now(-360), 'subscription_retry_at' => Timestamps::now(-1),
    ], ['id' => $id]);
    $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = Mollie\Api\Fake\MockResponse::error($status, 'Fixture failure', 'Private server response');
    expect(fn () => $ctx->payments->provisionSubscription($id, reconcile: true))->toThrow(Payment_Exception::class);
    $attempt = mollieAttempt($ctx);
    expect($attempt['error'])->toBe($reason === null ? 'subscription_status_pending' : 'subscription_status_blocked')
        ->and($attempt['subscription_failure'])->toBe($reason)
        ->and($attempt['subscription_retry_at'])->toBeGreaterThan(Timestamps::now());
    if ($reason !== null) {
        $ctx->db->update('molliepayments_attempt', ['subscription_retry_at' => Timestamps::now(-1)], ['id' => $id]);
        $repo = new Box\Mod\Molliepayments\Repository\AttemptRepository($ctx->db);
        expect($repo->subscriptionRecoveryCandidates(Box\Mod\Molliepayments\PaymentService::CONSENT_VERSION))->toBe([]);
    }
})->with([[503, null], [429, null], [403, 'provider_context_conflict'], [422, 'provider_rejected']]);

test('targeted CLI provisioning resumes a blocked enrollment after its prerequisite is restored', function (): void {
    if (!Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
        test()->markTestSkipped('Requires native subscription checkout.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    $ctx->gateway->setAllowRecurrent(false);
    $ctx->em->flush();
    mollieProvisionSubscription($ctx);
    $attempt = mollieAttempt($ctx);
    expect($attempt['error'])->toBe('subscription_recovery_blocked')
        ->and($attempt['subscription_request'])->toBeNull()->and($ctx->subscriptionRequests)->toBeEmpty();

    $ctx->gateway->setAllowRecurrent(true);
    $ctx->em->flush();
    $ctx->payments->provisionSubscription($attempt['id'], reconcile: true, operator: true);
    expect(mollieAttempt($ctx)['subscription_id'])->toBe('sub_disposable')
        ->and(mollieAttempt($ctx)['error'])->toBeNull();
    $ctx->payments->provisionSubscription($attempt['id'], reconcile: true, operator: true);
    expect(array_map(static fn ($request) => $request->getMethod(), $ctx->subscriptionRequests))->toBe(['POST', 'GET']);
});

test('expired subscription status recovery still appears as a blocked status review', function (): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieSubscriptionProvider($ctx);
    mollieWebhook($ctx);
    mollieSubscriptionActivate($ctx);
    mollieProvisionSubscription($ctx);
    $id = mollieAttempt($ctx)['id'];
    $ctx->db->update('molliepayments_attempt', [
        'error' => 'subscription_status_pending', 'subscription_retry_at' => Timestamps::now(-1),
        'subscription_recovery_started_at' => Timestamps::now(-604801),
    ], ['id' => $id]);
    $requests = count($ctx->subscriptionRequests);
    $ctx->payments->provisionSubscription($id, reconcile: true);
    $recovery = new RecoveryService($ctx->db);
    expect(mollieAttempt($ctx)['error'])->toBe('subscription_status_blocked')
        ->and($recovery->detail('payment', $id, 'subscription_status'))->toHaveKey('reason', 'retry_expired')->toHaveKey('retry_at', null)
        ->and($recovery->detail('payment', $id, 'provisioning'))->toBeNull()
        ->and($ctx->subscriptionRequests)->toHaveCount($requests);
});

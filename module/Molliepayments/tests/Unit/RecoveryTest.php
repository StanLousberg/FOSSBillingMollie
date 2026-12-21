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
    expect(fn () => $ctx->payments->subscriptionStatus($ctx->gateway->getId(), 'sub_disposable', cancel: true))
        ->toThrow(Payment_Exception::class)
        ->and(mollieAttempt($ctx)['error'])->toBe('subscription_cancellation_pending');
    $recovery = new RecoveryService($ctx->db);
    expect($recovery->detail('payment', $id))->toHaveKey('problem', 'cancellation')
        ->and($recovery->detail('payment', $id)['retry_at'])->not->toBeNull();
    $ctx->db->update('molliepayments_attempt', ['subscription_retry_at' => Timestamps::now(-1), 'subscription_recovery_started_at' => Timestamps::now(-604801)], ['id' => $id]);
    $requests = count($ctx->subscriptionRequests);
    $ctx->payments->retrySubscriptionCreation();
    expect(mollieAttempt($ctx)['error'])->toBe('subscription_cancel_expired')
        ->and($recovery->detail('payment', $id)['retry_at'])->toBeNull()
        ->and(count($ctx->subscriptionRequests))->toBe($requests);
});

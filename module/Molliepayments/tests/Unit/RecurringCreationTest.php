<?php

declare(strict_types=1);

use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\GetMandateRequest;
use Mollie\Api\Http\Requests\GetPaginatedMandateRequest;

require_once dirname(__DIR__) . '/RecurringCreationContext.php';

test('internal recurring creation uses native renewal total, one committed identity and no accounting', function (bool $combined): void {
    $ctx = mollieRecurringFixture(molliePaymentContext(), $combined);
    mollieSetPaymentMode($ctx, $combined ? 'recurring_only' : 'both');
    $id = $ctx->invoice->getId();
    $before = mollieFinancialSnapshot($ctx);
    $ctx->services['molliepayments']->evaluateRecurringCollections(new Box\Mod\Cron\Event\AfterAdminCronRunEvent());
    expect(fn () => (new Box\Mod\Molliepayments\PaymentService($ctx->di))->createRecurring($id))->toThrow(Payment_Exception::class, 'injected transport');
    expect($ctx->posts)->toBe(0)->and($ctx->collection->batch()[$id])->toBe('provisionally_eligible');
    expect($ctx->payments->createRecurring($id))->toBe('tr_recurring');
    $attempt = mollieAttempt($ctx);
    $stored = json_decode($attempt['request'], true);
    expect($stored['redirectUrl'])->toBeNull()->and($stored['sequenceType'])->toBe('recurring')
        ->and($stored['amount'])->toBe(['currency' => 'EUR', 'value' => $combined ? '40.00' : '20.00'])
        ->and($stored['customerId'])->toBe('cst_disposable')->and($stored['mandateId'])->toBe($ctx->mandateId)
        ->and($stored['metadata']['first_attempt_id'])->toBe($ctx->originalAttempt['id'])
        ->and($stored['metadata']['first_payment_id'])->toBe($ctx->originalAttempt['payment_id'])
        ->and($stored['webhookUrl'])->toStartWith(SYSTEM_URL)->toEndWith('&attempt_id=' . $attempt['id'])
        ->and($attempt['consent_accepted_at'])->toBeNull()->and($attempt['onboarding_status'])->toBeNull()
        ->and($attempt['status'])->toBe('pending')->and($attempt['active_invoice'])->toEqual($id)
        ->and(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class)
        ->and(fn () => $ctx->payments->reconcile($attempt['id'], 'tr_recurring'))->toThrow(Payment_Exception::class, 'disabled')
        ->and($ctx->posts)->toBe(1)->and(mollieFinancialSnapshot($ctx))->toBe($before);
})->with([false, true]);

test('charge eligibility and live mandate errors cannot reserve or post', function (string $case): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    match ($case) {
        'ambiguous_mapping' => mollieConflictingCollectionMapping($ctx),
        'cutoff', 'old_invoice' => $ctx->db->update('molliepayments_collection_policy', ['charge_activation_at' => $case === 'cutoff' ? null : gmdate('Y-m-d H:i:s', time() + 60)], ['client_id' => 0]),
        'one_time_only' => mollieSetPaymentMode($ctx, 'one_time_only'),
        'pause' => $ctx->db->insert('molliepayments_collection_policy', ['client_id' => $ctx->client->getId()]),
        'claim' => Box\Mod\Invoice\GatewayChargeAttempts::begin($ctx->db, $id, $ctx->gateway->getId()),
        'legacy', 'stale' => $ctx->db->update('molliepayments_attempt', $case === 'legacy' ? ['consent_version' => 'order-collection-v3'] : ['consent_scope' => '{}'], ['id' => $ctx->originalAttempt['id']]),
        'changed_order' => $ctx->order->setPeriod('1Y'),
        'wrong_gateway' => $ctx->gateway->setGateway('Other'),
        'environment' => $ctx->gateway->setTestMode(false),
        'rotated' => $ctx->gateway->setConfig(mollieGatewayValue('config', ['test_api_key' => mollieDummyKey('test')])),
        'merchant' => $ctx->db->update('molliepayments_customer', ['credential_fingerprint' => str_repeat('0', 64)], ['client_id' => $ctx->client->getId()]),
        'profile' => $ctx->profileId = 'pfl_other',
        'customer' => $ctx->customerResponse = array_replace(mollieCustomerResponse($ctx), ['id' => 'cst_other']),
        'invalid', 'pending' => $ctx->mandateStatus = $case,
        'revoked' => $ctx->db->update('molliepayments_mandate', ['revocation' => 'requested'], ['mandate_id' => $ctx->mandateId]),
        'no_scope' => $ctx->mandateScope = false,
        'method', 'owner' => $ctx->mutateMandate = static fn ($m) => array_replace($m, $case === 'method' ? ['method' => 'unknown'] : ['customerId' => 'cst_other']),
        '404', 'outage' => $ctx->responses[GetMandateRequest::class] = new MockResponse(['title' => 'Unavailable', 'detail' => 'Fixture'], $case === '404' ? 404 : 503),
        'cancel_during_get' => $ctx->responses[GetPaginatedMandateRequest::class] = function ($request) use ($ctx) {
            $ctx->db->insert('client_order_cancel_request', ['client_order_id' => $ctx->order->getId(), 'status' => 'pending']);

            return MockResponse::ok(['count' => 1, '_embedded' => ['mandates' => [mollieMandate($ctx)]]]);
        },
    };
    $ctx->em->flush();
    expect(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class)
        ->and($ctx->posts)->toBe(0)->and($ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_attempt WHERE invoice_id = ?', [$id]))->toEqual(0);
})->with(['cutoff', 'old_invoice', 'one_time_only', 'pause', 'claim', 'legacy', 'stale', 'changed_order', 'wrong_gateway', 'environment', 'merchant', 'rotated', 'ambiguous_mapping',
    'profile', 'customer', 'invalid', 'pending', 'revoked', 'no_scope', 'method', 'owner', '404', 'outage', 'cancel_during_get']);

test('uncertain POST outcomes retain the original reservation and cannot replay', function (string $case): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $ctx->mutatePayment = static function ($payment) use ($case) {
        match ($case) {
            'timeout' => throw new RuntimeException('private fixture'),
            'metadata' => $payment['metadata']['first_attempt_id'] = 'other',
            'amount' => $payment['amount']['value'] = '0.01',
            'currency' => $payment['amount']['currency'] = 'USD',
            default => $payment[$case] = 'other',
        };

        return $payment;
    };
    expect(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class, 'reconciliation');
    $row = mollieAttempt($ctx);
    $ctx->db->update('molliepayments_attempt', ['created_at' => gmdate('Y-m-d H:i:s', time() - 3000)], ['id' => $row['id']]);
    expect($row['error'])->toBe('creation_requires_reconciliation')->and($row['payment_id'])->toBeNull()
        ->and($row['active_invoice'])->toEqual($id)->and(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class)
        ->and($ctx->posts)->toBe(1)->and(mollieAttempt($ctx)['id'])->toBe($row['id']);
})->with(['timeout', 'id', 'metadata', 'profileId', 'customerId', 'mandateId', 'sequenceType', 'mode', 'amount', 'currency']);

test('SDK transport retry and credential rotation preserve an uncertain recurring reservation', function (): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $ctx->responses[Mollie\Api\Http\Requests\CreatePaymentRequest::class] = static function ($pending) use ($ctx): never {
        ++$ctx->posts;
        throw new Mollie\Api\Exceptions\RetryableNetworkRequestException($pending, 'Fixture timeout');
    };
    expect(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class, 'reconciliation');
    $ctx->gateway->setConfig(mollieGatewayValue('config', ['test_api_key' => mollieDummyKey('test')]));
    $ctx->em->flush();
    expect(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class)
        ->and($ctx->posts)->toBe(1)->and(mollieAttempt($ctx)['active_invoice'])->toEqual($id);
});

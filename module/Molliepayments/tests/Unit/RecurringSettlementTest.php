<?php

declare(strict_types=1);

use Box\Mod\Invoice\GatewayChargeAttempts;
use Box\Mod\Invoice\PendingPayments;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\GetPaymentRequest;

require_once dirname(__DIR__) . '/RecurringCreationContext.php';

test('verified recurring callback maps provider state to native clearing or final history', function (string $status): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $ctx->payments->createRecurring($id);
    $before = mollieFinancialSnapshot($ctx);
    $ctx->status = 'pending';
    mollieWebhook($ctx);
    $ctx->status = $status;
    $tx = mollieWebhook($ctx);
    $terminal = in_array($status, ['failed', 'canceled', 'expired'], true);
    $attempt = mollieAttempt($ctx);
    expect($tx->getStatus())->toBe($terminal ? 'processed' : 'received')
        ->and($attempt['status'])->toBe($status === 'open' ? 'pending' : $status)
        ->and($attempt['active_invoice'])->toBe($terminal ? null : $id)
        ->and(PendingPayments::forInvoice($ctx->db, $id) !== null)->toBe(!$terminal)
        ->and($attempt['settled_transaction_id'])->toBeNull()
        ->and(mollieFinancialSnapshot($ctx)['ledger'])->toBe($before['ledger'])
        ->and($ctx->invoice->getStatus())->toBe('unpaid')
        ->and(fn () => $ctx->payments->createRecurring($id))->toThrow(Payment_Exception::class)
        ->and($ctx->posts)->toBe(1);
})->with(['open', 'pending', 'authorized', 'failed', 'canceled', 'expired']);

test('native reconciliations settle the original recurring debit once even after a pause and revocation', function (bool $combined): void {
    $ctx = mollieRecurringFixture(molliePaymentContext(), $combined);
    $id = $ctx->invoice->getId();
    $ctx->payments->createRecurring($id);
    $attempt = mollieAttempt($ctx);
    $ctx->status = 'pending';
    $ctx->payments->reconcile($attempt['id'], $ctx->paymentId);
    expect(PendingPayments::forInvoice($ctx->db, $id))->not->toBeNull();
    $ctx->db->insert('molliepayments_collection_policy', ['client_id' => $ctx->client->getId()]);
    $ctx->db->update('molliepayments_mandate', ['revocation' => 'confirmed'], ['mandate_id' => $ctx->mandateId]);
    $ledger = count(mollieFinancialSnapshot($ctx)['ledger']);
    $ctx->status = 'paid';
    $settled = $ctx->payments->reconcile($attempt['id'], $ctx->paymentId);
    $ctx->payments->reconcile($attempt['id'], $ctx->paymentId);
    $ctx->status = 'pending';
    mollieWebhook($ctx);
    expect($ctx->invoice->getStatus())->toBe('paid')
        ->and((int) mollieAttempt($ctx)['settled_transaction_id'])->toBe($settled)
        ->and(mollieAttempt($ctx)['status'])->toBe('paid')
        ->and(PendingPayments::forInvoice($ctx->db, $id))->toBeNull()
        ->and(count(mollieFinancialSnapshot($ctx)['ledger']))->toBe($ledger + 2)
        ->and($ctx->db->fetchFirstColumn('SELECT DISTINCT status FROM invoice_item WHERE invoice_id = ?', [$id]))->toBe(['pending_setup'])
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM client_order WHERE unpaid_invoice_id = ?', [$id]))->toBe(0)
        ->and($ctx->posts)->toBe(1);
})->with([false, true]);

test('early authenticated paid callback wins the race with the creation response', function (): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $ctx->mutatePayment = static function ($response) use ($ctx) {
        $ctx->mutatePayment = null;
        $ctx->status = 'paid';
        mollieWebhook($ctx);

        return $response;
    };
    expect($ctx->payments->createRecurring($ctx->invoice->getId()))->toBe('tr_recurring')
        ->and(mollieAttempt($ctx)['status'])->toBe('paid')->and(mollieAttempt($ctx)['settled_transaction_id'])->not->toBeNull()
        ->and($ctx->posts)->toBe(1);
});

test('recurring conflicts retain a verified receipt for manual reconciliation without financial writes', function (string $case): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $ctx->payments->createRecurring($id);
    match ($case) {
        'independent', 'canceled' => $ctx->invoice->setStatus($case === 'independent' ? 'paid' : 'canceled'),
        'replaced' => $ctx->invoice->setReplacedByInvoiceId($ctx->originalAttempt['invoice_id']),
        'pending_gateway' => $ctx->db->insert($ctx->db->quoteSingleIdentifier('transaction'), [
            'invoice_id' => $id, 'gateway_id' => $ctx->gateway->getId(), 'txn_id' => 'other', 'txn_status' => 'processing', 'status' => 'received',
        ]),
        'saved_method' => GatewayChargeAttempts::begin($ctx->db, $id, $ctx->gateway->getId()),
        'accounting' => $ctx->invoiceService->shouldReceive('markAsPaid')->once()->andThrow(new RuntimeException('fixture')),
    };
    $ctx->em->flush();
    $before = mollieFinancialSnapshot($ctx);
    $ctx->status = 'paid';
    expect(fn () => mollieWebhook($ctx))->toThrow(Payment_Exception::class, 'needs reconciliation')
        ->and(mollieAttempt($ctx)['status'])->toBe('paid')->and(mollieAttempt($ctx)['payment_id'])->toBe('tr_recurring')
        ->and(mollieAttempt($ctx)['error'])->toBe('settlement_requires_reconciliation')
        ->and(mollieFinancialSnapshot($ctx)['invoice'])->toBe($before['invoice'])
        ->and(mollieFinancialSnapshot($ctx)['ledger'])->toBe($before['ledger']);
})->with(['independent', 'canceled', 'replaced', 'saved_method', 'pending_gateway', 'accounting']);

test('recurring settlement requires authenticated GET identity, original proof and paid timestamp', function (string $case): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $ctx->payments->createRecurring($id);
    $ctx->status = 'paid';
    if ($case === 'credential') {
        $ctx->gateway->setConfig(mollieGatewayValue('config', ['test_api_key' => mollieDummyKey('test')]));
        $ctx->em->flush();
    } elseif ($case === 'invoice_currency') {
        $ctx->invoice->setCurrency('USD');
        $ctx->em->flush();
    } elseif ($case === 'proof') {
        $ctx->db->update('molliepayments_attempt', ['consent_scope' => '{}'], ['id' => $ctx->originalAttempt['id']]);
    } elseif ($case === 'outage') {
        $ctx->responses[GetPaymentRequest::class] = new MockResponse(['title' => 'Unavailable', 'detail' => 'fixture'], 503);
    } else {
        $ctx->mutatePayment = static fn ($result) => array_replace($result, [$case => match ($case) {
            'metadata' => array_replace($result['metadata'], ['first_payment_id' => 'tr_other']),
            'paidAt' => null,
            'amount' => ['currency' => 'EUR', 'value' => '0.01'],
            default => 'wrong',
        }]);
    }
    $before = mollieFinancialSnapshot($ctx);
    expect(fn () => mollieWebhook($ctx))->toThrow(Payment_Exception::class)
        ->and(mollieAttempt($ctx)['active_invoice'])->toBe($id)->and(mollieAttempt($ctx)['settled_transaction_id'])->toBeNull()
        ->and(mollieFinancialSnapshot($ctx)['ledger'])->toBe($before['ledger']);
})->with(['credential', 'invoice_currency', 'proof', 'outage', 'status', 'paidAt', 'profileId', 'customerId', 'mandateId', 'metadata', 'amount', 'mode', 'sequenceType', 'id']);

test('a paid POST response cannot settle using a subsequent pending GET', function (): void {
    $ctx = mollieRecurringFixture(molliePaymentContext());
    $ctx->mutatePayment = static fn ($payment) => array_replace($payment, ['status' => 'paid', 'paidAt' => gmdate(DATE_ATOM)]);
    $ctx->payments->createRecurring($ctx->invoice->getId());
    $ctx->mutatePayment = null;
    $ctx->status = 'pending';
    expect(fn () => mollieWebhook($ctx))->toThrow(Payment_Exception::class, 'observations conflict')
        ->and(mollieAttempt($ctx)['settled_transaction_id'])->toBeNull()->and($ctx->invoice->getStatus())->toBe('unpaid');
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    expect($ctx->invoice->getStatus())->toBe('paid')->and($ctx->posts)->toBe(1);
});

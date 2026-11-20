<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/CollectionContext.php';

test('repeated collection scans verify original settlement and leave financial and provider state untouched', function (bool $combined): void {
    $ctx = mollieCollectionContext(molliePaymentContext(), $combined);
    $before = mollieFinancialSnapshot($ctx);
    $requests = [$ctx->requests, $ctx->mandateRequests, $ctx->customerRequests];
    $attempts = $ctx->db->fetchAllAssociative('SELECT * FROM molliepayments_attempt');
    $service = new Box\Mod\Molliepayments\Service();
    $service->setDi($ctx->di);
    foreach ([1, 2] as $run) {
        $service->evaluateRecurringCollections(new Box\Mod\Cron\Event\AfterAdminCronRunEvent());
    }
    $expected = [$ctx->invoice->getId() => 'provisionally_eligible'];
    expect($ctx->collection->batch())->toBe($expected)->and($ctx->collection->batch())->toBe($expected)
        ->and($ctx->collection->batch($ctx->invoice->getId()))->toBe([])
        ->and(mollieFinancialSnapshot($ctx))->toBe($before)->and([$ctx->requests, $ctx->mandateRequests, $ctx->customerRequests])->toBe($requests)
        ->and($ctx->db->fetchAllAssociative('SELECT * FROM molliepayments_attempt'))->toBe($attempts);
})->with([false, true]);

test('collection excludes invoices without matching policy scope and authoritative local evidence', function (string $case, ?string $reason): void {
    $ctx = mollieCollectionContext(molliePaymentContext());
    $id = $ctx->invoice->getId();
    $attempt = $ctx->originalAttempt;
    match ($case) {
        'disabled' => $ctx->db->delete('molliepayments_collection_policy', ['client_id' => 0]),
        'cutoff' => $ctx->db->update('invoice', ['created_at' => '2000-01-01 00:00:00'], ['id' => $id]),
        'currency' => $ctx->invoice->setCurrency('JPY'),
        'zero' => $ctx->item->setPrice('0.00'),
        'deposit' => $ctx->item->setType(Box\Mod\Invoice\Entity\InvoiceItem::TYPE_DEPOSIT),
        'old_key' => $ctx->db->update('molliepayments_attempt', ['credential_fingerprint' => str_repeat('0', 64)], ['id' => $attempt['id']]),
        'rejected' => $ctx->db->update('molliepayments_mandate', ['revocation' => 'rejected'], ['mandate_id' => $ctx->mandateId]),
        'balance' => mollieCredit($ctx, '1.00'),
        'reserved' => $ctx->db->update('molliepayments_attempt', ['active_invoice' => $id], ['id' => $attempt['id']]),
        'gateway_disabled' => $ctx->gateway->setEnabled(false),
        'replaced' => $ctx->invoice->setReplacedByInvoiceId(42),
        'unissued' => $ctx->invoice->setIssued(false),
        'foreign_gateway' => $ctx->gateway->setGateway('Other'),
        'changed_environment' => $ctx->gateway->setTestMode(false),
        'unrelated' => mollieExtraOrder($ctx)->setStatus('active')->setInvoiceOption('issue-invoice')->setUnpaidInvoiceId($id),
        'cancelled' => $ctx->order->setStatus('canceled'),
        'future' => $ctx->invoice->setDueAt(new DateTimeImmutable('+1 day')),
        'unset' => $ctx->invoice->setGateway(null),
        'paused' => $ctx->db->insert('molliepayments_collection_policy', ['client_id' => $ctx->client->getId()]),
        'partial' => $ctx->item->setCharged(true),
        'credit' => $ctx->db->insert('invoice_credit', ['invoice_id' => $id, 'amount' => 1]),
        'competing' => Box\Mod\Invoice\GatewayChargeAttempts::begin($ctx->db, $id, $ctx->gateway->getId()),
        'hold' => Box\Mod\Order\DeletionRecovery::setState($ctx->db, $ctx->order->getId(), 'pending'),
        'first' => $ctx->item->setTask(null),
        'custom' => mollieExtraLine($ctx, 'setup'),
        'period' => $ctx->order->setPeriod('1Y'),
        'product' => $ctx->order->setProductId(123),
        'owner' => $ctx->order->setClientId(123),
        'v2', 'v3', 'absent' => $ctx->db->update('molliepayments_attempt', ['consent_version' => $case === 'absent' ? null : 'order-collection-' . $case], ['id' => $attempt['id']]),
        'missing' => $ctx->db->delete('molliepayments_mandate', ['mandate_id' => $ctx->mandateId]),
        'pending', 'invalid' => $ctx->db->update('molliepayments_mandate', ['provider_status' => $case], ['mandate_id' => $ctx->mandateId]),
        'scope' => $ctx->db->update('molliepayments_mandate', ['scope' => null], ['mandate_id' => $ctx->mandateId]),
        'revoking' => $ctx->db->update('molliepayments_mandate', ['revocation' => 'requested'], ['mandate_id' => $ctx->mandateId]),
    };
    $ctx->em->flush();
    expect($ctx->collection->batch())->toBe($reason === null ? [] : [$id => $reason]);
})->with([
    ['currency', 'gateway_unavailable'], ['zero', 'unsupported_balance'], ['deposit', 'unsupported_balance'],
    ['old_key', 'customer_mapping'], ['rejected', 'mandate_unavailable'], ['balance', 'account_credit'], ['reserved', 'competing_payment'], ['gateway_disabled', null], ['unissued', null],
    ['replaced', null], ['foreign_gateway', null], ['changed_environment', 'customer_mapping'], ['unrelated', 'missing_authorization'], ['cancelled', 'ineligible_order'],
    ['disabled', null], ['cutoff', null], ['future', null], ['unset', null], ['paused', 'customer_paused'],
    ['partial', 'unsupported_balance'], ['credit', 'account_credit'], ['competing', 'competing_payment'], ['hold', 'deletion_hold'],
    ['first', 'unsupported_line'], ['custom', 'unsupported_line'], ['period', 'ineligible_order'], ['owner', 'ineligible_order'],
    ['product', 'missing_authorization'], ['v2', 'missing_authorization'], ['v3', 'missing_authorization'], ['absent', 'missing_authorization'],
    ['missing', 'mandate_unavailable'], ['pending', 'mandate_unavailable'], ['invalid', 'mandate_unavailable'], ['scope', 'mandate_unavailable'], ['revoking', 'mandate_unavailable'],
]);

test('policy administration requires deliberate activation and pause survives a mode change', function (): void {
    require_once dirname(__DIR__) . '/AdminMandateContext.php';
    $ctx = mollieCollectionContext(molliePaymentContext());
    mollieAdminMandates($ctx, false);
    $api = mollieMandateAdminApi($ctx, 'collection_policy', ['CSRFToken' => 'disposable-admin-nonce']);
    expect(fn () => $api->collection_policy(['enabled' => true]))->toThrow(FOSSBilling\Core\Exception\InformationException::class)
        ->and(fn () => $api->collection_policy(['enabled' => true, 'activation_at' => '2000-01-01 00:00:00']))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
    $id = $ctx->client->getId();
    $api->collection_pause(['client_id' => $id, 'paused' => true]);
    $ctx->gateway->setTestMode(false);
    $ctx->em->flush();
    expect($ctx->collection->batch())->toBe([$ctx->invoice->getId() => 'customer_paused']);
    $api->collection_pause(['client_id' => $id, 'paused' => false]);
    expect($ctx->collection->batch())->toBe([$ctx->invoice->getId() => 'customer_mapping']);
    $api->collection_policy(['enabled' => false]);
    expect($ctx->collection->batch())->toBe([]);
    $api->collection_policy(['enabled' => true, 'activation_at' => gmdate('Y-m-d H:i:s', time() + 60)]);
    expect($ctx->collection->batch())->toBe([]);
});

test('selection uses stable invoice id pages and never substitutes another valid mandate', function (): void {
    $ctx = mollieCollectionContext(molliePaymentContext());
    $firstId = $ctx->invoice->getId();
    $copy = $ctx->db->fetchAssociative('SELECT * FROM molliepayments_mandate');
    $copy['id'] = bin2hex(random_bytes(16));
    $copy['mandate_id'] = 'mdt_other';
    $ctx->db->insert('molliepayments_mandate', $copy);
    expect($ctx->collection->batch())->toBe([$firstId => 'provisionally_eligible']);
    $ctx->db->delete('molliepayments_mandate', ['mandate_id' => $ctx->mandateId]);
    mollieAdditionalRecurringInvoice($ctx);
    $ctx->invoice->setGateway($ctx->gateway)->setDueAt(new DateTimeImmutable('-1 day'));
    $ctx->em->flush();
    expect($ctx->collection->batch(limit: 1))->toBe([$firstId => 'mandate_unavailable'])
        ->and($ctx->collection->batch($firstId, 1))->toBe([$ctx->invoice->getId() => 'unsupported_line']);
});

test('native pending payment or broken original settlement excludes renewal', function (bool $pending): void {
    $ctx = mollieCollectionContext(molliePaymentContext());
    $tx = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $ctx->originalAttempt['settled_transaction_id']);
    if ($pending) {
        $tx = new Box\Mod\Invoice\Entity\Transaction();
        $tx->setInvoice($ctx->invoice)->setGateway($ctx->gateway);
        $ctx->em->persist($tx);
    }
    $tx->setStatus('processing')->setTxnStatus('processing');
    $ctx->em->flush();
    expect($ctx->collection->batch())->toBe([$ctx->invoice->getId() => $pending ? 'competing_payment' : 'authorization_review']);
})->with([true, false]);

test('a subscription association even after local cancellation is held without contacting its gateway', function (): void {
    $ctx = mollieCollectionContext(molliePaymentContext());
    $sub = new Box\Mod\Invoice\Entity\Subscription();
    $sub->setRelType('invoice')->setRelId($ctx->originalAttempt['invoice_id'])->setStatus('canceled')->setSid('fixture');
    $ctx->em->persist($sub);
    $ctx->em->flush();
    $ctx->services['invoice/subscription']->shouldNotReceive('hasUncanceledSubscriptionForOrder');
    expect($ctx->collection->batch())->toBe([$ctx->invoice->getId() => 'competing_payment']);
});

test('two settled authorizations covering the same order require review', function (): void {
    $ctx = mollieCollectionContext(molliePaymentContext());
    $renewal = $ctx->invoice;
    mollieAdditionalRecurringInvoice($ctx);
    $ctx->paymentId = 'tr_anotherfirst';
    $ctx->status = 'open';
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setUnpaidInvoiceId($renewal->getId());
    $renewal->setCreatedAt(new DateTimeImmutable());
    $ctx->em->flush();
    expect($ctx->collection->batch())->toBe([$renewal->getId() => 'ambiguous_authorization']);
});

test('activation during the second local DST hour excludes older invoices from its first occurrence', function (): void {
    $zone = date_default_timezone_get();
    try {
        date_default_timezone_set('Europe/Amsterdam');
        expect(Box\Mod\Molliepayments\Support\Timestamps::hostCutoff('2026-10-25 01:05:00'))->toBe('2026-10-25 02:59:59');
    } finally {
        date_default_timezone_set($zone);
    }
});

test('policy actions reject guest identity and missing write nonce before updating flags', function (string $action, bool $guest): void {
    require_once dirname(__DIR__) . '/AdminMandateContext.php';
    $ctx = mollieCollectionContext(molliePaymentContext());
    mollieAdminMandates($ctx, false);
    $api = mollieMandateAdminApi($ctx, $action);
    if ($guest) {
        $api->setIdentity(new FOSSBilling\Core\Identity\Guest());
    }
    $before = $ctx->db->fetchAllAssociative('SELECT * FROM molliepayments_collection_policy');
    expect(fn () => $api->{$action}(['enabled' => false, 'paused' => true, 'client_id' => $ctx->client->getId()]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, $guest ? 'Administrator authentication' : 'CSRF')
        ->and($ctx->db->fetchAllAssociative('SELECT * FROM molliepayments_collection_policy'))->toBe($before);
})->with(['collection_pause', 'collection_policy'])->with([false, true]);

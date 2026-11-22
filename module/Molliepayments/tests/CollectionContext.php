<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Molliepayments\RecurringCollectionService;
use Box\Mod\Molliepayments\Support\Timestamps;

require_once __DIR__ . '/MandateContext.php';
require_once __DIR__ . '/MultiOrderContext.php';

function mollieCollectionContext(object $ctx, bool $combined = false): object
{
    mollieOnboarding($ctx);
    $ctx->di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $other = $combined ? mollieExtraOrder($ctx) : null;
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->originalAttempt = mollieAttempt($ctx);
    mollieAdditionalRecurringInvoice($ctx);
    $ctx->invoice->setGateway($ctx->gateway)->setDueAt(new DateTimeImmutable('-1 day'));
    $ctx->item->setTask(InvoiceItem::TASK_RENEW)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $ctx->order->setStatus('active')->setInvoiceOption('issue-invoice')->setUnpaidInvoiceId($ctx->invoice->getId());
    if ($other) {
        $other->setStatus('active')->setInvoiceOption('issue-invoice')->setUnpaidInvoiceId($ctx->invoice->getId());
        $item = clone $ctx->item;
        $item->setRelId((string) $other->getId());
        $ctx->em->persist($item);
    }
    $ctx->em->flush();
    $ctx->db->insert('molliepayments_collection_policy', ['client_id' => 0, 'activation_at' => Timestamps::now(-600)]);
    $ctx->collection = new RecurringCollectionService($ctx->di);

    return $ctx;
}

function mollieNativeRenewal(object $ctx, array $otherOrders = []): object
{
    $ctx->di['period'] = $ctx->di->protect(static fn (string $code) => new FOSSBilling\Core\Period($code));
    foreach ([$ctx->order, ...$otherOrders] as $order) {
        $order->setUnpaidInvoiceId(null)->setExpiresAt(new DateTimeImmutable('-1 day'));
    }
    $ctx->em->flush();
    $ctx->services['system']->shouldReceive('getParamValue')->byDefault()->andReturn(null);
    $clients = Mockery::mock(Box\Mod\Client\Service::class);
    $clients->shouldReceive('isClientTaxable')->andReturn(false);
    $clients->shouldReceive('toApiArray')->andReturn([]);
    $ctx->services['client'] = $clients;
    $tax = Mockery::mock(Box\Mod\Invoice\ServiceTax::class);
    $tax->shouldReceive('getTaxRateForClient')->andReturn(0);
    $ctx->services['invoice/tax'] = $tax;
    $ctx->invoiceService->shouldReceive('getNextInvoiceNumber')->andReturn(100);
    $invoice = $otherOrders ? $ctx->invoiceService->generateMergedInvoiceForOrders([$ctx->order, ...$otherOrders], applyPromo: false)
        : $ctx->invoiceService->generateForOrder($ctx->order, applyPromo: false);
    $ctx->invoiceService->issueInvoice($invoice, ['defer_issue_event' => true]);
    expect($invoice->isIssued())->toBeTrue()->and($invoice->getGateway())->toBeNull();

    return $invoice;
}

function mollieCheckIssuedRenewalHold(object $ctx, string $name, string $value): void
{
    $id = $ctx->invoice->getId();
    $orderId = $ctx->db->fetchOne('SELECT rel_id FROM invoice_item WHERE invoice_id = ? AND rel_id <> ?', [$id, (string) $ctx->order->getId()]);
    expect((int) $orderId)->not->toBe($ctx->order->getId());
    $snapshot = static fn () => [mollieFinancialSnapshot($ctx), $ctx->db->fetchAllAssociative('SELECT * FROM molliepayments_attempt'),
        $ctx->requests, $ctx->customerRequests, $ctx->mandateRequests];
    $before = $snapshot();
    expect($ctx->collection->cronPage())->toBe([$id => 'provisionally_eligible']);
    if ($name === 'request') {
        $ctx->db->insert('client_order_cancel_request', ['client_order_id' => $orderId, 'client_id' => $ctx->client->getId(), 'status' => 'pending']);
    } else {
        $ctx->db->insert('client_order_meta', ['client_order_id' => $orderId, 'name' => $name, 'value' => $value]);
    }
    expect($ctx->collection->cronPage())->toBe([$id => 'renewal_cancellation_hold'])
        ->and($ctx->collection->batch())->toBe([$id => 'renewal_cancellation_hold']);
    if ($name === 'request') {
        $ctx->db->update('client_order_cancel_request', ['status' => 'withdrawn'], ['client_order_id' => $orderId]);
    } else {
        $ctx->db->update('client_order_meta', ['value' => '0'], ['client_order_id' => $orderId, 'name' => $name]);
    }
    expect($ctx->collection->cronPage())->toBe([$id => 'provisionally_eligible'])->and($snapshot())->toBe($before);
}

function mollieConflictingCollectionMapping(object $ctx): void
{
    $row = $ctx->db->fetchAssociative('SELECT * FROM molliepayments_customer');
    $row['id'] = $row['idempotency_key'] = bin2hex(random_bytes(16));
    $row['environment'] = 'live';
    $ctx->db->insert('molliepayments_customer', $row);
}

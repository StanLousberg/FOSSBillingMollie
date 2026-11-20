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

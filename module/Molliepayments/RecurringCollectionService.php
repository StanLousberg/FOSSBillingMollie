<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\GatewayChargeAttempts;
use Box\Mod\Invoice\PendingPayments;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Repository\CustomerRepository;
use Box\Mod\Molliepayments\Repository\MandateRepository;
use Box\Mod\Molliepayments\Support\RecurringEligibility;
use Box\Mod\Molliepayments\Support\Timestamps;
use Box\Mod\Order\Entity\Order;

final class RecurringCollectionService
{
    public function __construct(private readonly \Pimple\Container $di)
    {
    }

    /** Keyset page of provisional outcomes, keyed by native invoice ID. */
    public function batch(int $afterId = 0, int $limit = 25): array
    {
        $em = $this->di['em'];
        $db = $em->getConnection();
        $cutoff = $db->fetchOne('SELECT activation_at FROM molliepayments_collection_policy WHERE client_id = 0');
        if (!$cutoff || $cutoff > Timestamps::now()) {
            return [];
        }
        Support\Compatibility::assertHost(collection: true);
        $limit = max(1, min(100, $limit));
        $ids = $db->fetchFirstColumn("SELECT i.id FROM invoice i JOIN client c ON c.id = i.client_id AND c.status = 'active' JOIN pay_gateway g ON g.id = i.gateway_id
            WHERE i.id > ? AND i.issued = TRUE AND i.status = 'unpaid' AND i.replaced_by_invoice_id IS NULL
            AND i.paid_at IS NULL AND i.subscription_payment_draft = FALSE AND i.debit_note_for_invoice_id IS NULL AND i.credit_note_for_invoice_id IS NULL
            AND i.created_at > ? AND i.due_at <= ? AND g.gateway = 'MolliePayments' AND g.enabled = TRUE
            ORDER BY i.id LIMIT $limit", [$afterId, Timestamps::hostCutoff($cutoff), date('Y-m-d H:i:s')]);
        $results = [];
        foreach ($ids as $id) {
            $invoice = $em->find(Invoice::class, (int) $id);
            if ($invoice !== null) {
                $em->refresh($invoice);
                $results[$id] = $this->reason($invoice);
            }
        }

        return $results;
    }

    private function reason(Invoice $invoice): string
    {
        $em = $this->di['em'];
        $db = $em->getConnection();
        $id = (int) $invoice->getId();
        $client = (int) $invoice->getClientId();
        if ($db->fetchOne('SELECT 1 FROM molliepayments_collection_policy WHERE client_id = ?', [$client])) {
            return 'customer_paused';
        }
        if (PendingPayments::forInvoice($db, $id) || GatewayChargeAttempts::pending($db, $id)
            || (new AttemptRepository($db))->active($id)
            || $db->fetchOne('SELECT 1 FROM invoice_card_charge WHERE invoice_id = ? AND attempts > 0', [$id])
            || $db->fetchOne('SELECT 1 FROM ' . $db->quoteSingleIdentifier('transaction') . ' WHERE invoice_id = ?', [$id])) {
            return 'competing_payment';
        }
        $native = $this->di['mod_service']('Invoice');
        if ($native->invoiceHasDeletionHold($invoice)) {
            return 'deletion_hold';
        }
        if ($db->fetchOne('SELECT 1 FROM invoice_credit WHERE invoice_id = ?', [$id])
            || $this->di['mod_service']('Client', 'Balance')->getBalanceSumByClientId($client) > 0) {
            return 'account_credit';
        }
        $gateway = $invoice->getGateway();
        if (!$gateway || !$gateway->isAllowSingle() || !in_array($invoice->getCurrency(), $this->di['mod_service']('Invoice', 'PayGateway')->getAcceptedCurrencies($gateway), true)) {
            return 'gateway_unavailable';
        }
        $payments = new PaymentService($this->di);
        try {
            $payments->outstanding($invoice);
        } catch (\Payment_Exception) {
            return 'unsupported_balance';
        }
        $orders = [];
        foreach ($native->getInvoiceItemRepository()->findByInvoiceId($id) as $item) {
            $em->refresh($item);
            $orderId = $item->getOrderId() ?? \Box\Mod\Invoice\ServiceInvoiceItem::resolveOrderReference($item->getType(), $item->getUnit(), $item->getRelId());
            if (!$orderId || $item->getType() !== InvoiceItem::TYPE_ORDER || $item->getTask() !== InvoiceItem::TASK_RENEW
                || $item->getStatus() !== InvoiceItem::STATUS_PENDING_PAYMENT
                || ($item->getRelId() !== null && $item->getRelId() !== (string) $orderId) || isset($orders[$orderId])) {
                return 'unsupported_line';
            }
            $order = $em->find(Order::class, $orderId);
            if ($order !== null) {
                $em->refresh($order);
            }
            if (!$order || $order->getStatus() !== Order::STATUS_ACTIVE || $order->getInvoiceOption() !== 'issue-invoice' || !$item->getPeriod() || $item->getPeriod() !== $order->getPeriod()
                || $order->getCurrency() !== $invoice->getCurrency() || $order->getClientId() !== $client || $order->getUnpaidInvoiceId() !== $id) {
                return 'ineligible_order';
            }
            // Core can contact Stripe to confirm a canceled subscription. Any local association requires review here.
            $legacy = InvoiceItemRepository::normalizedLegacyPaidOrderReference($db, 'line.rel_id');
            if (PendingPayments::forOrder($db, $orderId) || $db->fetchOne("SELECT 1 FROM subscription s JOIN invoice_item line ON line.invoice_id = s.rel_id
                WHERE s.rel_type = 'invoice' AND line.type = 'order' AND
                (line.order_id = ? OR (line.order_id IS NULL AND $legacy = ?)) LIMIT 1", [$orderId, (string) $orderId])) {
                return 'competing_payment';
            }
            $orders[$orderId] = true;
        }

        if ($orders === []) {
            return 'unsupported_line';
        }

        $environment = $gateway->isTestMode() ? 'test' : 'live';
        $mapping = (new CustomerRepository($db))->find($client, (int) $gateway->getId(), $environment);
        if (!$mapping || $mapping['status'] !== 'ready' || $mapping['deletion_due_at'] !== null) {
            return 'customer_mapping';
        }

        return $this->authorizationReason($invoice, $mapping, $orders, $payments);
    }

    private function authorizationReason(Invoice $invoice, array $mapping, array $orders, PaymentService $payments): string
    {
        $em = $this->di['em'];
        $db = $em->getConnection();
        $client = (int) $invoice->getClientId();
        $attempts = $db->fetchAllAssociative("SELECT * FROM molliepayments_attempt WHERE client_id = ? AND gateway_id = ? AND environment = ?
            AND currency = ? AND status = 'paid' AND consent_version = ? ORDER BY id LIMIT 51",
            [$client, $mapping['gateway_id'], $mapping['environment'], $invoice->getCurrency(), PaymentService::CONSENT_VERSION]);
        if (count($attempts) > 50) {
            return 'authorization_review';
        }
        $proof = null;
        foreach ($attempts as $row) {
            $attempt = AttemptRepository::normalize($row);
            try {
                $scope = $payments->assertAuthorization($attempt);
                $payments->assertSettledTransaction($attempt);
            } catch (\Payment_Exception) {
                return 'authorization_review';
            }
            $request = json_decode($attempt['request'], true, flags: JSON_THROW_ON_ERROR);
            if (Timestamps::hostCutoff($attempt['consent_accepted_at']) > $invoice->getCreatedAt()?->format('Y-m-d H:i:s')
                || $request['customerId'] !== $mapping['customer_id'] || $request['metadata']['customer_mapping'] !== $mapping['id']
                || $request['metadata']['profile_id'] !== $mapping['profile_id']) {
                continue;
            }
            foreach ($scope['recurring_orders'] as $original) {
                if (!array_key_exists('product_id', $original) || ($original['currency'] ?? null) !== $invoice->getCurrency()) {
                    return 'authorization_review';
                }
            }
            $coverage = RecurringEligibility::applicability($em, $scope['recurring_orders'], $client, $invoice->getCurrency());
            if (array_diff(array_keys($orders), array_column($coverage['applicable_orders'], 'order_id')) !== []) {
                continue;
            }
            if ($proof !== null) {
                return 'ambiguous_authorization';
            }
            $proof = $attempt;
        }
        if (!$proof) {
            return 'missing_authorization';
        }
        if (!$payments->collectionGatewayMatches($mapping, $proof)) {
            return 'customer_mapping';
        }
        $mandate = $proof['mandate_id'] ? (new MandateRepository($db))->find($mapping['id'], $proof['mandate_id']) : null;
        if ($proof['onboarding_status'] !== 'ready' || !$proof['mandate_verified_at'] || $proof['mandate_status'] !== 'valid'
            || !$mandate || !$mandate['verified_at'] || $mandate['status'] !== 'valid' || $mandate['provider_status'] !== 'valid'
            || $mandate['scope'] !== 'customer-not-present' || $mandate['revocation'] !== null || $mandate['error'] !== null) {
            return 'mandate_unavailable';
        }

        return 'provisionally_eligible';
    }
}

<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\GatewayChargeAttempts;
use Box\Mod\Invoice\PendingPayments;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Repository\CustomerRepository;
use Box\Mod\Molliepayments\Repository\MandateRepository;
use Box\Mod\Molliepayments\Support\RecurringEligibility;
use Box\Mod\Molliepayments\Support\Timestamps;
use Box\Mod\Order\Entity\ClientOrderCancelRequest;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Entity\OrderMeta;
use Box\Mod\Order\Service as OrderService;

final class RecurringCollectionService
{
    public function __construct(private readonly \Pimple\Container $di)
    {
    }

    /** Keyset page of provisional outcomes, keyed by native invoice ID. */
    public function batch(int $afterId = 0, int $limit = 25, bool $renewalsOnly = false): array
    {
        $cutoff = $this->previewCutoff();

        return $cutoff === null ? [] : $this->evaluate($this->candidateIds($cutoff, $afterId, PHP_INT_MAX, max(1, min(100, $limit)), $renewalsOnly));
    }

    /** Advance past every selected renewal, including those excluded during evaluation. */
    public function cronPage(): array
    {
        $cutoff = $this->previewCutoff();
        if ($cutoff === null) {
            return [];
        }
        $db = $this->di['em']->getConnection();
        $pool = $this->di['cache'];
        $item = $pool->getItem('molliepayments.preview.' . hash('sha256', $cutoff));
        [$after, $end] = $item->get() ?? [0, 0];
        if ($after >= $end) {
            $after = 0;
            $end = (int) $db->fetchOne('SELECT MAX(id) FROM invoice');
        }
        $ids = $this->candidateIds($cutoff, $after, $end, 25, renewalsOnly: true);
        $last = count($ids) < 25 ? $end : (int) end($ids);
        $results = $this->evaluate($ids);
        $item->set([$last, $end])->expiresAfter(null);
        if (!$pool->save($item)) {
            throw new \RuntimeException('Preview cursor unavailable.');
        }

        return $results;
    }

    private function previewCutoff(): ?string
    {
        $cutoff = $this->di['em']->getConnection()->fetchOne('SELECT activation_at FROM molliepayments_collection_policy WHERE client_id = 0');

        return $cutoff && $cutoff <= Timestamps::now() ? $cutoff : null;
    }

    private function candidateIds(string $cutoff, int $afterId, int $end, int $limit, bool $renewalsOnly = false): array
    {
        Support\Compatibility::assertHost(collection: true);
        $em = $this->di['em'];
        $db = $em->getConnection();
        // The diagnostic batch also explains non-renewal lines. Cron spends its budget only on renewals.
        $renewal = $renewalsOnly ? "AND EXISTS (SELECT 1 FROM invoice_item ii WHERE ii.invoice_id = i.id AND ii.type = 'order' AND ii.task = 'renew')" : '';

        return $db->fetchFirstColumn("SELECT i.id FROM invoice i JOIN client c ON c.id = i.client_id AND c.status = 'active' LEFT JOIN pay_gateway g ON g.id = i.gateway_id
            WHERE i.id > ? AND i.id <= ? AND i.issued = TRUE AND i.status = 'unpaid' AND i.replaced_by_invoice_id IS NULL
            AND i.paid_at IS NULL AND i.subscription_payment_draft = FALSE AND i.debit_note_for_invoice_id IS NULL AND i.credit_note_for_invoice_id IS NULL
            AND i.created_at > ? AND i.due_at <= ? AND (i.gateway_id IS NULL OR (g.gateway = 'MolliePayments' AND g.enabled = TRUE))
            $renewal ORDER BY i.id LIMIT $limit", [$afterId, $end, Timestamps::hostCutoff($cutoff), date('Y-m-d H:i:s')]);
    }

    private function evaluate(array $ids): array
    {
        $em = $this->di['em'];
        $results = [];
        foreach ($ids as $id) {
            try {
                $invoice = $em->find(Invoice::class, (int) $id);
                if ($invoice !== null) {
                    $em->refresh($invoice);
                    $eligibility = $this->eligibility($invoice);
                    $results[$id] = is_array($eligibility) ? 'provisionally_eligible' : $eligibility;
                }
            } catch (\Throwable) {
                $results[$id] = 'evaluation_failed';
                $this->di['logger']->warning('MolliePayments preview could not evaluate invoice {id}.', ['id' => (int) $id]);
            }
        }

        return $results;
    }

    /** Internal creation gate. The caller repeats this under the native invoice lock before reserving. */
    public function chargeContext(Invoice $invoice): array
    {
        $policy = $this->di['em']->getConnection()->fetchAssociative('SELECT activation_at, charge_activation_at FROM molliepayments_collection_policy WHERE client_id = 0');
        foreach (['activation_at', 'charge_activation_at'] as $field) {
            $value = $policy[$field] ?? null;
            $instant = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC')) : false;
            if (!$instant || $instant->format('Y-m-d H:i:s') !== $value || $value > Timestamps::now()) {
                throw new \Payment_Exception('Recurring payment creation is disabled.', [], 409);
            }
        }
        $id = (int) $invoice->getId();
        // Terminal recurring attempts release checkout, but another debit requires separate authorization.
        if ($this->di['em']->getConnection()->fetchOne('SELECT 1 FROM molliepayments_attempt WHERE invoice_id = ? AND mandate_id IS NOT NULL AND consent_version IS NULL', [$id])) {
            throw new \Payment_Exception('Recurring payment already attempted for this invoice.', [], 409);
        }
        if (!$this->candidateIds(max($policy), $id - 1, $id, 1, renewalsOnly: true)) {
            throw new \Payment_Exception('Invoice is outside the recurring charge policy.', [], 409);
        }
        $context = $this->eligibility($invoice);
        if (!is_array($context)) {
            throw new \Payment_Exception('Invoice is ineligible for recurring collection: ' . $context, [], 409);
        }

        return $context;
    }

    private function eligibility(Invoice $invoice): string|array
    {
        $em = $this->di['em'];
        $db = $em->getConnection();
        $id = (int) $invoice->getId();
        $client = (int) $invoice->getClientId();
        if ($db->fetchOne('SELECT 1 FROM molliepayments_collection_policy WHERE client_id = ?', [$client])) {
            return 'customer_paused';
        }
        $gateway = $invoice->getGateway();
        if ($gateway === null) {
            $enabled = $em->getRepository(PayGateway::class)->findBy(['gateway' => 'MolliePayments', 'enabled' => true], null, 2);
            if (count($enabled) !== 1) {
                return 'gateway_unavailable';
            }
            $gateway = $enabled[0];
            $em->refresh($gateway);
            if ($db->fetchOne("SELECT 1 FROM molliepayments_customer WHERE client_id = ? AND status <> 'deleted'
                AND (gateway_id <> ? OR environment <> ?) LIMIT 1", [$client, $gateway->getId(), $gateway->isTestMode() ? 'test' : 'live'])) {
                return 'customer_mapping';
            }
            if ($db->fetchOne("SELECT 1 FROM pay_gateway_customer WHERE client_id = ? AND saved_cards = TRUE
                AND default_payment_method IS NOT NULL AND default_payment_method <> '' LIMIT 1", [$client])) {
                return 'competing_payment';
            }
        } else {
            $em->refresh($gateway);
        }
        if (!$gateway->isEnabled() || $gateway->getGateway() !== 'MolliePayments') {
            return 'gateway_unavailable';
        }
        if (PendingPayments::forInvoice($db, $id) || GatewayChargeAttempts::pending($db, $id)
            || (new AttemptRepository($db))->active($id)
            || $db->fetchOne('SELECT 1 FROM invoice_card_charge WHERE invoice_id = ? AND attempts > 0', [$id])
            || $this->hasCompetingTransaction($invoice, $gateway)) {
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
        if (!$gateway->isAllowSingle() || !in_array($invoice->getCurrency(), $this->di['mod_service']('Invoice', 'PayGateway')->getAcceptedCurrencies($gateway), true)) {
            return 'gateway_unavailable';
        }
        $items = $native->getInvoiceItemRepository()->findByInvoiceId($id);
        foreach ($items as $item) {
            $em->refresh($item);
        }
        $customer = $em->find(\Box\Mod\Client\Entity\Client::class, $client);
        if ($customer === null) {
            return 'unsupported_balance';
        }
        $em->refresh($customer);
        $payments = new PaymentService($this->di);
        try {
            $amount = $payments->outstanding($invoice);
        } catch (\Payment_Exception) {
            return 'unsupported_balance';
        }
        $orders = [];
        foreach ($items as $item) {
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
            // Core's hasRenewalHold() is private. Read the same live request and metadata after issuance.
            $meta = $em->getRepository(OrderMeta::class);
            if ($em->getRepository(ClientOrderCancelRequest::class)->findPendingByOrderId($orderId) !== null
                || $meta->findOneBy(['order' => $order, 'name' => OrderService::META_CANCEL_AT_PERIOD_END, 'value' => '1']) !== null
                || $meta->findOneBy(['order' => $order, 'name' => OrderService::META_SCHEDULED_CANCEL_CLAIM, 'value' => ['1', '2']]) !== null) {
                return 'renewal_cancellation_hold';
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

        return $this->authorization($invoice, $mapping, $orders, $payments, $amount);
    }

    private function hasCompetingTransaction(Invoice $invoice, PayGateway $gateway): bool
    {
        $db = $this->di['em']->getConnection();
        $table = $db->quoteSingleIdentifier('transaction');
        // processTransaction() records verified terminal non-payments as processed zero-value callbacks.
        $rows = $db->fetchAllAssociative("SELECT t.status, t.txn_status, t.txn_id, t.currency, t.type, t.amount, t.error, t.error_code,
                a.payment_id, a.status AS provider_status, a.currency AS provider_currency
            FROM $table t LEFT JOIN molliepayments_attempt a ON a.invoice_id = t.invoice_id AND a.gateway_id = t.gateway_id
                AND a.payment_id = t.txn_id AND a.gateway_id = ? AND a.client_id = ? AND a.environment = ?
                AND a.active_invoice IS NULL AND a.settled_transaction_id IS NULL AND a.error IS NULL
            WHERE t.invoice_id = ? ORDER BY t.id LIMIT 26", [$gateway->getId(), $invoice->getClientId(), $gateway->isTestMode() ? 'test' : 'live', $invoice->getId()]);
        if (count($rows) > 25) {
            return true;
        }
        foreach ($rows as $row) {
            if ($row['status'] !== 'processed' || $row['type'] !== \Payment_Transaction::TXTYPE_UNKNOWN
                || $row['error'] !== null || $row['error_code'] !== null || $row['amount'] === null || Support\Amount::minor((string) $row['amount']) !== 0
                || !in_array($row['txn_status'], ['failed', 'expired', 'canceled'], true) || $row['provider_status'] !== $row['txn_status']
                || $row['payment_id'] !== $row['txn_id'] || $row['provider_currency'] !== $row['currency'] || $row['currency'] !== $invoice->getCurrency()) {
                return true;
            }
        }

        return false;
    }

    private function authorization(Invoice $invoice, array $mapping, array $orders, PaymentService $payments, string $amount): string|array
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

        return ['invoice_id' => (int) $invoice->getId(), 'client_id' => $client, 'gateway_id' => (int) $mapping['gateway_id'],
            'environment' => $mapping['environment'], 'mapping_id' => $mapping['id'], 'customer_id' => $mapping['customer_id'],
            'profile_id' => $mapping['profile_id'], 'mandate_id' => $proof['mandate_id'], 'first_attempt_id' => $proof['id'],
            'first_payment_id' => $proof['payment_id'], 'method' => $mandate['method'], 'amount' => $amount, 'currency' => $invoice->getCurrency()];
    }
}

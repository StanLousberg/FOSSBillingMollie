<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Exception\RetryableCallbackException;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Order\Entity\Order;
use Doctrine\DBAL\LockMode;
use FOSSBilling\Core\Doctrine\NamedLock;
use Mollie\Api\Resources\Payment;

final class SubscriptionRenewal
{
    public const string UNASSIGNED_RECEIPT_NOTE = 'Verified Mollie subscription payment has no safe renewal invoice for allocation.';
    public const string INVOICE_ALLOCATION_NOTE = 'Verified Mollie subscription payment requires allocation review for invoice #';

    public function __construct(private readonly \Pimple\Container $di)
    {
    }

    /** The provider payment was retrieved with this gateway's saved credential. */
    public function process(Transaction $tx, PayGateway $gateway, Payment $payment, string $environment, string $key, PaymentService $payments): void
    {
        $gatewayId = (int) $gateway->getId();
        $sid = $payment->subscriptionId;
        $em = $this->di['em'];
        $invoiceService = $this->di['mod_service']('Invoice');
        if (!method_exists($invoiceService, 'recordGatewayPayment')) {
            throw new \Payment_Exception('This FOSSBilling revision lacks native subscription receipt processing.', [], 409);
        }
        $subscription = $em->getRepository(Subscription::class)->findOneBy(['sid' => $sid, 'payGateway' => $gateway]);
        $db = $em->getConnection();
        $attempt = $db->fetchAssociative('SELECT * FROM molliepayments_attempt WHERE subscription_id = ? AND gateway_id = ? AND environment = ?', [$sid, $gatewayId, $environment]);
        $marker = ((array) $payment->metadata)['subscription_attempt'] ?? null;
        if (!$attempt && $subscription === null && is_string($marker) && preg_match('/^[a-f0-9]{32}$/D', $marker)) {
            $attempt = $db->fetchAssociative('SELECT * FROM molliepayments_attempt WHERE id = ? AND gateway_id = ? AND environment = ? AND subscription_id IS NULL', [$marker, $gatewayId, $environment]);
        }
        $request = $attempt ? json_decode($attempt['subscription_request'] ?? 'null', true, 512, JSON_THROW_ON_ERROR) : null;
        $method = $payment->method instanceof \BackedEnum ? $payment->method->value : $payment->method;
        $status = $payment->status instanceof \BackedEnum ? $payment->status->value : $payment->status;
        $failed = in_array($status, ['failed', 'canceled', 'expired'], true);
        $chargeback = $payment->hasChargebacks() || $payment->amountChargedBack !== null;
        $sequence = $payment->sequenceType instanceof \BackedEnum ? $payment->sequenceType->value : $payment->sequenceType;
        if ($environment !== 'test' || !$attempt || !is_array($request)
            || $attempt['status'] !== 'paid' || $attempt['settled_transaction_id'] === null
            || !hash_equals($attempt['credential_fingerprint'], hash_hmac('sha256', $attempt['id'], $key))
            || $tx->getGateway()?->getId() !== $gatewayId
            || ($tx->getTxnId() !== null && $tx->getTxnId() !== $payment->id)
            || $payment->resource !== 'payment' || $sequence !== 'recurring' || $payment->mode !== $environment
            || $payment->customerId !== $request['customer'] || ($payment->profileId ?? null) !== $request['profile']
            || ($payment->mandateId !== $request['mandate'] && (!$failed || $payment->mandateId !== null))
            || (isset($request['method']) && ($method !== null || $status === 'paid') && $method !== $request['method'])
            || ($attempt['subscription_id'] === null && array_diff_assoc($request['metadata'] ?? [], (array) $payment->metadata) !== [])) {
            throw new \Payment_Exception('Subscription payment does not match the saved Mollie authorization.', [], 409);
        }
        $attempt = AttemptRepository::normalize($attempt);
        $authorized = $payments->assertAuthorization($attempt);
        $payments->assertSettledTransaction($attempt, requirePaidInvoice: !$chargeback);
        $first = json_decode($attempt['request'], true, 512, JSON_THROW_ON_ERROR);
        if (count($authorized['recurring_orders']) !== 1 || $authorized['one_time_orders'] !== []
            || (int) $authorized['recurring_orders'][0]['order_id'] !== (int) $attempt['subscription_order_id']
            || $first['customerId'] !== $request['customer'] || $first['metadata']['profile_id'] !== $request['profile']
            || $attempt['mandate_id'] !== $request['mandate']) {
            throw new \Payment_Exception('Subscription does not match the original first payment.', [], 409);
        }
        $source = $em->find(Invoice::class, (int) $attempt['invoice_id']);
        $client = $em->find(Client::class, (int) $attempt['client_id']);
        if (!$source instanceof Invoice || $source->getClientId() !== (int) $attempt['client_id']
            || !$client instanceof Client || (!$chargeback && $source->getStatus() !== Invoice::STATUS_PAID)
            || $invoiceService->getOrderIdFromInvoice($source->getId()) !== (int) $attempt['subscription_order_id']) {
            throw new \Payment_Exception('Subscription source invoice could not be verified.', [], 409);
        }
        if (!$chargeback && $tx->getStatus() === Transaction::STATUS_PROCESSED && $tx->getGatewayCompletionState() === Transaction::GATEWAY_COMPLETION_DONE) {
            return;
        }
        if (!in_array($tx->getStatus(), [Transaction::STATUS_PROCESSING, Transaction::STATUS_PROCESSED], true) || $db->isTransactionActive()) {
            throw new \Payment_Exception('A committed native transaction claim is required.', [], 409);
        }
        if ($subscription === null && $attempt['subscription_terminated_at'] === null) {
            throw new RetryableCallbackException('Mollie subscription registration is pending. Retry after subscription recovery.');
        }
        if (!$subscription instanceof Subscription || $subscription->getRelType() !== 'invoice'
            || $subscription->getRelId() !== $source->getId() || $subscription->getClientId() !== $client->getId()
            || $subscription->getPeriod() !== $authorized['recurring_orders'][0]['period']) {
            throw new \Payment_Exception('Native subscription does not match the saved Mollie authorization.', [], 409);
        }
        if ($chargeback) {
            $receipt = $em->getRepository(ClientBalance::class)->findOneBy(['gatewayReceiptKey' => hash('sha256', $gatewayId . ':' . $payment->id)]);
            $original = $receipt?->getGatewayTransactionId() === null ? null : $em->find(Transaction::class, $receipt->getGatewayTransactionId());
            if ($original !== null) {
                $em->refresh($original);
            }
            $invoice = $original?->getInvoice();
            $deliveryInvoice = $tx->getInvoice()?->getId();
            if ($status !== 'paid' || !$payment->isPaid() || !$original instanceof Transaction
                || $receipt->getClient()?->getId() !== $client->getId()
                || Amount::minor((string) $receipt->getAmount()) !== Amount::minor($payment->amount->value)
                || $original->getStatus() !== Transaction::STATUS_PROCESSED || $original->getTxnStatus() !== 'paid'
                || $original->getType() !== \Payment_Transaction::TXTYPE_PAYMENT || $original->getTxnId() !== $payment->id
                || $original->getGateway()?->getId() !== $gatewayId || $original->getSId() !== $sid
                || $original->getOriginalInvoiceId() !== $source->getId()
                || $original->getCurrency() !== $payment->amount->currency
                || Amount::minor((string) $original->getAmount()) !== Amount::minor($payment->amount->value)
                || ($invoice !== null && ($invoice->getClientId() !== $client->getId() || $invoice->getCurrency() !== $original->getCurrency()))
                || ($deliveryInvoice !== null && !in_array($deliveryInvoice, [$source->getId(), $invoice?->getId()], true))) {
                throw new \Payment_Exception('Mollie chargeback requires a verified original subscription receipt.', [], 409);
            }
            $payments->reviewChargebacks($payment, $key, $attempt, $original, $tx);

            return;
        }
        if (!$failed && $status !== 'paid') {
            $tx->setTxnId($payment->id)->setSId($sid)->setTxnStatus($status)->setStatus(Transaction::STATUS_RECEIVED);
            $em->flush();

            return;
        }
        $paidAt = $this->providerDate($payment->paidAt);
        $createdAt = $this->providerDate($payment->createdAt);
        $amount = $failed ? 0 : Amount::minor($payment->amount->value);
        $currency = $payment->amount->currency;
        if ($createdAt === null || $createdAt > new \DateTimeImmutable('+5 minutes')
            || (!$failed && ($paidAt === null || $paidAt < $createdAt || $paidAt > new \DateTimeImmutable('+5 minutes')
                || $amount <= 0 || !preg_match('/^[A-Z]{3}$/D', $currency) || $payment->hasRefunds()))) {
            throw new \Payment_Exception('Subscription receipt is missing valid paid evidence.', [], 409);
        }

        $lock = 'mp:renewal:' . hash('sha256', $sid);
        $lock = substr($lock, 0, 64);
        if (!NamedLock::acquire($db, $lock)) {
            throw new \Payment_Exception('Subscription receipt is being processed. Retry later.', [], 409);
        }
        try {
            $description = 'Mollie subscription payment ' . $payment->id;
            $existing = !$failed && $invoiceService->gatewayReceiptExists($gatewayId, $payment->id, $client, $amount / 100, $description, 'transaction');
            $target = $tx->getInvoice();
            if (!$existing && $tx->getStatus() !== Transaction::STATUS_PROCESSING) {
                throw new \Payment_Exception('Native receipt completion has no matching receipt.', [], 409);
            }
            if ($existing) {
                $tx->setAmount(Amount::decimal($amount))->setCurrency($currency);
            }
            $order = $em->find(Order::class, (int) $attempt['subscription_order_id']);
            if ($order instanceof Order) {
                $em->refresh($order);
            }
            if (!$existing) {
                if ($tx->getOriginalInvoiceId() !== null) {
                    if ($tx->getOriginalInvoiceId() !== $source->getId() || $tx->getSId() !== $sid || $tx->getTxnId() !== $payment->id
                        || ($target !== null && (!$order instanceof Order || !$this->matchesRenewal($target, $order, $subscription)))) {
                        throw new \Payment_Exception('Stored subscription receipt association conflicts.', [], 409);
                    }
                } else {
                    if ($target !== null && $target->getId() !== $source->getId()) {
                        throw new \Payment_Exception('Subscription callback invoice conflicts with its source.', [], 409);
                    }
                    $prior = $this->failedRenewal($gatewayId, $sid, $source->getId(), $payment->id, $createdAt);
                    $target = is_int($prior) ? $em->find(Invoice::class, $prior) : null;
                    if ($target instanceof Invoice) {
                        $em->refresh($target);
                    }
                    if ($prior === false && $subscription->getStatus() === 'active' && $order instanceof Order && $order->getClientId() === $client->getId()
                        && $order->getPeriod() === $subscription->getPeriod() && $order->getExpiresAt() !== null
                        && !$this->hasPaidRenewal($order, $createdAt)) {
                        $target = $invoiceService->generateRenewalInvoiceForSubscriptionPayment($sid, $client->getId(), $gatewayId, $source->getId(), $tx->getId());
                        if ($em !== $this->di['em'] || !$em->isOpen()) {
                            throw new RetryableCallbackException('Retry subscription receipt on the recovered database connection.');
                        }
                    }
                    if ($target !== null && (!$order instanceof Order || !$this->matchesRenewal($target, $order, $subscription)
                        || (!$failed && $prior !== false && $order->getUnpaidInvoiceId() !== $target->getId())
                        || (!$failed && $subscription->getStatus() !== 'active'))) {
                        $target = null;
                    }
                    $tx->setOriginalInvoiceId($source->getId())->setSId($sid)->setSPeriod($subscription->getPeriod())->setInvoice($target);
                }
                if ($failed) {
                    if ($target === null) {
                        // A late delivery can only be dated reliably by the authenticated payment.
                        $ipn = $tx->getIpn() ?? [];
                        $ipn['mollie_verified_created_at'] = $createdAt->format(DATE_ATOM);
                        $tx->setIpn($ipn);
                    }
                    $tx->setTxnId($payment->id)->setTxnStatus($status)->setAmount('0.00')->setType(\Payment_Transaction::TXTYPE_UNKNOWN)
                        ->setNote('Verified unsuccessful Mollie subscription payment.');
                    $em->flush();
                    $collection = $payments->reconcileSubscriptionFailure($attempt, $payment);
                    if ($collection !== 'canceled' && $target instanceof Invoice && $order instanceof Order) {
                        $em->refresh($target);
                        try {
                            (new SubscriptionNotice($this->di))->failed($target, $sid, $payment, $order);
                        } catch (\Throwable) {
                            throw new RetryableCallbackException('The Mollie subscription failure notice could not be queued. Retry this callback.');
                        }
                    }
                    $tx->setStatus(Transaction::STATUS_PROCESSED)->setError(null)->setErrorCode(null);
                    $em->flush();

                    return;
                }
                if ($target !== null && ($subscription->getStatus() === 'canceled'
                    || (in_array($tx->getTxnStatus(), ['failed', 'canceled', 'expired'], true) && $order?->getUnpaidInvoiceId() !== $target->getId()))) {
                    $target = null;
                    $tx->setInvoice(null);
                }
                $tx->setTxnId($payment->id)->setTxnStatus('paid')->setType(\Payment_Transaction::TXTYPE_PAYMENT)
                    ->setAmount(Amount::decimal($amount))->setCurrency($currency);
                if ($target === null) {
                    $tx->setNote(self::UNASSIGNED_RECEIPT_NOTE);
                }
                $em->flush();
                if ($currency !== $client->getCurrency()) {
                    if ($target instanceof Invoice && $order instanceof Order) {
                        (new SubscriptionNotice($this->di))->compare($target, $order, $client, $sid, $amount, $currency, null);
                    }
                    throw new \Payment_Exception('Verified subscription receipt requires currency reconciliation.', [], 409);
                }
                // Native settlement can use free credit on a short receipt. Only attach
                // receipts that cover the outstanding balance without that credit.
                if ($target instanceof Invoice && !$this->coversBalance($target, $amount, $currency)) {
                    $tx->setNote(self::INVOICE_ALLOCATION_NOTE . $target->getId());
                    $tx->setInvoice(null);
                    $em->flush();
                }
            }
            $settlementInvoice = $tx->getInvoice();
            $prepare = $settlementInvoice === null ? null : function () use ($em, $settlementInvoice, $amount, $currency): void {
                // Core runs this inside its client credit lock and transaction, before recording the receipt.
                $em->refresh($settlementInvoice, LockMode::PESSIMISTIC_WRITE);
                if (!$this->coversBalance($settlementInvoice, $amount, $currency)) {
                    throw new RetryableCallbackException('The renewal invoice changed before settlement. Retry to recheck allocation.');
                }
            };
            if (!$invoiceService->recordGatewayPayment($tx, $client, $payment->id, $description, 'transaction', (string) $tx->getId(), prepareSettlement: $prepare)) {
                $balances = $em->getRepository(ClientBalance::class);
                if ($balances->findOneBy(['gatewayTransactionId' => $tx->getId()]) instanceof ClientBalance) {
                    throw new \Payment_Exception('The recorded Mollie payment requires staff reconciliation.', [], 409);
                }
                $receipt = $balances->findOneBy(['gatewayReceiptKey' => hash('sha256', $gatewayId . ':' . $payment->id)]);
                $canonicalId = $receipt?->getGatewayTransactionId();
                if ($canonicalId !== null) {
                    $canonical = $em->find(Transaction::class, $canonicalId);
                    if (!$canonical instanceof Transaction || $canonical->getGateway()?->getId() !== $gatewayId
                        || $canonical->getTxnId() !== $payment->id || $canonical->getTxnStatus() !== 'paid') {
                        throw new \Payment_Exception('The recorded Mollie payment requires staff reconciliation.', [], 409);
                    }
                    $em->refresh($canonical);
                    if ($canonical->getGatewayCompletionState() !== Transaction::GATEWAY_COMPLETION_DONE) {
                        $invoiceService->completeGatewayPayment($canonical);
                    }
                }
                $tx->setInvoice(null)->setTxnId($payment->id)->setTxnStatus('paid')
                    ->setStatus(Transaction::STATUS_PROCESSED)->setGatewayCompletionState(Transaction::GATEWAY_COMPLETION_DONE)
                    ->setNote('Duplicate delivery of an existing Mollie subscription receipt.')->setError(null)->setErrorCode(null);
                $em->flush();

                return;
            }
            if (!$existing && $target instanceof Invoice && $order instanceof Order) {
                (new SubscriptionNotice($this->di))->compare($target, $order, $client, $sid, $amount, $currency, null);
            }
        } finally {
            NamedLock::release($db, $lock);
        }
    }

    private function coversBalance(Invoice $invoice, int $amount, string $currency): bool
    {
        if (!$invoice->isIssued() || $invoice->getStatus() !== Invoice::STATUS_UNPAID || $invoice->getCurrency() !== $currency) {
            return false;
        }
        $due = Amount::minor(Amount::fromHost($this->di['mod_service']('Invoice')->getBalanceDue($invoice)));

        return $due > 0 && $amount >= $due;
    }

    /** False means no unresolved failure, null means the earlier term cannot safely be reused. */
    private function failedRenewal(int $gatewayId, string $sid, int $source, string $paymentId, \DateTimeImmutable $createdAt): int|false|null
    {
        $db = $this->di['em']->getConnection();
        $table = $db->quoteSingleIdentifier('transaction');
        $parameters = [$gatewayId, $sid, $source];
        $failures = "t.gateway_id = ? AND t.s_id = ? AND t.original_invoice_id = ? AND t.txn_status IN ('failed', 'canceled', 'expired')";
        $exact = $db->fetchAssociative(
            "SELECT t.invoice_id FROM {$table} t WHERE {$failures} AND t.txn_id = ?
             ORDER BY CASE WHEN t.invoice_id IS NULL THEN 1 ELSE 0 END, t.id LIMIT 1",
            [...$parameters, $paymentId],
        );
        if ($exact !== false) {
            return $exact['invoice_id'] === null ? null : (int) $exact['invoice_id'];
        }

        // Local callback IDs follow delivery order. The native invoice due date orders known terms.
        $latest = $db->fetchAssociative(
            "SELECT i.id, i.status FROM {$table} t JOIN invoice i ON i.id = t.invoice_id
             WHERE {$failures} ORDER BY i.due_at DESC, i.id DESC LIMIT 1",
            $parameters,
        );
        $unbound = $db->fetchAllAssociative("SELECT t.ipn, t.created_at FROM {$table} t WHERE {$failures} AND t.invoice_id IS NULL", $parameters);
        if ($latest === false && $unbound === []) {
            return false;
        }
        $receipt = $db->fetchOne(
            "SELECT MAX(created_at) FROM {$table} WHERE gateway_id = ? AND s_id = ? AND original_invoice_id = ?
             AND invoice_id IS NOT NULL AND txn_status = 'paid' AND status = 'processed' AND gateway_completion_state = 0",
            $parameters,
        );
        $cutoff = is_string($receipt) ? new \DateTimeImmutable($receipt) : null;
        foreach ($unbound as $failure) {
            $data = is_string($failure['ipn']) ? json_decode($failure['ipn'], true) : null;
            $timestamp = $data['mollie_verified_created_at'] ?? null;
            $failedAt = is_string($timestamp) ? $this->providerDate($timestamp) : null;
            if ($failedAt === null && is_string($failure['created_at'])) {
                // Older rows only have the callback arrival time. Allow for provider clock skew.
                $failedAt = (new \DateTimeImmutable($failure['created_at']))->modify('+5 minutes');
            }
            if ($cutoff === null || $failedAt === null || $failedAt > $cutoff) {
                return null;
            }
        }

        if ($cutoff !== null && $createdAt <= $cutoff) {
            return null;
        }
        if ($latest === false) {
            return false;
        }

        $invoiceId = (int) $latest['id'];
        // A verified, allocated Mollie receipt closes this term. Independent payment
        // does not establish that Mollie stopped retrying.
        $closed = $latest['status'] === Invoice::STATUS_PAID && $db->fetchOne(
            "SELECT 1 FROM {$table} WHERE gateway_id = ? AND s_id = ? AND original_invoice_id = ?
             AND invoice_id = ? AND txn_status = 'paid' AND status = 'processed' AND gateway_completion_state = 0 LIMIT 1",
            [...$parameters, $invoiceId],
        );

        return $closed ? false : $invoiceId;
    }

    private function hasPaidRenewal(Order $order, \DateTimeImmutable $createdAt): bool
    {
        $items = $this->di['mod_service']('Invoice')->getInvoiceItemRepository();
        if ($items->findPaidPendingRenewal($order->getId()) !== null) {
            return true;
        }

        // A paid term overlapping this charge or the current expiry must not trigger another renewal.
        // shortcut: Mollie payment dates cannot identify a cycle once the charge and due dates diverge.
        $db = $this->di['em']->getConnection();
        $legacy = InvoiceItemRepository::normalizedLegacyPaidOrderReference($db, 'ii.rel_id');
        $reference = InvoiceItemRepository::orderIdAsReference($db, ':reference');
        $createdDay = $createdAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
        $cutoff = min($createdDay, $order->getExpiresAt()->format('Y-m-d'));

        return $db->fetchOne(
            "SELECT 1 FROM invoice_item ii JOIN invoice i ON i.id = ii.invoice_id
             WHERE ii.type = :type AND ii.task = :task
               AND (ii.order_id = :orderId OR (ii.order_id IS NULL AND $legacy = $reference))
               AND i.status = :paid AND i.client_id = :client AND i.due_at >= :cutoff
             LIMIT 1",
            [
                'type' => InvoiceItem::TYPE_ORDER,
                'task' => InvoiceItem::TASK_RENEW,
                'orderId' => $order->getId(),
                'reference' => (string) $order->getId(),
                'paid' => Invoice::STATUS_PAID,
                'client' => $order->getClientId(),
                'cutoff' => $cutoff . ' 00:00:00',
            ],
        ) !== false;
    }

    public function matchesRenewal(Invoice $invoice, Order $order, Subscription $subscription): bool
    {
        if ($order->getClientId() !== $subscription->getClientId() || $invoice->getClientId() !== $subscription->getClientId()
            || $invoice->getId() === $subscription->getRelId()) {
            return false;
        }
        $found = false;
        foreach ($this->di['mod_service']('Invoice')->getInvoiceItemRepository()->findByInvoiceId($invoice->getId()) as $item) {
            if ($item->getType() === InvoiceItem::TYPE_ORDER) {
                if ((int) ($item->getOrderId() ?? $item->getRelId()) !== $order->getId()
                    || $item->getTask() !== InvoiceItem::TASK_RENEW || $item->getPeriod() !== $subscription->getPeriod()) {
                    return false;
                }
                $found = true;
            }
        }

        return $found;
    }

    private function providerDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        $date = new \DateTimeImmutable($value);
        $errors = \DateTimeImmutable::getLastErrors();

        return $errors === false ? $date : null;
    }
}

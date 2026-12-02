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
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Order\Entity\Order;
use FOSSBilling\Core\Doctrine\NamedLock;
use Mollie\Api\Resources\Payment;

final class SubscriptionRenewal
{
    public function __construct(private readonly \Pimple\Container $di)
    {
    }

    /** The provider payment was retrieved with this gateway's saved credential. */
    public function process(Transaction $tx, PayGateway $gateway, Payment $payment, string $environment, string $key): void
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
        $request = $attempt ? json_decode($attempt['subscription_request'] ?? 'null', true, 512, JSON_THROW_ON_ERROR) : null;
        $sequence = $payment->sequenceType instanceof \BackedEnum ? $payment->sequenceType->value : $payment->sequenceType;
        if (!$subscription instanceof Subscription || !$attempt || !is_array($request)
            || $attempt['status'] !== 'paid' || $attempt['settled_transaction_id'] === null
            || !hash_equals($attempt['credential_fingerprint'], hash_hmac('sha256', $attempt['id'], $key))
            || $subscription->getRelType() !== 'invoice' || $subscription->getRelId() !== (int) $attempt['invoice_id']
            || $subscription->getClientId() !== (int) $attempt['client_id']
            || $tx->getGateway()?->getId() !== $gatewayId
            || ($tx->getTxnId() !== null && $tx->getTxnId() !== $payment->id)
            || $payment->resource !== 'payment' || $sequence !== 'recurring' || $payment->mode !== $environment
            || $payment->customerId !== $request['customer'] || ($payment->profileId ?? null) !== $request['profile']
            || $payment->mandateId !== $request['mandate']) {
            throw new \Payment_Exception('Subscription payment does not match the saved Mollie authorization.', [], 409);
        }
        $attempt = AttemptRepository::normalize($attempt);
        $payments = new PaymentService($this->di);
        $authorized = $payments->assertAuthorization($attempt);
        $payments->assertSettledTransaction($attempt);
        $first = json_decode($attempt['request'], true, 512, JSON_THROW_ON_ERROR);
        if (count($authorized['recurring_orders']) !== 1 || $authorized['one_time_orders'] !== []
            || (int) $authorized['recurring_orders'][0]['order_id'] !== (int) $attempt['subscription_order_id']
            || $first['customerId'] !== $request['customer'] || $first['metadata']['profile_id'] !== $request['profile']
            || $attempt['mandate_id'] !== $request['mandate']) {
            throw new \Payment_Exception('Subscription does not match the original first payment.', [], 409);
        }
        $source = $em->find(Invoice::class, $subscription->getRelId());
        $client = $em->find(Client::class, $subscription->getClientId());
        if (!$source instanceof Invoice || $source->getClientId() !== $subscription->getClientId()
            || !$client instanceof Client || $source->getStatus() !== Invoice::STATUS_PAID
            || $invoiceService->getOrderIdFromInvoice($source->getId()) !== (int) $attempt['subscription_order_id']) {
            throw new \Payment_Exception('Subscription source invoice could not be verified.', [], 409);
        }
        if ($tx->getStatus() === Transaction::STATUS_PROCESSED && $tx->getGatewayCompletionState() === Transaction::GATEWAY_COMPLETION_DONE) {
            return;
        }
        if (!in_array($tx->getStatus(), [Transaction::STATUS_PROCESSING, Transaction::STATUS_PROCESSED], true) || $db->isTransactionActive()) {
            throw new \Payment_Exception('A committed native transaction claim is required.', [], 409);
        }
        $status = $payment->status instanceof \BackedEnum ? $payment->status->value : $payment->status;
        if ($status !== 'paid') {
            $tx->setTxnId($payment->id)->setTxnStatus($status)->setStatus(Transaction::STATUS_RECEIVED);
            $em->flush();

            return;
        }
        $paidAt = $this->providerDate($payment->paidAt);
        $createdAt = $this->providerDate($payment->createdAt);
        $amount = Amount::minor($payment->amount->value);
        $currency = $payment->amount->currency;
        if ($paidAt === null || $createdAt === null || $paidAt < $createdAt || $paidAt > new \DateTimeImmutable('+5 minutes')
            || $amount <= 0 || !preg_match('/^[A-Z]{3}$/D', $currency) || $payment->hasRefunds() || $payment->hasChargebacks()) {
            throw new \Payment_Exception('Subscription receipt is missing valid paid evidence.', [], 409);
        }

        $lock = 'mp:renewal:' . hash('sha256', $sid);
        $lock = substr($lock, 0, 64);
        if (!NamedLock::acquire($db, $lock)) {
            throw new \Payment_Exception('Subscription receipt is being processed. Retry later.', [], 409);
        }
        try {
            $description = 'Mollie subscription payment ' . $payment->id;
            $existing = $invoiceService->gatewayReceiptExists($gatewayId, $payment->id, $client, $amount / 100, $description, 'transaction');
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
                $term = $createdAt->format('Y-m-d');
                if ($tx->getOriginalInvoiceId() !== null) {
                    $associatedTerm = $target?->getDueAt()?->format('Y-m-d');
                    if ($tx->getOriginalInvoiceId() !== $source->getId() || $tx->getSId() !== $sid || $tx->getTxnId() !== $payment->id
                        || ($target !== null && (!$order instanceof Order || $associatedTerm === null
                            || $associatedTerm < $request['date'] || !$this->matchesTerm($target, $order, $subscription, $associatedTerm)))) {
                        throw new \Payment_Exception('Stored subscription receipt association conflicts.', [], 409);
                    }
                } else {
                    if ($target !== null && $target->getId() !== $source->getId()) {
                        throw new \Payment_Exception('Subscription callback invoice conflicts with its source.', [], 409);
                    }
                    $target = null;
                    // Mollie supplies payment creation time, but no original collection term for retries.
                    // The frozen first date is the only term with no earlier Mollie collection.
                    if ($subscription->getStatus() === 'active' && $order instanceof Order && $order->getClientId() === $client->getId()
                        && $order->getExpiresAt()?->format('Y-m-d') === $term && $term === $request['date']) {
                        $prior = $invoiceService->getInvoiceItemRepository()->findPaidPendingRenewal($order->getId())?->getInvoice();
                        $linked = $order->getUnpaidInvoiceId() === null ? null : $em->find(Invoice::class, $order->getUnpaidInvoiceId());
                        foreach ([$prior, $linked] as $candidate) {
                            if ($candidate instanceof Invoice && $candidate->getStatus() === Invoice::STATUS_PAID
                                && $this->matchesTerm($candidate, $order, $subscription, $term)) {
                                $target = $candidate;
                                break;
                            }
                        }
                        if ($target === null) {
                            $target = $invoiceService->generateRenewalInvoiceForSubscriptionPayment($sid, $client->getId(), $gatewayId, $source->getId(), $tx->getId());
                            if ($em !== $this->di['em'] || !$em->isOpen()) {
                                throw new \Box\Mod\Invoice\Exception\RetryableCallbackException('Retry subscription receipt on the recovered database connection.');
                            }
                        }
                    }
                    if ($target !== null && !$this->matchesTerm($target, $order, $subscription, $term)) {
                        $target = null;
                    }
                    $tx->setOriginalInvoiceId($source->getId())->setSId($sid)->setSPeriod($subscription->getPeriod())->setInvoice($target);
                }
                $tx->setTxnId($payment->id)->setTxnStatus('paid')->setType(\Payment_Transaction::TXTYPE_PAYMENT)
                    ->setAmount(Amount::decimal($amount))->setCurrency($currency);
                if ($target === null) {
                    $tx->setNote('Verified Mollie subscription payment requires billing term reconciliation.');
                }
                $em->flush();
                if ($currency !== $client->getCurrency()) {
                    if ($target instanceof Invoice && $order instanceof Order) {
                        (new SubscriptionNotice($this->di))->compare($target, $order, $client, $sid, $amount, $currency, null);
                    }
                    throw new \Payment_Exception('Verified subscription receipt requires currency reconciliation.', [], 409);
                }
                // Native accounting may combine wallet credit with a short receipt. Leave discrepancies unallocated.
                if ($target instanceof Invoice && ($target->getCurrency() !== $currency || $target->getStatus() !== Invoice::STATUS_UNPAID
                    || Amount::minor(Amount::fromHost($invoiceService->getTotalWithTax($target))) !== $amount)) {
                    $tx->setNote('Verified Mollie subscription payment requires allocation review for invoice #' . $target->getId());
                    $tx->setInvoice(null);
                    $em->flush();
                }
            }
            if (!$invoiceService->recordGatewayPayment($tx, $client, $payment->id, $description, 'transaction', (string) $tx->getId())) {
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

    public function matchesTerm(Invoice $invoice, Order $order, Subscription $subscription, string $term): bool
    {
        if ($order->getClientId() !== $subscription->getClientId() || $invoice->getClientId() !== $subscription->getClientId() || $invoice->getDueAt()?->format('Y-m-d') !== $term) {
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

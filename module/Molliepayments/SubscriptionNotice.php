<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\GatewayChargeAttempts;
use Box\Mod\Invoice\PendingPayments;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Molliepayments\Support\Credentials;
use Box\Mod\Molliepayments\Support\MollieClientFactory;
use Box\Mod\Molliepayments\Support\PaymentMode;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Staff\Entity\Admin;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Mollie\Api\Http\Requests\GetSubscriptionRequest;
use Mollie\Api\Resources\Chargeback;
use Mollie\Api\Resources\Payment;

final class SubscriptionNotice
{
    public function __construct(private readonly \Pimple\Container $di, private readonly ?\Closure $clientFactory = null)
    {
    }

    public function issued(int $invoiceId): void
    {
        $sid = null;
        try {
            $em = $this->di['em'];
            $invoice = $em->find(Invoice::class, $invoiceId);
            if (!$invoice instanceof Invoice || !$invoice->isIssued()) {
                return;
            }
            $invoiceService = $this->di['mod_service']('Invoice');
            $orderId = $invoiceService->getOrderIdFromInvoice($invoiceId);
            if ($orderId === null) {
                return;
            }
            $db = $em->getConnection();
            $attempt = $db->fetchAssociative('SELECT * FROM molliepayments_attempt WHERE subscription_order_id = ? AND subscription_id IS NOT NULL', [$orderId]);
            if (!$attempt) {
                return;
            }
            $sid = $attempt['subscription_id'];
            $subscription = $em->getRepository(Subscription::class)->findOneBy(['sid' => $sid, 'payGateway' => (int) $attempt['gateway_id'], 'status' => 'active']);
            $order = $em->find(Order::class, $orderId);
            if (!$subscription instanceof Subscription || !$order instanceof Order || $invoice->getDueAt() === null
                || $subscription->getRelType() !== 'invoice' || $subscription->getRelId() !== (int) $attempt['invoice_id']
                || $subscription->getClientId() !== (int) $attempt['client_id']
                || !(new SubscriptionRenewal($this->di))->matchesRenewal($invoice, $order, $subscription)) {
                return;
            }
            $gateway = $subscription->getPayGateway();
            $client = $em->find(Client::class, $subscription->getClientId());
            $environment = 'test';
            if (!$gateway->isTestMode() || !$client instanceof Client || $db->isTransactionActive() || $gateway->getGateway() !== 'MolliePayments' || $environment !== $attempt['environment']) {
                throw new \UnexpectedValueException();
            }
            $adapter = $this->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            $field = Credentials::field($environment);
            $key = Credentials::key([$field => $adapter->getParam($field)], $environment);
            if (!hash_equals($attempt['credential_fingerprint'], hash_hmac('sha256', $attempt['id'], $key))) {
                throw new \UnexpectedValueException();
            }
            $request = json_decode($attempt['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
            $api = $this->clientFactory === null ? MollieClientFactory::create($key) : ($this->clientFactory)($key);
            $remote = $api->send(new GetSubscriptionRequest($request['customer'], $sid));
            if ($remote->resource !== 'subscription' || $remote->id !== $sid || $remote->customerId !== $request['customer']
                || $remote->mode !== $environment || $remote->mandateId !== $request['mandate']
                || (isset($request['method']) && $remote->method !== null && $remote->method !== $request['method'])
                || ($remote->_links->profile->href ?? null) !== 'https://api.mollie.com/v2/profiles/' . $request['profile']
                || ($remote->metadata->subscription_attempt ?? null) !== $attempt['id']
                || $remote->interval !== $request['interval']) {
                throw new \UnexpectedValueException();
            }
            if (!$remote->isActive()) {
                (new AttemptRepository($db))->requestSubscriptionStatusReview($attempt['id']);

                return;
            }
            $this->compare($invoice, $order, $client, $sid, Amount::minor($remote->amount->value), $remote->amount->currency, $remote->nextPaymentDate);
        } catch (\Throwable) {
            $this->di['logger']->warning('Mollie subscription schedule could not be verified for issued invoice {invoice_id}. Review the native invoice and provider schedule.', ['invoice_id' => $invoiceId, 'subscription_id' => $sid]);
        }
    }

    public function failed(Invoice $invoice, string $sid, Payment $payment, Order $order): void
    {
        $this->queueOnce(hash('sha256', 'failure:' . $sid . ':' . $invoice->getId()), [
            'code' => 'mod_molliepayments_subscriptionfailed',
            'to_client' => $invoice->getClientId(),
            'service_name' => $order->getTitle(),
            'event_date' => $payment->failedAt ?? $payment->canceledAt ?? $payment->expiredAt ?? $payment->createdAt,
        ] + $this->invoiceDetails($invoice) + $this->paymentDetails($payment));
    }

    public function terminated(Subscription $subscription, array $attempt, ?Payment $failure = null): void
    {
        $em = $this->di['em'];
        $order = $em->find(Order::class, (int) $attempt['subscription_order_id']);
        if (!$order instanceof Order || $order->getClientId() !== $subscription->getClientId()) {
            $order = null;
        } else {
            $em->refresh($order);
        }
        $invoiceId = $order?->getUnpaidInvoiceId();
        $invoice = $invoiceId === null ? null : $em->find(Invoice::class, $invoiceId);
        if ($invoice === null && $order !== null && isset($failure->id)) {
            $invoice = $em->getRepository(Transaction::class)->findOneBy([
                'gateway' => $subscription->getPayGateway(), 'sId' => $subscription->getSid(), 'txnId' => $failure->id,
            ], ['id' => 'DESC'])?->getInvoice();
        }
        if ($invoice instanceof Invoice) {
            $em->refresh($invoice);
            if (!$invoice->isIssued() || $invoice->getReplacedByInvoiceId() !== null
                || !(new SubscriptionRenewal($this->di))->matchesRenewal($invoice, $order, $subscription)) {
                $invoice = null;
            }
        }
        $details = $this->invoiceDetails($invoice);
        $manualAvailable = false;
        $paymentPending = false;
        $receiptNeedsReview = false;
        if ($details['outstanding'] > 0) {
            $invoiceId = $invoice->getId();
            $db = $em->getConnection();
            $table = $db->quoteSingleIdentifier('transaction');
            // The canonical native receipt proves money was recorded. A receipt without
            // reliable term evidence is also a reason to check before requesting payment.
            $receiptNeedsReview = (bool) $db->fetchOne(
                "SELECT 1 FROM client_balance r JOIN {$table} t ON t.id = r.gateway_transaction_id
                 WHERE r.client_id = ? AND r.gateway_receipt_key IS NOT NULL AND r.amount > 0
                   AND t.gateway_id = ? AND t.s_id = ? AND t.original_invoice_id = ?
                   AND t.invoice_id IS NULL AND t.txn_status = 'paid' AND t.note IN (?, ?) LIMIT 1",
                [
                    $subscription->getClientId(), $subscription->getPayGateway()->getId(), $subscription->getSid(), $subscription->getRelId(),
                    SubscriptionRenewal::INVOICE_ALLOCATION_NOTE . $invoiceId, SubscriptionRenewal::UNASSIGNED_RECEIPT_NOTE,
                ],
            );
            $active = (new AttemptRepository($db))->active($invoiceId);
            $paymentPending = in_array($active['status'] ?? null, ['creating', 'pending', 'authorized'], true)
                || PendingPayments::forInvoice($db, $invoiceId) !== null
                || GatewayChargeAttempts::pending($db, $invoiceId) !== null
                || (bool) $db->fetchOne(
                    "SELECT 1 FROM {$table} p WHERE p.gateway_id = ? AND p.s_id = ? AND p.txn_status IN ('open', 'pending', 'authorized')
                     AND NOT EXISTS (SELECT 1 FROM {$table} f WHERE f.gateway_id = p.gateway_id AND f.s_id = p.s_id
                         AND f.txn_id = p.txn_id AND f.txn_status IN ('paid', 'failed', 'canceled', 'expired')) LIMIT 1",
                    [$subscription->getPayGateway()->getId(), $subscription->getSid()],
                );
            $gateways = $this->di['mod_service']('Invoice', 'PayGateway');
            foreach ($em->getRepository(PayGateway::class)->findBy(['enabled' => true, 'allowSingle' => true]) as $gateway) {
                if ($gateway->getAcceptedCurrencies() !== null && !in_array($invoice->getCurrency(), $gateway->getAcceptedCurrencies(), true)) {
                    continue;
                }
                if ($gateway->getGateway() !== 'MolliePayments'
                    || PaymentMode::resolve($gateways->getPaymentAdapter($gateway)->getParam('payment_mode'))->allows('oneoff')) {
                    $manualAvailable = true;
                    break;
                }
            }
        }
        $request = json_decode($attempt['subscription_request'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        $this->queueOnce(hash('sha256', 'termination:' . $subscription->getPayGateway()->getId() . ':' . $subscription->getSid()), [
            'code' => 'mod_molliepayments_subscriptionterminated',
            'to_client' => $subscription->getClientId(),
            'service_name' => $order?->getTitle(),
            'service_number' => (int) $attempt['subscription_order_id'],
            'event_date' => new \DateTimeImmutable($attempt['subscription_terminated_at'] ?? 'now', new \DateTimeZone('UTC')),
            'manual_available' => $manualAvailable,
            'payment_pending' => $paymentPending,
            'receipt_needs_review' => $receiptNeedsReview,
            'overdue' => $details['due_date'] !== null && $details['due_date'] < new \DateTimeImmutable('today', $details['due_date']->getTimezone()),
        ] + $details + ($failure === null ? [
            'payment_amount' => $request['amount'] ?? null,
            'payment_currency' => $request['currency'] ?? null,
            'failure_reason' => null,
            'failed_collection' => false,
        ] : $this->paymentDetails($failure)));
    }

    private function invoiceDetails(?Invoice $invoice): array
    {
        $invoices = $this->di['mod_service']('Invoice');

        return [
            'invoice_number' => $invoice === null ? null : $invoices->toApiSummaryFromEntity($invoice, [])['serie_nr'],
            'invoice_hash' => $invoice?->getHash(),
            'invoice_currency' => $invoice?->getCurrency(),
            'due_date' => $invoice?->getDueAt(),
            'outstanding' => $invoice?->getStatus() === Invoice::STATUS_UNPAID && $invoice->isIssued()
                ? Amount::fromHost($invoices->getBalanceDue($invoice)) : '0.00',
        ];
    }

    private function paymentDetails(Payment $payment): array
    {
        return [
            'payment_amount' => $payment->amount->value ?? null,
            'payment_currency' => $payment->amount->currency ?? null,
            'failed_collection' => true,
            'failure_reason' => match ($payment->details->failureReason ?? $payment->details->failureCode ?? null) {
                'insufficient_funds', 'AM04' => 'Mollie reported insufficient funds. Check the available balance or credit on your payment method.',
                'expired_card' => 'Mollie reported that your card has expired. Contact support for help with your payment method.',
                'invalid_mandate', 'MD01' => 'Mollie reported an invalid payment authorization. Contact support for help with your payment method.',
                default => null,
            },
        ];
    }

    private function queueOnce(string $fingerprint, array $message): void
    {
        $db = $this->di['em']->getConnection();
        if ($db->fetchOne('SELECT 1 FROM molliepayments_subscription_discrepancy WHERE fingerprint = ?', [$fingerprint])) {
            return;
        }
        try {
            $db->transactional(function () use ($db, $fingerprint, $message): void {
                $db->insert('molliepayments_subscription_discrepancy', ['fingerprint' => $fingerprint]);
                $email = $this->di['mod_service']('Email');
                if (!$email->sendTemplate($message)
                    && ($message['code'] === 'mod_molliepayments_chargeback'
                        || $email->getTemplateRepository()->findOneBy(['actionCode' => $message['code']])?->isEnabled() !== false)) {
                    throw new \UnexpectedValueException();
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            if (!$db->fetchOne('SELECT 1 FROM molliepayments_subscription_discrepancy WHERE fingerprint = ?', [$fingerprint])) {
                throw $e;
            }
        }
    }

    public function chargeback(Chargeback $chargeback, Transaction $receipt, int $clientId, ?string $sid): void
    {
        $reversed = $chargeback->reversedAt !== null;
        $fingerprint = hash('sha256', implode(':', ['chargeback', $receipt->getGateway()->getId(), $chargeback->id, $reversed ? 'reversed' : 'received']));
        $this->queueForInvoiceStaff($fingerprint, [
            'code' => 'mod_molliepayments_chargeback',
            'payment_id' => $chargeback->paymentId,
            'transaction_id' => $receipt->getId(),
            'chargeback_id' => $chargeback->id,
            'amount' => $chargeback->amount->value,
            'currency' => $chargeback->amount->currency,
            'client_id' => $clientId,
            'invoice_id' => $receipt->getInvoice()?->getId(),
            'subscription_id' => $sid,
            'reversed' => $reversed,
        ]);
    }

    public function compare(Invoice $invoice, Order $order, Client $client, string $sid, int $amount, string $currency, ?string $nextDate): void
    {
        $expected = null;
        try {
            $expected = Amount::minor(Amount::fromHost($this->di['mod_service']('Invoice')->getTotalWithTax($invoice)));
            if ($amount === $expected && $currency === $invoice->getCurrency()) {
                return;
            }
            $fingerprint = hash('sha256', implode('|', [$sid, $invoice->getId(), $expected, $invoice->getCurrency(), $amount, $currency]));
            $db = $this->di['em']->getConnection();
            if ($db->fetchOne('SELECT 1 FROM molliepayments_subscription_discrepancy WHERE fingerprint = ?', [$fingerprint])) {
                return;
            }
            $message = [
                'code' => 'mod_molliepayments_subscriptiondiscrepancy',
                'invoice_number' => trim($invoice->getSerie() . $invoice->getNr()), 'invoice_id' => $invoice->getId(),
                'invoice_url' => $this->di['url']->adminLink('invoice/manage/' . $invoice->getId()),
                'customer_name' => trim($client->getFirstName() . ' ' . $client->getLastName()), 'customer_id' => $client->getId(),
                'order_name' => $order->getTitle(), 'order_id' => $order->getId(),
                'invoice_amount' => Amount::decimal($expected), 'invoice_currency' => $invoice->getCurrency(),
                'provider_amount' => Amount::decimal($amount), 'provider_currency' => $currency,
                'difference' => $currency === $invoice->getCurrency() ? Amount::decimal($amount - $expected) : null,
                'subscription_id' => $sid, 'next_date' => $nextDate,
            ];
            $this->queueForInvoiceStaff($fingerprint, $message);
        } catch (\Throwable) {
            $this->di['logger']->warning('Mollie amount discrepancy notification could not be queued. Review invoice {invoice_id} and subscription {subscription_id}.', ['invoice_id' => $invoice->getId(), 'subscription_id' => $sid, 'expected' => $expected === null ? null : Amount::decimal($expected), 'received' => Amount::decimal($amount), 'currency' => $currency]);
        }
    }

    public function recovery(array $record, string $incident): void
    {
        $type = $record['record_type'];
        $id = $record['id'];
        $record['problem_title'] = match ($record['problem']) {
            'creation' => 'Payment creation unresolved',
            'settlement' => 'Verified payment awaiting settlement',
            'renewal_settlement' => 'Verified renewal payment awaiting reconciliation',
            'mandate' => 'Mandate verification incomplete',
            'provisioning' => 'Subscription provisioning incomplete',
            'subscription_status' => 'Mollie subscription status changed',
            'cancellation' => 'Subscription cancellation unconfirmed',
            'cleanup' => 'Customer deletion incomplete',
            'customer_mapping' => 'Customer mapping requires review',
        };
        $this->queueForInvoiceStaff(hash('sha256', "recovery:$incident"), [
            'code' => 'mod_molliepayments_recovery',
            'recovery_url' => $this->di['url']->adminLink("molliepayments/recovery/$type/$id", [
                'problem' => $record['problem'], 'transaction' => $record['transaction_id'],
            ]),
            'recovery' => $record,
        ], recovery: true);
    }

    private function queueForInvoiceStaff(string $fingerprint, array $message, bool $recovery = false): void
    {
        $staff = $this->di['mod_service']('Staff');
        $eligible = false;
        foreach ($this->di['em']->getRepository(Admin::class)->findBy(['status' => Admin::STATUS_ACTIVE]) as $admin) {
            if ($admin->isCron() || !$staff->hasPermission($admin, 'invoice', 'view')
                || ($recovery && !$staff->hasPermission($admin, 'molliepayments', 'view_recovery'))) {
                continue;
            }
            $eligible = true;
            $recipientFingerprint = hash('sha256', $fingerprint . ':' . $admin->getId());
            $this->queueOnce($recipientFingerprint, $message + ['to_admin' => $admin->getId()]);
        }
        if (!$eligible) {
            throw new \UnexpectedValueException();
        }
    }
}

<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Molliepayments\Support\Amount;
use Box\Mod\Molliepayments\Support\Credentials;
use Box\Mod\Molliepayments\Support\MollieClientFactory;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Staff\Entity\Admin;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Mollie\Api\Http\Requests\GetSubscriptionRequest;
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
                || $remote->mode !== $environment || !$remote->isActive() || $remote->mandateId !== $request['mandate']
                || (isset($request['method']) && $remote->method !== null && $remote->method !== $request['method'])
                || ($remote->_links->profile->href ?? null) !== 'https://api.mollie.com/v2/profiles/' . $request['profile']
                || ($remote->metadata->subscription_attempt ?? null) !== $attempt['id']
                || $remote->interval !== $request['interval']) {
                throw new \UnexpectedValueException();
            }
            $this->compare($invoice, $order, $client, $sid, Amount::minor($remote->amount->value), $remote->amount->currency, $remote->nextPaymentDate);
        } catch (\Throwable) {
            $this->di['logger']->warning('Mollie subscription schedule could not be verified for issued invoice {invoice_id}. Review the native invoice and provider schedule.', ['invoice_id' => $invoiceId, 'subscription_id' => $sid]);
        }
    }

    public function failed(Invoice $invoice, string $sid, Payment $payment): void
    {
        $reason = match ($payment->details->failureReason ?? $payment->details->failureCode ?? null) {
            'insufficient_funds', 'AM04' => 'Mollie reported insufficient funds. Check the available balance or credit on your payment method.',
            'expired_card' => 'Mollie reported that your card has expired. Contact support for help with your payment method.',
            'invalid_mandate', 'MD01' => 'Mollie reported an invalid payment authorization. Contact support for help with your payment method.',
            default => 'Check your payment method or contact support if you need help.',
        };
        $this->queueOnce(hash('sha256', 'failure:' . $sid . ':' . $invoice->getId()), [
            'code' => 'mod_molliepayments_subscriptionfailed',
            'to_client' => $invoice->getClientId(),
            'invoice_hash' => $invoice->getHash(),
            'reason' => $reason,
        ]);
    }

    public function terminated(Subscription $subscription): void
    {
        $this->queueOnce(hash('sha256', 'termination:' . $subscription->getPayGateway()->getId() . ':' . $subscription->getSid()), [
            'code' => 'mod_molliepayments_subscriptionterminated',
            'to_client' => $subscription->getClientId(),
            'subscription_id' => $subscription->getSid(),
        ]);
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
                    && $email->getTemplateRepository()->findOneBy(['actionCode' => $message['code']])?->isEnabled() !== false) {
                    throw new \UnexpectedValueException();
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            if (!$db->fetchOne('SELECT 1 FROM molliepayments_subscription_discrepancy WHERE fingerprint = ?', [$fingerprint])) {
                throw $e;
            }
        }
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
            $staff = $this->di['mod_service']('Staff');
            $eligible = false;
            foreach ($this->di['em']->getRepository(Admin::class)->findBy(['status' => Admin::STATUS_ACTIVE]) as $admin) {
                if ($admin->isCron() || !$staff->hasPermission($admin, 'invoice', 'view')) {
                    continue;
                }
                $eligible = true;
                $recipientFingerprint = hash('sha256', $fingerprint . ':' . $admin->getId());
                $this->queueOnce($recipientFingerprint, $message + ['to_admin' => $admin->getId()]);
            }
            if (!$eligible) {
                throw new \UnexpectedValueException();
            }
        } catch (\Throwable) {
            $this->di['logger']->warning('Mollie amount discrepancy notification could not be queued. Review invoice {invoice_id} and subscription {subscription_id}.', ['invoice_id' => $invoice->getId(), 'subscription_id' => $sid, 'expected' => $expected === null ? null : Amount::decimal($expected), 'received' => Amount::decimal($amount), 'currency' => $currency]);
        }
    }
}

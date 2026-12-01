<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Molliepayments\PaymentService;
use Box\Mod\Molliepayments\RecurringCollectionService;
use Box\Mod\Molliepayments\Support\Credentials;
use Box\Mod\Molliepayments\Support\MollieClientFactory;
use Mollie\Api\Http\Requests\GetCurrentProfileRequest;

if (PHP_SAPI !== 'cli' || getenv('IS_DDEV_PROJECT') !== 'true') {
    http_response_code(404);
    exit(1);
}

[, $action, $gatewayId, $clientId, $invoiceId] = array_pad($argv, 5, null);
if (!in_array($action, ['profile', 'check', 'create', 'inspect', 'reconcile'], true) || !ctype_digit($gatewayId ?? '')
    || ($action === 'profile' ? count($argv) !== 3 : (count($argv) !== 5 || !ctype_digit($clientId) || !ctype_digit($invoiceId)))) {
    fwrite(STDERR, "Usage: test-recurring.php profile GATEWAY_ID | check|create|inspect|reconcile GATEWAY_ID CUSTOMER_ID DISPOSABLE_INVOICE_ID\n");
    exit(1);
}

require '/var/www/html/src/load.php';
try {
    $em = $di['em'];
    $gateway = $em->find(PayGateway::class, (int) $gatewayId);
    if (!$gateway?->isTestMode() || !$gateway->isEnabled() || $gateway->getGateway() !== 'MolliePayments') {
        throw new RuntimeException();
    }
    $adapter = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
    $key = Credentials::key(['test_api_key' => $adapter->getParam('test_api_key')], 'test');
    $factory = static function (string $saved) use ($key) {
        if (!hash_equals($key, $saved)) {
            throw new RuntimeException();
        }

        return MollieClientFactory::create($key);
    };
    if ($action === 'profile') {
        if ($factory($key)->send(new GetCurrentProfileRequest())->resource !== 'profile') {
            throw new RuntimeException();
        }
        echo "Mollie authenticated the Test profile GET. No payment requested.\n";
        exit;
    }

    $invoice = $em->find(Invoice::class, (int) $invoiceId);
    if (!$invoice || (int) $invoice->getClientId() !== (int) $clientId) {
        throw new RuntimeException();
    }
    $payments = new PaymentService($di, $factory);
    if (in_array($action, ['check', 'create'], true)) {
        try {
            $context = (new RecurringCollectionService($di))->chargeContext($invoice);
        } catch (Payment_Exception $e) {
            // chargeContext reports local policy failures and performs no provider request.
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
        if ($context['environment'] !== 'test' || $context['gateway_id'] !== (int) $gatewayId || $context['client_id'] !== (int) $clientId) {
            throw new RuntimeException();
        }
        if ($action === 'check') {
            echo "Local eligibility passed. Provider verification runs immediately before creation.\n";
            exit;
        }
        $payments->createRecurring((int) $invoiceId);
    }
    $row = $em->getConnection()->fetchAssociative("SELECT id, payment_id, status, settled_transaction_id FROM molliepayments_attempt WHERE invoice_id = ? AND client_id = ? AND gateway_id = ? AND environment = 'test' AND mandate_id IS NOT NULL AND consent_version IS NULL", [$invoiceId, $clientId, $gatewayId]);
    if (!$row) {
        throw new RuntimeException();
    }
    if ($action === 'reconcile') {
        if (!$row['payment_id']) {
            throw new RuntimeException();
        }
        $payments->reconcile($row['id'], $row['payment_id']);
        echo "Explicit native reconciliation invoked. Inspect again to verify settlement.\n";
    } else {
        printf("Test attempt %s, status %s, settled transaction %s\n", $row['id'], $row['status'], $row['settled_transaction_id'] ?? 'none');
    }
} catch (Throwable) {
    fwrite(STDERR, "Test workflow stopped. Check the saved Test credential, native invoice, original authorization, policy gates and attempt history. Never replay an uncertain POST.\n");
    exit(1);
}

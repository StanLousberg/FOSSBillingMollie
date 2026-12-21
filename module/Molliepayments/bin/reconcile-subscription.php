<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = $argv[1] ?? '';
if (count($argv) !== 3 || !is_file($host . '/load.php') || !is_file($host . '/di.php')) {
    fwrite(STDERR, "Usage: php reconcile-subscription.php /absolute/path/to/FOSSBilling/src ATTEMPT_ID\n");
    exit(1);
}
require $host . '/load.php';
$di = require $host . '/di.php';
try {
    $di['mod_service']('Molliepayments')->payments()->provisionSubscription($argv[2], reconcile: true, operator: true);
    fwrite(STDOUT, "Subscription reconciliation checked. Verify the saved recovery record and native subscription status.\n");
} catch (Throwable) {
    fwrite(STDERR, "Subscription reconciliation could not finish. Inspect the recovery record and the matching Mollie schedule.\n");
    exit(1);
}

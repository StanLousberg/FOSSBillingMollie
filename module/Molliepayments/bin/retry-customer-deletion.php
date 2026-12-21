<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = $argv[1] ?? '';
if (count($argv) !== 3 || !is_file($host . '/load.php') || !is_file($host . '/di.php')) {
    fwrite(STDERR, "Usage: php retry-customer-deletion.php /absolute/path/to/FOSSBilling/src MAPPING_ID\n");
    exit(1);
}
require $host . '/load.php';
$di = require $host . '/di.php';
try {
    $di['mod_service']('Molliepayments')->customers()->retryCustomerDeletion($argv[2]);
    fwrite(STDOUT, "Mollie customer deletion confirmed for the saved mapping.\n");
} catch (Throwable) {
    fwrite(STDERR, "Mollie customer deletion remains unresolved. Inspect the recovery record and verify the saved profile and customer.\n");
    exit(1);
}

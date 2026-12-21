<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

use Box\Mod\Invoice\Exception\RetryableCallbackException;
use FOSSBilling\Core\Exception\InformationException;

final class CallbackFailure
{
    public static function retry(string $message): InformationException
    {
        if (class_exists(RetryableCallbackException::class)) {
            return new RetryableCallbackException($message);
        }

        // Older Core marks the row errored and can still claim it on redelivery.
        return new InformationException($message, null, 503);
    }
}

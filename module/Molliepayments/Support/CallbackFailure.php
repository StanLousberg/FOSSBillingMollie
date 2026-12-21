<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

use Box\Mod\Invoice\Exception\RetryableCallbackException;
use FOSSBilling\Core\Exception\InformationException;
use Mollie\Api\Exceptions\RequestException;
use Mollie\Api\Exceptions\RequestTimeoutException;
use Psr\Http\Client\NetworkExceptionInterface;

final class CallbackFailure
{
    public static function providerReason(\Throwable $error): string
    {
        if ($error instanceof NetworkExceptionInterface || $error instanceof RequestTimeoutException) {
            return 'network';
        }
        $status = $error instanceof RequestException ? $error->getStatusCode() : 0;

        return match (true) {
            $status === 429 => 'rate_limit',
            $status === 408 || $status >= 500 => 'provider_unavailable',
            in_array($status, [401, 403, 409], true) => 'provider_context_conflict',
            $status >= 400 && $status < 500 => 'provider_rejected',
            default => 'integrity_check_failed',
        };
    }

    public static function transient(string $reason): bool
    {
        return in_array($reason, ['network', 'rate_limit', 'provider_unavailable'], true);
    }

    public static function retry(string $message): InformationException
    {
        if (class_exists(RetryableCallbackException::class)) {
            return new RetryableCallbackException($message);
        }

        // Older Core marks the row errored and can still claim it on redelivery.
        return new InformationException($message, null, 503);
    }
}

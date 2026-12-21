<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

/** Transient inability to verify with the provider, including Customer lease contention. No SDK request is retained. */
final class ProviderUnavailableException extends \Payment_Exception
{
    public int $retryAfterSeconds = 0;

    public static function forProvider(string $message, \Throwable $error): self
    {
        $failure = new self($message, [], 503);
        if ($error instanceof \Mollie\Api\Exceptions\TooManyRequestsException) {
            $failure->retryAfterSeconds = $error->retryAfterSeconds ?? 0;
        }

        return $failure;
    }
}

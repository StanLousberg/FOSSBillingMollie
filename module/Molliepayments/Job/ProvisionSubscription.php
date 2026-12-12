<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Job;

final readonly class ProvisionSubscription
{
    public function __construct(
        public string $attemptId,
    ) {
    }
}

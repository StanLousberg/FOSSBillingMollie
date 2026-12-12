<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Molliepayments\Job\ProvisionSubscription;

final class ServiceJobs
{
    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            ProvisionSubscription::class => [
                'handle' => static function (ProvisionSubscription $job) use ($moduleService): void {
                    if (\Payment_Adapter_MolliePayments::supportsNativeSubscriptionCheckout()) {
                        $moduleService('Molliepayments')->payments()->provisionSubscription($job->attemptId);
                    }
                },
            ],
        ];
    }
}

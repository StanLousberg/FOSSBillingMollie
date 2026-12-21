<?php

declare(strict_types=1);

use Box\Mod\Molliepayments\PaymentService;
use Mollie\Api\Http\Requests\GetPaymentRequest;

require_once dirname(__DIR__) . '/SubscriptionContext.php';

test('settled first-payment callback commits mandate recovery before returning', function (): void {
    // This opt-in path measures the same fixture against the original PaymentService.
    $baseline = getenv('MOLLIEPAYMENTS_CALLBACK_BASELINE');
    if ($baseline && !class_exists(PaymentService::class, false)) {
        require $baseline;
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    $ctx->status = 'paid';
    $ctx->di['job_queue'] = new stdClass();
    $ctx->responses[GetPaymentRequest::class] = static function ($pending) use ($ctx) {
        usleep(50_000);
        $ctx->requests[] = $pending->createPsrRequest();

        return Mollie\Api\Fake\MockResponse::ok(mollieProviderPayment($ctx));
    };
    $count = static fn (): int => count($ctx->requests) + count($ctx->customerRequests) + count($ctx->mandateRequests);
    $before = $count();
    $start = hrtime(true);
    $tx = mollieWebhook($ctx);
    $elapsed = (hrtime(true) - $start) / 1e6;
    $calls = $count() - $before;
    if ($baseline || getenv('MOLLIEPAYMENTS_CALLBACK_TIMING')) {
        fwrite(STDERR, sprintf("First-payment callback: %.1f ms, %d mocked provider requests\n", $elapsed, $calls));
    }
    expect($tx->getStatus())->toBe('processed');
    if (!$baseline) {
        expect($calls)->toBe(1)
            ->and(mollieAttempt($ctx)['onboarding_status'])->toBe('pending_mandate')
            ->and((int) mollieAttempt($ctx)['settled_transaction_id'])->toBe($tx->getId());
    }
});

test('exhausted callback transport budget stops before external I/O', function (): void {
    $client = Box\Mod\Molliepayments\Support\MollieClientFactory::create(mollieDummyKey('test'), hrtime(true) - 1);
    expect(fn () => $client->send(new GetPaymentRequest('tr_disposable123')))
        ->toThrow(Mollie\Api\Exceptions\NetworkRequestException::class, 'callback budget exhausted');
});

<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\InvoiceItem;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CreateSubscriptionRequest;
use Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest;
use Mollie\Api\Http\Requests\GetSubscriptionRequest;

require_once __DIR__ . '/MultiOrderContext.php';

function mollieSubscriptionProvider(object $ctx, ?Closure $onPost = null): void
{
    $ctx->status = 'paid';
    $ctx->mutatePayment = static function (array $payment): array {
        $payment['method'] = 'creditcard';

        return $payment;
    };
    $ctx->mutateMandate = static function (array $mandate): array {
        $mandate['method'] = 'creditcard';

        return $mandate;
    };
    $ctx->subscriptionRequests = [];
    $ctx->changeSubscription = null;
    $ctx->responses[CreateSubscriptionRequest::class] = static function (PendingRequest $pending) use ($ctx, $onPost) {
        $request = $pending->createPsrRequest();
        $ctx->subscriptionRequests[] = $request;
        expect($ctx->db->isTransactionActive())->toBeFalse()
            ->and(mollieAttempt($ctx)['subscription_request'])->not->toBeNull();
        if ($onPost !== null) {
            $onPost();
        }

        return MockResponse::created(mollieSubscriptionResource($ctx));
    };
    $ctx->responses[GetSubscriptionRequest::class] = static function (PendingRequest $pending) use ($ctx) {
        $ctx->subscriptionRequests[] = $pending->createPsrRequest();

        return MockResponse::ok(mollieSubscriptionResource($ctx));
    };
    $ctx->responses[GetPaginatedSubscriptionsRequest::class] = static function (PendingRequest $pending) use ($ctx) {
        $request = $pending->createPsrRequest();
        $ctx->subscriptionRequests[] = $request;

        return MockResponse::ok(['count' => 1, '_embedded' => ['subscriptions' => [mollieSubscriptionResource($ctx)]],
            '_links' => ['self' => ['href' => (string) $request->getUri()]]]);
    };
}

function mollieSubscriptionResource(object $ctx): array
{
    $record = json_decode(mollieAttempt($ctx)['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
    $response = [
        'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => 'active', 'mode' => 'test',
        'customerId' => $record['customer'], 'mandateId' => $record['mandate'], 'method' => 'creditcard',
        'amount' => ['currency' => $record['currency'], 'value' => $record['amount']],
        'startDate' => $record['date'], 'nextPaymentDate' => $record['date'], 'interval' => $record['interval'],
        'description' => $record['description'], 'webhookUrl' => $record['webhook'], 'metadata' => $record['metadata'],
        '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/' . $record['profile']]],
    ];

    return $ctx->changeSubscription === null ? $response : ($ctx->changeSubscription)($response);
}

function mollieSubscriptionActivate(object $ctx): void
{
    $ctx->order->setStatus('active')->setActivatedAt(new DateTimeImmutable())
        ->setExpiresAt(new DateTimeImmutable('+1 month'));
    $ctx->item->setStatus(InvoiceItem::STATUS_EXECUTED);
    $ctx->em->flush();
}

function mollieProvisionSubscription(object $ctx): void
{
    // Deliberately unreachable through runtime routes while capability is off.
    (new ReflectionMethod($ctx->payments, 'provisionSubscription'))->invoke($ctx->payments, mollieAttempt($ctx)['id']);
}

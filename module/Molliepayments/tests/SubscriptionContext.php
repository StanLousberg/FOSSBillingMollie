<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\InvoiceItem;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CreateSubscriptionRequest;
use Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest;
use Mollie\Api\Http\Requests\GetSubscriptionRequest;

require_once __DIR__ . '/MultiOrderContext.php';

function mollieSubscriptionProvider(object $ctx, ?Closure $onPost = null, string $firstMethod = 'creditcard', string $mandateMethod = 'creditcard'): void
{
    $attempt = mollieAttempt($ctx);
    $consent = json_decode($attempt['consent_scope'], true, 512, JSON_THROW_ON_ERROR);
    if (!isset($consent['test_subscription'])) {
        // Model the saved enrollment from a capable host in recovery tests on the older CI pin.
        $consent['test_subscription'] = true;
        $consent['text'] = (new ReflectionMethod($ctx->payments, 'consentText'))->invoke($ctx->payments, $consent['scope'], $attempt['consent_version'], true);
        $ctx->payload['metadata']['scope_hash'] = hash('sha256', json_encode($consent, JSON_THROW_ON_ERROR));
        $ctx->db->update('molliepayments_attempt', [
            'consent_scope' => json_encode($consent, JSON_THROW_ON_ERROR),
            'consent_text' => $consent['text'],
        ], ['id' => $attempt['id']]);
        $ctx->gateway->setAllowRecurrent(true);
        $ctx->em->flush();
    }
    $ctx->payload['metadata']['subscription_enrollment'] = '1';
    $ctx->db->update('molliepayments_attempt', ['request' => json_encode($ctx->payload, JSON_THROW_ON_ERROR)], ['id' => $attempt['id']]);
    $ctx->status = 'paid';
    $ctx->mutatePayment = static function (array $payment) use ($firstMethod): array {
        $payment['method'] = $firstMethod;

        return $payment;
    };
    $ctx->mutateMandate = static function (array $mandate) use ($mandateMethod): array {
        $mandate['method'] = $mandateMethod;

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
        'customerId' => $record['customer'], 'mandateId' => $record['mandate'], 'method' => null,
        'amount' => ['currency' => $record['currency'], 'value' => $record['amount']],
        'startDate' => $record['date'], 'nextPaymentDate' => $record['date'], 'interval' => $record['interval'],
        'description' => $record['description'], 'webhookUrl' => $record['webhook'], 'metadata' => $record['metadata'],
        '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/' . $record['profile']]],
    ];

    return $ctx->changeSubscription === null ? $response : ($ctx->changeSubscription)($response);
}

function mollieSubscriptionDate(object $order, string $setter, string $date): DateTimeInterface
{
    $type = (new ReflectionMethod($order, $setter))->getParameters()[0]->getType();

    return $type?->getName() === DateTime::class ? new DateTime($date) : new DateTimeImmutable($date);
}

function mollieSubscriptionActivate(object $ctx): void
{
    $ctx->order->setStatus('active')->setActivatedAt(mollieSubscriptionDate($ctx->order, 'setActivatedAt', 'now'))
        ->setExpiresAt(mollieSubscriptionDate($ctx->order, 'setExpiresAt', '+1 month'));
    $ctx->item->setStatus(InvoiceItem::STATUS_EXECUTED);
    $ctx->em->flush();
}

function mollieProvisionSubscription(object $ctx): void
{
    $ctx->payments->provisionSubscription(mollieAttempt($ctx)['id']);
}

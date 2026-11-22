<?php

declare(strict_types=1);

use Box\Mod\Molliepayments\Support\Timestamps;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetMandateRequest;
use Mollie\Api\Http\Requests\GetPaginatedMandateRequest;

require_once __DIR__ . '/CollectionContext.php';

function mollieRecurringFixture(object $ctx, bool $combined = false): object
{
    mollieCollectionContext($ctx, $combined);
    $orders = $ctx->em->getRepository(Box\Mod\Order\Entity\Order::class)->findBy([], ['id' => 'ASC']);
    $ctx->invoice = mollieNativeRenewal($ctx, array_slice($orders, 1));
    $ctx->db->update('molliepayments_collection_policy', ['charge_activation_at' => Timestamps::now(-500)], ['client_id' => 0]);
    $ctx->services['client'] = $ctx->clientService;
    $ctx->paymentId = 'tr_recurring';
    mollieRecurringTransport($ctx);

    return $ctx;
}

function mollieRecurringTransport(object $ctx): void
{
    $ctx->posts = 0;
    $ctx->responses[GetMandateRequest::class] = static function ($pending) use ($ctx) {
        expect($ctx->db->isTransactionActive())->toBeFalse();
        $ctx->mandateRequests[] = $pending->createPsrRequest();

        return MockResponse::ok(mollieMandate($ctx));
    };
    $ctx->responses[GetPaginatedMandateRequest::class] = static function ($pending) use ($ctx) {
        expect($ctx->db->isTransactionActive())->toBeFalse();
        $request = $pending->createPsrRequest();
        parse_str($request->getUri()->getQuery(), $query);
        expect($query)->toBe(['from' => $ctx->mandateId, 'limit' => '1', 'scopes' => ['customer-not-present']]);

        return MockResponse::ok(['_links' => ['self' => ['href' => (string) $request->getUri()]], 'count' => (int) $ctx->mandateScope, '_embedded' => ['mandates' => $ctx->mandateScope ? [mollieMandate($ctx)] : []]]);
    };
    $ctx->responses[CreatePaymentRequest::class] = static function ($pending) use ($ctx) {
        ++$ctx->posts;
        $request = $pending->createPsrRequest();
        $ctx->payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $row = mollieAttempt($ctx);
        expect($ctx->db->isTransactionActive())->toBeFalse()->and($row['lease'])->not->toBeNull()
            ->and($row['idempotency_key'])->toBe($request->getHeaderLine('Idempotency-Key'))
            ->and($ctx->payload['metadata']['attempt_id'])->toBe($row['id']);
        $result = ['resource' => 'payment', 'id' => 'tr_recurring', 'status' => 'pending', 'mode' => 'test', 'profileId' => $ctx->profileId,
            'amount' => $ctx->payload['amount'], 'metadata' => $ctx->payload['metadata'], 'sequenceType' => 'recurring',
            'customerId' => $ctx->payload['customerId'], 'mandateId' => $ctx->payload['mandateId']];

        return MockResponse::created($ctx->mutatePayment ? ($ctx->mutatePayment)($result) : $result);
    };
}

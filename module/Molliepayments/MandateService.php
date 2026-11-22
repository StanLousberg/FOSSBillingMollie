<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Molliepayments\Repository\AttemptRepository;
use Box\Mod\Molliepayments\Support\Credentials;
use Box\Mod\Molliepayments\Support\ProviderUnavailableException;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Http\Requests\GetMandateRequest;
use Mollie\Api\Http\Requests\GetPaginatedMandateRequest;
use Mollie\Api\Resources\Mandate;
use Mollie\Api\Resources\Payment;

/** Read-only provider verification after financial commit, independent of browser identity. */
final class MandateService
{
    public function __construct(private readonly \Pimple\Container $di, private readonly ?\Closure $clientFactory = null)
    {
    }

    public function verify(string $attemptId, Payment $payment, ?string $ownedLease = null): void
    {
        $attempts = new AttemptRepository($this->di['em']->getConnection());
        $attempt = $attempts->find($attemptId);
        if ($attempt['consent_version'] === null || $attempt['settled_transaction_id'] === null || !$payment->isPaid()) {
            return;
        }
        $lease = $ownedLease ?? bin2hex(random_bytes(16));
        if ($ownedLease === null && !$attempts->acquire($attemptId, $lease)) {
            return;
        }
        $attempt = $attempts->find($attemptId);
        if ($attempt['lease'] !== $lease || $attempt['lease_until'] === null || $attempt['lease_until'] < Support\Timestamps::now()) {
            return;
        }
        $changes = ['onboarding_status' => 'pending_mandate', 'mandate_verified_at' => null];
        $category = 'pending';
        try {
            $payload = json_decode($attempt['request'], true, 512, JSON_THROW_ON_ERROR);
            $payments = new PaymentService($this->di, $this->clientFactory);
            $payments->assertAuthorization($attempt);
            if ($attempt['status'] !== 'paid' || $payments->validatePayment($attempt, $payment) !== 'paid') {
                throw new \UnexpectedValueException();
            }
            $method = $payment->method instanceof \BackedEnum ? $payment->method->value : $payment->method;
            $expected = match ($method) {
                'creditcard' => 'creditcard', 'paypal' => 'paypal',
                'ideal', 'bancontact', 'belfius', 'eps', 'kbc', 'paybybank' => 'directdebit',
                default => throw new \UnexpectedValueException(),
            };
            $gateway = $this->di['em']->find(PayGateway::class, (int) $attempt['gateway_id']);
            $adapter = $this->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            $field = Credentials::field($attempt['environment']);
            $key = Credentials::key([$field => $adapter->getParam($field)], $attempt['environment']);
            if (!hash_equals($attempt['credential_fingerprint'], hash_hmac('sha256', $attemptId, $key))) {
                throw new \UnexpectedValueException();
            }
            (new CustomerService($this->di, $this->clientFactory))->withOnboardingCustomer($attemptId, function (array $mapping, $client, string $mappingLease) use ($attempts, $attemptId, $lease, $attempt, $payment, $payload, $expected, &$changes, &$category): void {
                $mandateId = $payment->mandateId;
                $link = $payment->_links->mandate->href ?? null;
                if ($link !== null) {
                    $prefix = 'https://api.mollie.com/v2/customers/' . $payload['customerId'] . '/mandates/';
                    $linkedId = is_string($link) && str_starts_with($link, $prefix) ? substr($link, strlen($prefix)) : '';
                    if (!preg_match('/^mdt_[A-Za-z0-9]{1,124}$/D', $linkedId) || ($mandateId !== null && $mandateId !== $linkedId)) {
                        throw new \UnexpectedValueException();
                    }
                    $mandateId = $linkedId;
                }
                if ($mandateId !== null && $attempt['mandate_id'] !== null && $attempt['mandate_id'] !== $mandateId) {
                    throw new \UnexpectedValueException();
                }
                // Instrument/time similarity (and a stored ID alone) cannot prove payment association.
                // Require the authenticated Payment's explicit relation on every successful check.
                if ($mandateId === null) {
                    if (Support\Timestamps::expired($attempt['created_at'], 604800)) {
                        throw new \UnexpectedValueException();
                    }

                    return;
                }
                if (!preg_match('/^mdt_[A-Za-z0-9]{1,124}$/D', $mandateId)) {
                    throw new \UnexpectedValueException();
                }
                $snapshots = new MandateSnapshotService($this->di, $this->clientFactory, static function () use ($attempts, $attemptId, $lease): void {
                    $owned = $attempts->lock($attemptId);
                    if ($owned['lease'] !== $lease || $owned['lease_until'] === null || $owned['lease_until'] < Support\Timestamps::now()) {
                        throw new ProviderUnavailableException('Onboarding verification lease expired.', [], 409);
                    }
                });
                try {
                    try {
                        $mandate = $client->send(new GetMandateRequest($payload['customerId'], $mandateId));
                    } catch (ApiException $error) {
                        if (!in_array($error->getStatusCode(), [404, 410], true)) {
                            throw $error;
                        }
                        $snapshots->missing($mapping, $mappingLease, $mandateId, null);
                        // A known association was explicitly removed; never replace it by discovery.
                        $changes += ['mandate_id' => $mandateId, 'mandate_status' => 'invalid'];
                        $changes['onboarding_status'] = 'mandate_invalid';
                        $category = 'revoked';

                        return;
                    }
                    $this->assertMandate($mandate, $payload['customerId'], $attempt['environment'], $expected);
                    if ($mandate->id !== $mandateId) {
                        throw new \UnexpectedValueException();
                    }
                    $status = $mandate->status instanceof \BackedEnum ? $mandate->status->value : $mandate->status;
                    if (!in_array($status, ['valid', 'pending', 'invalid'], true)) {
                        throw new \UnexpectedValueException();
                    }
                    $changes += ['mandate_id' => $mandateId, 'mandate_status' => $status];
                    if ($status !== 'valid') {
                        $snapshots->snapshot($mapping, $client, $mappingLease, $mandateId, null, $mandate);
                        $changes['onboarding_status'] = $status === 'invalid' ? 'mandate_invalid' : 'pending_mandate';
                        $category = $status;

                        return;
                    }
                    // Scope filtering is supported even when this SDK version has no declared scopes property.
                    $verifiedBeforeScopeCheck = $mandate;
                    $scoped = $client->send(new GetPaginatedMandateRequest($payload['customerId'], from: $mandateId, limit: 1, scopes: ['customer-not-present']));
                    foreach ($scoped as $candidate) {
                        if ($candidate->id === $mandateId) {
                            $this->assertMandate($candidate, $payload['customerId'], $attempt['environment'], $expected);
                            unset($verifiedBeforeScopeCheck);
                            $snapshots->snapshot($mapping, $client, $mappingLease, $mandateId, null, $candidate, true);
                            if (!$candidate->isValid()) {
                                $changes['mandate_status'] = $candidate->isInvalid() ? 'invalid' : 'pending';
                                $changes['onboarding_status'] = $candidate->isInvalid() ? 'mandate_invalid' : 'pending_mandate';

                                return;
                            }
                            $changes['onboarding_status'] = 'ready';
                            $changes['mandate_verified_at'] = Support\Timestamps::now();

                            return;
                        }
                    }
                    throw new \UnexpectedValueException();
                } catch (\Throwable $error) {
                    if (isset($verifiedBeforeScopeCheck) && (new Repository\MandateRepository($attempts->connection))->find($mapping['id'], $mandateId) === null) {
                        $snapshots->snapshot($mapping, $client, $mappingLease, $mandateId, null, $verifiedBeforeScopeCheck);
                    }
                    $snapshots->failedCheck($mapping, $mappingLease, $mandateId, null);
                    throw $error;
                }
            });
        } catch (ProviderUnavailableException) {
            $changes = $this->onOutage($attempt);
            $category = 'provider_unavailable';
        } catch (ApiException $error) {
            $transient = $error->getStatusCode() >= 500 || in_array($error->getStatusCode(), [408, 429], true);
            $changes = $transient ? $this->onOutage($attempt) : ['onboarding_status' => 'manual_review', 'mandate_verified_at' => null];
            $category = $transient ? 'provider_unavailable' : 'provider_rejected';
        } catch (\Psr\Http\Client\ClientExceptionInterface) {
            $changes = $this->onOutage($attempt);
            $category = 'provider_unavailable';
        } catch (\Throwable) {
            $changes = ['onboarding_status' => 'manual_review', 'mandate_verified_at' => null];
            $category = 'verification_mismatch';
        } finally {
            $attempts->connection->update(AttemptRepository::TABLE, $changes + ['updated_at' => Support\Timestamps::now()], ['id' => $attemptId, 'lease' => $lease]);
            $attempts->release($attemptId, $lease);
            if ($changes['onboarding_status'] !== 'ready' || $category === 'provider_unavailable') {
                $this->di['logger']->warning('MolliePayments mandate check: {category}; attempt {attempt_id}.', ['category' => $category, 'attempt_id' => $attemptId]);
            }
        }
    }

    /** Called with the verified Customer lease held, outside a database transaction. */
    public function verifyForCollection(array $mapping, \Mollie\Api\MollieApiClient $client, string $lease, array $context): string
    {
        $id = $context['mandate_id'];
        $customer = $mapping['customer_id'];
        $snapshots = new MandateSnapshotService($this->di, $this->clientFactory);
        $snapshots->fence($mapping, $lease);
        try {
            $mandate = $client->send(new GetMandateRequest($customer, $id));
            $method = $mandate->method;
            if (!in_array($method, ['creditcard', 'directdebit', 'paypal'], true)
                || ($context['method'] !== null && $context['method'] !== $method)
                || ($method === 'directdebit' && $context['currency'] !== 'EUR')) {
                throw new \UnexpectedValueException();
            }
            $this->assertMandate($mandate, $customer, $mapping['environment'], $method);
            if ($mandate->id !== $id || !$mandate->isValid()) {
                if ($mandate->id === $id) {
                    $snapshots->snapshot($mapping, $client, $lease, $id, null, $mandate);
                }
                throw new \UnexpectedValueException();
            }
            if (!isset($mandate->scopes)) {
                $page = $client->send(new GetPaginatedMandateRequest($customer, from: $id, limit: 1, scopes: ['customer-not-present']));
                if (count($page) !== 1 || $page[0]->id !== $id || !$page[0]->isValid()) {
                    throw new \UnexpectedValueException();
                }
                $mandate = $page[0];
                $this->assertMandate($mandate, $customer, $mapping['environment'], $method);
            }
            $snapshot = $snapshots->snapshot($mapping, $client, $lease, $id, null, $mandate, true);
            if ($snapshot['revocation'] !== null) {
                throw new \UnexpectedValueException();
            }

            return $method;
        } catch (\Throwable $error) {
            if (!isset($mandate) && $error instanceof ApiException && in_array($error->getStatusCode(), [404, 410], true)) {
                $snapshots->missing($mapping, $lease, $id, null);
            } else {
                $snapshots->failedCheck($mapping, $lease, $id, null);
            }
            throw new \Payment_Exception('Recurring mandate verification failed.', [], 409);
        }
    }

    private function assertMandate(Mandate $mandate, string $customer, string $environment, string $method): void
    {
        $link = $mandate->_links->customer->href ?? null;
        if ($mandate->resource !== 'mandate' || !preg_match('/^mdt_[A-Za-z0-9]{1,124}$/D', $mandate->id)
            || $mandate->mode !== $environment || $mandate->method !== $method
            || ($mandate->customerId !== null && $mandate->customerId !== $customer)
            || ($mandate->customerId === null && $link !== 'https://api.mollie.com/v2/customers/' . $customer)
            || ($link !== null && $link !== 'https://api.mollie.com/v2/customers/' . $customer)
            || (isset($mandate->scopes) && (!is_array($mandate->scopes) || !in_array('customer-not-present', $mandate->scopes, true)))) {
            throw new \UnexpectedValueException();
        }
    }

    private function onOutage(array $attempt): array
    {
        return ['onboarding_status' => in_array($attempt['onboarding_status'], ['ready', 'manual_review', 'mandate_invalid'], true) ? $attempt['onboarding_status'] : 'pending_mandate', 'mandate_verified_at' => $attempt['mandate_verified_at']];
    }
}

<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Molliepayments\Repository\CustomerRepository;
use Box\Mod\Molliepayments\Support\Credentials;
use Box\Mod\Molliepayments\Support\MollieClientFactory;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Http\LinearRetryStrategy;
use Mollie\Api\Http\Requests\CreateCustomerRequest;
use Mollie\Api\Http\Requests\DeleteCustomerRequest;
use Mollie\Api\Http\Requests\GetCurrentProfileRequest;
use Mollie\Api\Http\Requests\GetCustomerRequest;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\CurrentProfile;
use Mollie\Api\Resources\Customer;

/** Internal prerequisite for explicit onboarding; never invoked by one-time checkout. */
final class CustomerService
{
    private readonly CustomerRepository $customers;

    /** @param \Closure(string): MollieApiClient|null $clientFactory */
    public function __construct(private readonly \Pimple\Container $di, private readonly ?\Closure $clientFactory = null)
    {
        Support\Compatibility::assertHost();
        $this->customers = new CustomerRepository($di['em']->getConnection());
    }

    /** Resolve only the authenticated client's mapping. Creation is always opt-in. */
    public function resolve(int $clientId, int $gatewayId, bool $create = false, bool $verify = false): ?string
    {
        $identity = $this->di['loggedin_client'] ?? null;
        if (!$identity instanceof Client || $clientId < 1 || (int) $identity->getId() !== $clientId) {
            throw new \Payment_Exception('Customer access denied.', [], 403);
        }

        return $this->run($clientId, $gatewayId, $create, $verify);
    }

    /** Trusted webhook path. Reads the committed attempt; never creates or impersonates a client. */
    public function withOnboardingCustomer(string $attemptId, \Closure $operation): void
    {
        $attempt = (new Repository\AttemptRepository($this->customers->connection))->find($attemptId);
        $payload = json_decode($attempt['request'], true, 512, JSON_THROW_ON_ERROR);
        $mapping = $this->customers->find((int) $attempt['client_id'], (int) $attempt['gateway_id'], $attempt['environment']);
        if ($attempt['status'] !== 'paid' || $attempt['settled_transaction_id'] === null || $attempt['consent_version'] === null
            || ($payload['sequenceType'] ?? null) !== 'first' || $mapping === null
            || $mapping['id'] !== ($payload['metadata']['customer_mapping'] ?? null)
            || $mapping['profile_id'] !== ($payload['metadata']['profile_id'] ?? null)
            || $mapping['customer_id'] !== ($payload['customerId'] ?? null)) {
            throw new \Payment_Exception('Unverified onboarding Customer context.');
        }
        $this->withVerifiedMapping($mapping['id'], static function (array $current, $client, string $lease) use ($mapping, $operation): void {
            if ($current['customer_id'] !== $mapping['customer_id'] || $current['profile_id'] !== $mapping['profile_id']) {
                throw new \Payment_Exception('Onboarding Customer context changed.');
            }
            $operation($current, $client, $lease);
        });
    }

    public function prepareDeletion(int $clientId): void
    {
        $db = $this->customers->connection;
        if ($db->fetchOne('SELECT id FROM molliepayments_customer WHERE client_id = ? AND customer_id IS NULL', [$clientId])) {
            throw new \Payment_Exception('Resolve the pending Mollie Customer creation before deleting this client.', [], 409);
        }
        $db->executeStatement("UPDATE molliepayments_customer SET deletion_due_at = ? WHERE client_id = ? AND status <> 'deleted'", [Support\Timestamps::now(), $clientId]);
    }

    public function deletePending(?int $clientId = null, ?string $mappingId = null): void
    {
        $db = $this->customers->connection;
        if ($db->isTransactionActive()) {
            throw new \Payment_Exception('Customer deletion requires a committed database connection.');
        }
        if ($clientId !== null) {
            // Include mappings reserved between the before-delete event and the native client row lock.
            $db->executeStatement("UPDATE molliepayments_customer SET deletion_due_at = ? WHERE client_id = ? AND deletion_due_at IS NULL AND status <> 'deleted' AND (error IS NULL OR error <> 'customer_deletion_review')", [Support\Timestamps::now(), $clientId]);
        }
        $now = Support\Timestamps::now();
        $where = 'WHERE (c.lease IS NULL OR c.lease_until < ?) AND NOT EXISTS (SELECT 1 FROM client n WHERE n.id = c.client_id)';
        if ($mappingId !== null) {
            $ids = $db->fetchFirstColumn("SELECT c.id FROM molliepayments_customer c $where AND c.id = ? AND c.status = 'deletion_pending' AND (c.deletion_due_at IS NULL OR c.deletion_due_at <= ?)", [$now, $mappingId, $now]);
        } else {
            $params = [$now];
            if ($clientId !== null) {
                $where .= ' AND c.client_id = ?';
                $params[] = $clientId;
            }
            $ids = $db->fetchFirstColumn(
                "SELECT id FROM (
                    SELECT c.id, c.deletion_due_at, ROW_NUMBER() OVER (PARTITION BY c.client_id ORDER BY c.deletion_due_at, c.id) AS position_in_customer
                      FROM molliepayments_customer c $where AND c.deletion_due_at <= ?
                ) candidates WHERE position_in_customer = 1 ORDER BY deletion_due_at, id LIMIT 5",
                [...$params, $now],
            );
        }
        foreach ($ids as $id) {
            $lease = bin2hex(random_bytes(16));
            if (!$this->customers->acquire($id, $lease)) {
                continue;
            }
            try {
                $row = $db->fetchAssociative('SELECT * FROM molliepayments_customer WHERE id = ? AND NOT EXISTS (SELECT 1 FROM client WHERE id = molliepayments_customer.client_id)', [$id]);
                if (!$row || $row['deletion_due_at'] > Support\Timestamps::now()
                    || ($mappingId === null && $row['deletion_due_at'] === null)
                    || ($mappingId !== null && $row['status'] !== 'deletion_pending')) {
                    continue;
                }
                $started = $row['deletion_started_at'] ?? Support\Timestamps::now();
                if ($mappingId === null && Support\Timestamps::expired($started, 604800)) {
                    $this->customers->update($id, $lease, ['status' => 'deletion_pending', 'error' => 'customer_deletion_review', 'deletion_due_at' => null]);
                    continue;
                }
                $failures = (int) $row['deletion_retries'] + 1;
                $this->customers->update($id, $lease, [
                    'status' => 'deletion_pending', 'error' => 'customer_deletion_pending', 'deletion_started_at' => $started,
                    'deletion_retries' => $failures, 'deletion_due_at' => Support\Timestamps::retryAt($failures),
                ]);
                try {
                    $this->deleteProviderCustomer($row);
                    $this->customers->update($id, $lease, ['status' => 'deleted', 'deletion_due_at' => null, 'error' => null]);
                } catch (\Throwable $error) {
                    $reason = Support\CallbackFailure::providerReason($error);
                    if (!Support\CallbackFailure::transient($reason)) {
                        $this->customers->update($id, $lease, ['error' => 'customer_deletion_review', 'deletion_due_at' => null]);
                    } elseif ($error instanceof \Mollie\Api\Exceptions\TooManyRequestsException) {
                        $this->customers->update($id, $lease, ['deletion_due_at' => Support\Timestamps::retryAt($failures, $error->retryAfterSeconds ?? 0)]);
                    }
                }
            } finally {
                $this->customers->release($id, $lease);
            }
        }
    }

    public function retryCustomerDeletion(string $mappingId): void
    {
        if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{32}$/D', $mappingId)) {
            throw new \Payment_Exception('Invalid customer cleanup request.', [], 403);
        }
        $this->deletePending(mappingId: $mappingId);
        if ($this->customers->connection->fetchOne('SELECT status FROM molliepayments_customer WHERE id = ?', [$mappingId]) !== 'deleted') {
            throw new \Payment_Exception('Customer cleanup remains unresolved.');
        }
    }

    private function deleteProviderCustomer(array $row): void
    {
        if (!$this->validCustomerId($row['customer_id'] ?? '')) {
            throw new \Payment_Exception('Unresolved Mollie Customer identity.');
        }
        [, $key] = $this->context((int) $row['gateway_id'], $row['environment']);
        $this->assertCredential($row, $key);
        $client = $this->clientFactory !== null ? ($this->clientFactory)($key) : MollieClientFactory::create($key);
        $client->setRetryStrategy(new LinearRetryStrategy(maxRetries: 0));
        $profile = $client->send(new GetCurrentProfileRequest());
        if (!$profile instanceof CurrentProfile || $profile->resource !== 'profile' || $profile->id !== $row['profile_id']) {
            throw new \Payment_Exception('Customer profile mismatch.');
        }
        try {
            $customer = $client->send(new GetCustomerRequest($row['customer_id']));
            $this->assertCustomerIdentity($customer, $row, $row['customer_id']);
            if ($client->send(new DeleteCustomerRequest($row['customer_id']))->status() !== 204) {
                throw new \Payment_Exception('Unexpected Mollie Customer deletion response.');
            }
        } catch (ApiException $error) {
            if ($error->getStatusCode() !== 404) {
                throw $error;
            }
        }
    }

    /** Explicit operator recovery, authenticated GET only, never a replacement POST. */
    public function recover(int $clientId, int $gatewayId, string $mappingId, string $customerId): string
    {
        if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{32}$/D', $mappingId) || !$this->validCustomerId($customerId)) {
            throw new \Payment_Exception('Invalid customer recovery request.', [], 403);
        }

        return $this->run($clientId, $gatewayId, false, true, [$mappingId, $customerId])
            ?? throw new \Payment_Exception('Customer mapping not found.');
    }

    /** Fail closed when saved gateway credentials/mode change during administration. */
    public function assertSavedMapping(array $mapping): void
    {
        $gateway = $this->di['em']->find(PayGateway::class, (int) $mapping['gateway_id']);
        if (!$gateway instanceof PayGateway) {
            throw new \Payment_Exception('Customer gateway no longer exists.', [], 409);
        }
        $this->di['em']->refresh($gateway);
        [$environment, $key] = $this->context((int) $mapping['gateway_id']);
        $this->assertCredential($mapping, $key);
        if ($environment !== $mapping['environment']) {
            throw new \Payment_Exception('Customer environment changed.', [], 409);
        }
    }

    /** Internal admin operation: verify an existing mapping, never create or reassign it. */
    public function withVerifiedMapping(string $mappingId, \Closure $operation): mixed
    {
        $db = $this->customers->connection;
        $row = $db->fetchAssociative('SELECT * FROM molliepayments_customer WHERE id = ?', [$mappingId]);
        if (!$row || $row['status'] !== 'ready' || $row['customer_id'] === null) {
            throw new \Payment_Exception('A verified existing Customer mapping is required.', [], 409);
        }
        $this->assertSavedMapping($row);
        $this->run((int) $row['client_id'], (int) $row['gateway_id'], false, true);
        $lease = bin2hex(random_bytes(16));
        if (!$this->customers->acquire($mappingId, $lease)) {
            throw new Support\ProviderUnavailableException('Customer operation already in progress. Retry later.', [], 409);
        }
        try {
            $current = $this->customers->find((int) $row['client_id'], (int) $row['gateway_id'], $row['environment']);
            if ($current === null || $current['status'] !== 'ready' || $current['customer_id'] !== $row['customer_id'] || $current['profile_id'] !== $row['profile_id']) {
                throw new \Payment_Exception('Customer context changed. Reload and retry.', [], 409);
            }
            [$environment, $key] = $this->context((int) $row['gateway_id']);
            $this->assertCredential($current, $key);
            if ($environment !== $row['environment']) {
                throw new \Payment_Exception('Customer environment changed.', [], 409);
            }
            $client = $this->provider(fn () => $this->clientFactory !== null ? ($this->clientFactory)($key) : MollieClientFactory::create($key));

            return $operation($current, $client, $lease);
        } finally {
            $this->customers->release($mappingId, $lease);
        }
    }

    private function run(int $clientId, int $gatewayId, bool $create, bool $verify, ?array $recovery = null): ?string
    {
        $db = $this->customers->connection;
        if ($db->isTransactionActive()) {
            throw new \Payment_Exception('Customer operations require a committed database connection.');
        }
        $nativeClient = $clientId > 0 ? $this->di['em']->find(Client::class, $clientId) : null;
        if (!$nativeClient instanceof Client) {
            throw new \Payment_Exception('Customer not found.', [], 404);
        }
        [$environment, $key] = $this->context($gatewayId);
        $row = $this->customers->find($clientId, $gatewayId, $environment);
        if ($recovery !== null && ($row === null || !hash_equals($row['id'], $recovery[0]))) {
            throw new \Payment_Exception('Customer recovery context mismatch.');
        }
        if ($row === null && !$create) {
            return null;
        }
        if ($row !== null) {
            $this->assertCredential($row, $key);
            if ($recovery !== null && $row['customer_id'] !== null && $row['customer_id'] !== $recovery[1]) {
                throw new \Payment_Exception('Recovery cannot replace an existing Customer.');
            }
            if ($row['customer_id'] === null && !$create && $recovery === null) {
                throw new \Payment_Exception('Customer creation is unresolved. Request an explicit retry or operator recovery.');
            }
            if ($row['status'] === 'ready' && !$verify && $recovery === null) {
                return $row['customer_id'];
            }
        }
        $client = $this->provider(fn () => $this->clientFactory !== null ? ($this->clientFactory)($key) : MollieClientFactory::create($key));
        $profile = $this->provider(fn () => $client->send(new GetCurrentProfileRequest()));
        if (!$profile instanceof CurrentProfile || $profile->resource !== 'profile' || !isset($profile->id) || !preg_match('/^pfl_[A-Za-z0-9]{1,124}$/D', $profile->id)) {
            throw new \Payment_Exception('Unexpected Mollie profile response.');
        }
        if ($row === null) {
            $id = bin2hex(random_bytes(16));
            $row = $this->customers->reserve([
                'id' => $id, 'client_id' => $clientId, 'gateway_id' => $gatewayId, 'environment' => $environment,
                'profile_id' => $profile->id, 'customer_id' => null, 'status' => 'creating',
                'idempotency_key' => $id, 'credential_fingerprint' => hash_hmac('sha256', $id, $key),
                'request' => Support\CustomerRequest::snapshot($nativeClient, $id, $this->di['crypt']),
                'created_at' => Support\Timestamps::now(), 'updated_at' => Support\Timestamps::now(), 'lease' => null, 'lease_until' => null, 'error' => null,
            ]);
        }
        $this->assertCredential($row, $key);
        $lease = bin2hex(random_bytes(16));
        if (!$this->customers->acquire($row['id'], $lease)) {
            throw new Support\ProviderUnavailableException('Customer operation already in progress. Retry later.', [], 409);
        }
        try {
            $row = $this->customers->find($clientId, $gatewayId, $environment);
            if (!hash_equals($row['profile_id'], $profile->id)) {
                $this->customers->update($row['id'], $lease, ['status' => 'blocked', 'error' => 'profile_context_changed']);
                throw new \Payment_Exception('Customer merchant/profile context changed. Operator reconciliation required.');
            }
            $providerId = $recovery[1] ?? $row['customer_id'];
            if ($row['customer_id'] !== null && $providerId !== $row['customer_id']) {
                throw new \Payment_Exception('Recovery cannot replace an existing Customer.');
            }
            if ($providerId === null) {
                if (!$create) {
                    throw new \Payment_Exception('Customer creation requires an explicit request.');
                }
                if (Support\Timestamps::expired($row['created_at'], 2700)) {
                    $this->customers->update($row['id'], $lease, ['error' => 'recovery_required']);
                    throw new \Payment_Exception('Unresolved Customer creation requires operator recovery.');
                }
            }
            try {
                if ($providerId === null) {
                    $payload = Support\CustomerRequest::payload($row['request'], $row['id'], $this->di['crypt']);
                    $client->setIdempotencyKey($row['idempotency_key']);
                    $customer = $this->provider(fn () => $client->send(new CreateCustomerRequest(name: $payload['name'] ?? null, email: $payload['email'] ?? null, metadata: $payload['metadata'])));
                } else {
                    $customer = $this->provider(fn () => $client->send(new GetCustomerRequest($providerId)));
                }
                $this->assertCustomerIdentity($customer, $row, $providerId);
                $this->customers->update($row['id'], $lease, ['customer_id' => $customer->id, 'status' => 'ready', 'error' => null]);

                return $customer->id;
            } catch (Support\ProviderUnavailableException $error) {
                $this->customers->update($row['id'], $lease, ['error' => 'provider_unavailable']);
                throw $error;
            } catch (\Throwable) {
                $this->customers->update($row['id'], $lease, ['error' => 'verification_or_provider_error', 'status' => $row['customer_id'] === null ? 'creating' : 'blocked']);
                throw new \Payment_Exception('Customer operation unavailable or unverified. The mapping is preserved; retry safely or use operator recovery.');
            }
        } finally {
            $this->customers->release($row['id'], $lease);
        }
    }

    private function assertCredential(array $row, string $key): void
    {
        if (!hash_equals($row['credential_fingerprint'], hash_hmac('sha256', $row['id'], $key))) {
            throw new \Payment_Exception('Customer credential context changed. Operator reconciliation required.');
        }
    }

    private function context(int $gatewayId, ?string $savedEnvironment = null): array
    {
        $gateway = $gatewayId > 0 ? $this->di['em']->find(PayGateway::class, $gatewayId) : null;
        if (!$gateway instanceof PayGateway || $gateway->getGateway() !== 'MolliePayments' || ($savedEnvironment === null && !$gateway->isEnabled())) {
            throw new \Payment_Exception('Invalid or disabled MolliePayments gateway.');
        }
        $environment = $savedEnvironment ?? ($gateway->isTestMode() ? 'test' : 'live');
        try {
            $adapter = $this->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            if (!$adapter instanceof \Payment_Adapter_MolliePayments) {
                throw new \UnexpectedValueException();
            }
            $field = Credentials::field($environment);

            return [$environment, Credentials::key([$field => $adapter->getParam($field)], $environment)];
        } catch (\Throwable) {
            throw new \Payment_Exception('MolliePayments saved credentials could not be loaded.');
        }
    }

    private function assertCustomerIdentity(mixed $customer, array $row, ?string $expectedId): void
    {
        $metadata = ['molliepayments_customer' => $row['id']];
        if (!$customer instanceof Customer || $customer->resource !== 'customer' || !isset($customer->id, $customer->mode)
            || !$this->validCustomerId($customer->id) || $customer->mode !== $row['environment']
            || ($expectedId !== null && $customer->id !== $expectedId)
            || (array) ($customer->metadata ?? []) !== $metadata
            || (json_decode($row['request'], true, 512, JSON_THROW_ON_ERROR)['metadata'] ?? null) !== $metadata) {
            throw new \Payment_Exception('Mollie Customer identity verification failed. Operator recovery required.');
        }
    }

    private function validCustomerId(string $id): bool
    {
        return (bool) preg_match('/^cst_[A-Za-z0-9]{1,251}$/D', $id);
    }

    private function provider(\Closure $request): mixed
    {
        try {
            return $request();
        } catch (ApiException $error) {
            if (!in_array($error->getStatusCode(), [408, 429], true) && $error->getStatusCode() < 500) {
                throw new \Payment_Exception('Mollie Customer request was rejected. Verify the saved context.');
            }
            throw new Support\ProviderUnavailableException('Mollie Customer service temporarily unavailable. The mapping is preserved; retry safely later.', [], 503);
        } catch (\Throwable) {
            // Never chain SDK exceptions: their requests may contain secrets or personal data.
            throw new Support\ProviderUnavailableException('Mollie Customer service temporarily unavailable. The mapping is preserved; retry safely later.', [], 503);
        }
    }
}

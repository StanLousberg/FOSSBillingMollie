<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Repository;

use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Molliepayments\Support\Timestamps;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class AttemptRepository
{
    public const ENROLLMENT = "a.environment = 'test' AND a.consent_version = '" . \Box\Mod\Molliepayments\PaymentService::CONSENT_VERSION . "' AND a.status = 'paid' AND a.request LIKE '%\"subscription!_enrollment\":\"1\"%' ESCAPE '!'";

    public const TABLE = 'molliepayments_attempt';

    public function __construct(public readonly Connection $connection)
    {
    }

    public function find(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM molliepayments_attempt WHERE id = ?', [$id])
            ?: throw new \Payment_Exception('Unknown MolliePayments attempt.', [], 404);

        return self::normalize($row);
    }

    public function active(int $invoiceId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM molliepayments_attempt WHERE active_invoice = ?', [$invoiceId]);

        return $row ? self::normalize($row) : null;
    }

    /** Reservation is committed before making any network request. */
    public function reserve(array $record): array
    {
        try {
            // A savepoint keeps PostgreSQL's surrounding transaction usable on conflict.
            $this->connection->transactional(fn () => $this->connection->insert(self::TABLE, $record));
        } catch (UniqueConstraintViolationException) {
            return $this->active((int) $record['invoice_id'])
                ?? throw new \Payment_Exception('MolliePayments reservation conflict. Please retry.');
        }

        return $this->find($record['id']);
    }

    public function update(string $id, array $changes): void
    {
        $this->connection->update(self::TABLE, $changes + ['updated_at' => Timestamps::now()], ['id' => $id]);
    }

    public function subscriptionAttemptsForOrder(int $orderId, string $consentVersion): array
    {
        $orderFilter = 'item.rel_id = :reference';
        $parameters = ['reference' => (string) $orderId, 'consent' => $consentVersion, 'enrollment' => '%"subscription!_enrollment":"1"%'];
        if (method_exists(InvoiceItemRepository::class, 'normalizedLegacyOrderReference')) {
            $legacy = InvoiceItemRepository::normalizedLegacyOrderReference($this->connection, 'item.rel_id');
            $reference = InvoiceItemRepository::orderIdAsReference($this->connection, ':reference');
            $orderFilter = "(item.order_id = :order_id OR (item.order_id IS NULL AND $legacy = $reference))";
            $parameters['order_id'] = $orderId;
        }

        return $this->connection->fetchFirstColumn(
            "SELECT DISTINCT a.id FROM invoice_item item
             JOIN molliepayments_attempt a ON a.invoice_id = item.invoice_id
             WHERE item.type = 'order' AND $orderFilter AND a.environment = 'test'
               AND a.consent_version = :consent AND a.subscription_terminated_at IS NULL
               AND a.request LIKE :enrollment ESCAPE '!'",
            $parameters,
        );
    }

    public function requestSubscriptionStatusReview(string $id): void
    {
        $this->connection->executeStatement(
            "UPDATE molliepayments_attempt SET error = 'subscription_status_pending', subscription_retry_at = ?
              WHERE id = ? AND error IS NULL AND subscription_terminated_at IS NULL",
            [Timestamps::now(300), $id],
        );
    }

    public function subscriptionRecoveryCandidates(string $consentVersion): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT id FROM (
                SELECT a.id, COALESCE(a.subscription_retry_at, a.updated_at) AS due,
                       ROW_NUMBER() OVER (PARTITION BY a.client_id ORDER BY COALESCE(a.subscription_retry_at, a.updated_at), a.id) AS position_in_customer
                  FROM molliepayments_attempt a
                  LEFT JOIN subscription s ON s.sid = a.subscription_id AND s.pay_gateway_id = a.gateway_id AND s.rel_type = 'invoice' AND s.rel_id = a.invoice_id
                  LEFT JOIN client_order o ON o.id = a.subscription_order_id
                 WHERE a.environment = 'test' AND a.status = 'paid' AND a.consent_version = ? AND a.subscription_terminated_at IS NULL
                   AND a.settled_transaction_id IS NOT NULL
                   AND (a.error IS NULL OR a.error NOT IN ('subscription_recovery_expired', 'subscription_cancel_expired', 'subscription_rejected', 'subscription_cancel_blocked', 'subscription_recovery_blocked', 'subscription_status_blocked'))
                   AND (a.subscription_retry_at <= ? OR (a.subscription_retry_at IS NULL AND a.updated_at < ?))
                   AND ((a.subscription_request IS NOT NULL AND (s.id IS NULL OR o.id IS NULL OR o.status = 'canceled' OR s.status = 'canceled'))
                        OR a.error IN ('subscription_cancellation_pending', 'subscription_status_pending')
                        OR (a.subscription_request IS NULL AND " . self::ENROLLMENT . '))
            ) candidates WHERE position_in_customer = 1 ORDER BY due, id LIMIT 5',
            [$consentVersion, Timestamps::now(), Timestamps::now(-300)],
        );
    }

    public function extendSubscriptionRetry(string $id, int $retryAfter): void
    {
        $attempt = $this->find($id);
        $due = Timestamps::retryAt((int) $attempt['subscription_retries'], $retryAfter);
        $this->connection->executeStatement(
            'UPDATE molliepayments_attempt SET subscription_retry_at = ? WHERE id = ? AND (subscription_retry_at IS NULL OR subscription_retry_at < ?)',
            [$due, $id, $due],
        );
    }

    public function blockSubscriptionRecovery(string $id, string $reason): void
    {
        $attempt = $this->find($id);
        $cancellation = in_array($attempt['error'], ['subscription_cancellation_pending', 'subscription_cancel_expired', 'subscription_cancel_blocked'], true);
        $this->update($id, [
            'error' => $cancellation ? 'subscription_cancel_blocked'
                : (in_array($attempt['error'], ['subscription_status_pending', 'subscription_status_blocked'], true)
                    ? 'subscription_status_blocked' : 'subscription_recovery_blocked'),
            'subscription_failure' => $reason,
        ]);
    }

    public function acquire(string $id, string $lease): bool
    {
        return $this->connection->executeStatement(
            'UPDATE molliepayments_attempt SET lease = ?, lease_until = ? WHERE id = ? AND (lease IS NULL OR lease_until < ?)',
            [$lease, Timestamps::now(180), $id, Timestamps::now()]
        ) === 1;
    }

    public function release(string $id, string $lease): void
    {
        $this->connection->executeStatement('UPDATE molliepayments_attempt SET lease = NULL, lease_until = NULL WHERE id = ? AND lease = ?', [$id, $lease]);
    }

    /** Caller holds the invoice lock first, keeping a consistent lock order. */
    public function lock(string $id): array
    {
        $this->connection->executeStatement('UPDATE molliepayments_attempt SET updated_at = updated_at WHERE id = ?', [$id]);

        return $this->find($id);
    }

    public static function normalize(array $row): array
    {
        // SQLite's NUMERIC affinity returns floats; MySQL/PostgreSQL return decimal strings.
        $row['amount'] = is_float($row['amount']) ? number_format($row['amount'], 2, '.', '') : (string) $row['amount'];

        return $row;
    }
}

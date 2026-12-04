<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Repository;

use Box\Mod\Molliepayments\Support\Timestamps;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class AttemptRepository
{
    public const TABLE = 'molliepayments_attempt';
    public const SUBSCRIPTION_ACTIVATION_PENDING = 'subscription_activation_pending';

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

    public function subscriptionCandidates(string $consentVersion, bool $creationEnabled, ?int $activatedOrderId = null): array
    {
        $orderReference = $this->connection->getDatabasePlatform()->getConcatExpression("''", 'activated.id');
        $orderId = $activatedOrderId ?? 0;

        return $this->connection->fetchFirstColumn(
            "SELECT a.id FROM molliepayments_attempt a
             LEFT JOIN subscription s ON s.sid = a.subscription_id AND s.pay_gateway_id = a.gateway_id AND s.rel_type = 'invoice' AND s.rel_id = a.invoice_id
             LEFT JOIN client_order o ON o.id = a.subscription_order_id
             WHERE a.environment = 'test' AND a.status = 'paid' AND a.consent_version = ? AND a.subscription_terminated_at IS NULL
               AND (a.subscription_request IS NOT NULL OR (? = '1' AND a.onboarding_status = 'ready' AND a.request LIKE ? ESCAPE '!'
                 AND EXISTS (SELECT 1 FROM invoice i WHERE i.id = a.invoice_id)))
               AND a.settled_transaction_id IS NOT NULL
               AND (CASE WHEN a.subscription_request IS NULL AND a.error = ? THEN
                    CASE WHEN EXISTS (
                        SELECT 1 FROM invoice_item item JOIN client_order activated ON item.rel_id = $orderReference
                        WHERE item.invoice_id = a.invoice_id AND item.type = 'order'
                          AND (? = '0' OR activated.id = ?)
                          AND activated.status = 'active' AND activated.activated_at <= ?
                    ) AND NOT EXISTS (
                        SELECT 1 FROM invoice_item pending WHERE pending.invoice_id = a.invoice_id AND pending.type = 'order'
                          AND (pending.status IS NULL OR pending.status <> 'executed')
                    ) THEN 1 ELSE 0 END
                    WHEN ? = '0' AND a.updated_at < ? THEN 1 ELSE 0 END) = 1
               AND (s.id IS NULL OR o.id IS NULL OR o.status = 'canceled' OR a.updated_at < ?)
             ORDER BY CASE WHEN s.id IS NULL OR o.id IS NULL OR o.status = 'canceled' THEN 0 ELSE 1 END, a.updated_at, a.id LIMIT 5",
            // New enrollments use canonical json_encode output. Provisioning verifies the decoded marker.
            [$consentVersion, $creationEnabled ? '1' : '0', '%"subscription!_enrollment":"1"%',
                self::SUBSCRIPTION_ACTIVATION_PENDING, $orderId, $orderId, date('Y-m-d H:i:s'), $orderId, Timestamps::now(-300), Timestamps::now(-3600)],
        );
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

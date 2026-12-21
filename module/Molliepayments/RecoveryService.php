<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Molliepayments\Support\Timestamps;
use Doctrine\DBAL\Connection;

final class RecoveryService
{
    public function __construct(private readonly Connection $db)
    {
    }

    private function query(): string
    {
        $transaction = $this->db->quoteSingleIdentifier('transaction');

        return "SELECT a.id, 'payment' AS record_type, a.client_id, a.invoice_id, a.gateway_id, a.environment,
                       a.payment_id, a.subscription_id, a.mandate_id, NULL AS customer_id,
                       COALESCE(t.updated_at, a.updated_at) AS updated_at, a.recovery_notified, a.recovery_notice_at,
                       t.id AS transaction_id, t.txn_id AS renewal_payment_id,
                       CASE
                           WHEN a.status = 'paid' AND a.settled_transaction_id IS NULL THEN 'settlement'
                           WHEN a.active_invoice IS NOT NULL AND a.payment_id IS NULL AND (a.error IS NOT NULL OR a.created_at <= :stale) THEN 'creation'
                           WHEN t.id IS NOT NULL THEN 'renewal_settlement'
                           WHEN a.error IN ('subscription_cancellation_pending', 'subscription_cancel_expired') THEN 'cancellation'
                           WHEN a.error = 'subscription_status_pending' THEN 'subscription_status'
                           WHEN a.error IN ('subscription_rejected', 'subscription_recovery_expired')
                               OR (a.subscription_request IS NOT NULL AND a.subscription_terminated_at IS NULL AND s.id IS NULL) THEN 'provisioning'
                           WHEN a.onboarding_status IN ('manual_review', 'mandate_invalid', 'pending_mandate') AND a.settled_transaction_id IS NOT NULL THEN 'mandate'
                       END AS problem,
                       CASE
                           WHEN t.id IS NOT NULL THEN 'native_renewal'
                           WHEN a.error = 'creation_outcome_unknown' THEN 'unknown_write'
                           WHEN a.error = 'creation_requires_reconciliation' THEN 'creation_blocked'
                           WHEN a.error = 'subscription_rejected' THEN 'request_rejected'
                           WHEN a.error IN ('subscription_recovery_expired', 'subscription_cancel_expired') THEN 'retry_expired'
                           WHEN a.onboarding_status = 'manual_review' THEN 'mandate_review'
                           WHEN a.onboarding_status = 'mandate_invalid' THEN 'mandate_invalid'
                       END AS reason,
                       CASE
                           WHEN a.payment_id IS NULL AND a.created_at > :creation_window THEN a.creation_retry_at
                           WHEN a.error IN ('subscription_cancellation_pending', 'subscription_status_pending') THEN a.subscription_retry_at
                           WHEN a.subscription_request IS NOT NULL AND a.error IS NULL AND s.id IS NULL THEN a.subscription_retry_at
                           WHEN a.onboarding_status = 'pending_mandate' THEN a.mandate_retry_at
                       END AS retry_at
                  FROM molliepayments_attempt a
                  LEFT JOIN subscription s ON s.sid = a.subscription_id AND s.pay_gateway_id = a.gateway_id
                      AND s.rel_type = 'invoice' AND s.rel_id = a.invoice_id
                  LEFT JOIN $transaction t ON t.id = (
                      SELECT MAX(x.id) FROM $transaction x
                       WHERE x.gateway_id = a.gateway_id AND x.s_id = a.subscription_id AND x.original_invoice_id = a.invoice_id
                         AND x.txn_status = 'paid' AND (x.status = 'error' OR (x.status = 'processed' AND x.gateway_completion_state <> 0))
                  )
                UNION ALL
                SELECT c.id, 'customer', c.client_id, NULL, c.gateway_id, c.environment, NULL, NULL, NULL, c.customer_id, c.updated_at, c.recovery_notified, c.recovery_notice_at, NULL, NULL,
                       CASE WHEN c.status = 'deletion_pending' THEN 'cleanup' WHEN c.error IS NOT NULL THEN 'customer_mapping' END,
                       CASE WHEN c.error = 'customer_deletion_review' THEN 'cleanup_blocked'
                            WHEN c.error = 'profile_context_changed' THEN 'context_changed' END,
                       c.deletion_due_at
                  FROM molliepayments_customer c
                 WHERE c.status <> 'deleted'";
    }

    public function page(int $page): array
    {
        $query = $this->query();
        $rows = $this->db->fetchAllAssociative(
            "SELECT * FROM ($query) recovery WHERE problem IS NOT NULL ORDER BY updated_at DESC, record_type, id LIMIT 26 OFFSET " . (25 * ($page - 1)),
            ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700)],
        );

        return array_map($this->present(...), $rows);
    }

    public function detail(string $type, string $id): ?array
    {
        $query = $this->query();
        $row = $this->db->fetchAssociative(
            "SELECT * FROM ($query) recovery WHERE record_type = :type AND id = :id AND problem IS NOT NULL",
            ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700), 'type' => $type, 'id' => $id],
        );

        return $row ? $this->present($row) : null;
    }

    public function notify(SubscriptionNotice $notice, \Psr\Log\LoggerInterface $logger): void
    {
        $lock = 'molliepayments-recovery-notice';
        if (!\FOSSBilling\Core\Doctrine\NamedLock::acquire($this->db, $lock, 0)) {
            return;
        }
        try {
            $query = $this->query();
            $transactionMarker = $this->db->getDatabasePlatform()->getConcatExpression("'tx:'", 'transaction_id');
            $rows = $this->db->fetchAllAssociative(
                "SELECT id, record_type, marker FROM (
                    SELECT recovery.*, CASE WHEN problem = 'renewal_settlement' THEN $transactionMarker ELSE problem END AS marker
                      FROM ($query) recovery
                 ) candidates
                  WHERE problem IS NOT NULL AND retry_at IS NULL
                    AND (recovery_notified IS NULL OR recovery_notified <> marker)
                    AND (recovery_notice_at IS NULL OR recovery_notice_at <= :now)
                    AND updated_at <= :quiet
                  ORDER BY COALESCE(recovery_notice_at, updated_at), record_type, id LIMIT 5",
                ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700), 'now' => Timestamps::now(), 'quiet' => Timestamps::now(-300)],
            );
            foreach ($rows as $row) {
                $table = $row['record_type'] === 'payment' ? 'molliepayments_attempt' : 'molliepayments_customer';
                $this->db->update($table, ['recovery_notice_at' => Timestamps::now(300)], ['id' => $row['id']]);
                try {
                    $notice->recovery($row['record_type'], $row['id'], $row['marker']);
                    $this->db->update($table, ['recovery_notified' => $row['marker']], ['id' => $row['id']]);
                } catch (\Throwable) {
                    $logger->warning('MolliePayments recovery notice could not be queued for record {id}.', ['id' => $row['id']]);
                }
            }
        } finally {
            \FOSSBilling\Core\Doctrine\NamedLock::release($this->db, $lock);
        }
    }

    private function present(array $row): array
    {
        foreach (['payment_id' => 'tr_', 'renewal_payment_id' => 'tr_', 'customer_id' => 'cst_', 'mandate_id' => 'mdt_', 'subscription_id' => 'sub_'] as $field => $prefix) {
            if ($row[$field] !== null && !preg_match('/^' . $prefix . '[A-Za-z0-9]{1,251}$/D', $row[$field])) {
                $row[$field] = null;
            }
        }
        unset($row['recovery_notified'], $row['recovery_notice_at']);
        $row['updated_at'] = $row['transaction_id'] === null ? Timestamps::present($row['updated_at']) : $row['updated_at'];
        $row['retry_at'] = Timestamps::present($row['retry_at']);

        return $row;
    }
}

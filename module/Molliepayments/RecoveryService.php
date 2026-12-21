<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments;

use Box\Mod\Molliepayments\Support\Timestamps;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class RecoveryService
{
    public function __construct(private readonly Connection $db)
    {
    }

    private function query(): string
    {
        $base = "SELECT a.id, 'payment' AS record_type, a.client_id, a.invoice_id, a.gateway_id, a.environment,
                        a.payment_id, a.subscription_id, a.mandate_id, NULL AS customer_id, CASE WHEN a.subscription_request IS NULL THEN 0 ELSE 1 END AS has_subscription_request";
        $enrollment = Repository\AttemptRepository::ENROLLMENT;
        $matches = [
            'settlement' => ["a.status = 'paid' AND a.settled_transaction_id IS NULL", "'native_settlement'", 'NULL', '0'],
            'creation' => ['a.active_invoice IS NOT NULL AND a.payment_id IS NULL AND (a.error IS NOT NULL OR a.created_at <= :stale)',
                "CASE WHEN a.error = 'creation_outcome_unknown' THEN 'unknown_write' ELSE 'creation_blocked' END",
                'CASE WHEN a.created_at > :creation_window THEN a.creation_retry_at END', '0'],
            'cancellation' => ["a.error IN ('subscription_cancellation_pending', 'subscription_cancel_expired', 'subscription_cancel_blocked') AND a.subscription_terminated_at IS NULL",
                "CASE WHEN a.error = 'subscription_cancel_expired' THEN 'retry_expired' ELSE COALESCE(a.subscription_failure, 'cancellation_pending') END",
                "CASE WHEN a.error = 'subscription_cancellation_pending' THEN a.subscription_retry_at END", "CASE WHEN a.error = 'subscription_cancellation_pending' THEN 1 ELSE 0 END"],
            'subscription_status' => ["a.error IN ('subscription_status_pending', 'subscription_status_blocked') AND a.subscription_terminated_at IS NULL",
                "COALESCE(a.subscription_failure, 'status_changed')", "CASE WHEN a.error = 'subscription_status_pending' THEN a.subscription_retry_at END", "CASE WHEN a.error = 'subscription_status_pending' THEN 1 ELSE 0 END"],
            'mandate' => ["a.onboarding_status IN ('manual_review', 'mandate_invalid', 'pending_mandate') AND a.settled_transaction_id IS NOT NULL",
                "CASE WHEN a.onboarding_status = 'manual_review' THEN 'mandate_review' WHEN a.onboarding_status = 'mandate_invalid' THEN 'mandate_invalid' ELSE 'awaiting_mandate' END",
                "CASE WHEN a.onboarding_status = 'pending_mandate' THEN a.mandate_retry_at END", "CASE WHEN a.onboarding_status = 'pending_mandate' THEN 1 ELSE 0 END"],
        ];
        $queries = [];
        foreach ($matches as $problem => [$where, $reason, $retry, $scheduled]) {
            $queries[] = "$base, a.updated_at, NULL AS transaction_id, NULL AS renewal_payment_id,
                           '$problem' AS problem, $reason AS reason, $retry AS retry_at, $scheduled AS scheduled
                           FROM molliepayments_attempt a WHERE $where";
        }
        $queries[] = "$base, a.updated_at, NULL, NULL, 'provisioning',
            CASE WHEN a.error = 'subscription_rejected' THEN 'request_rejected'
                 WHEN a.error = 'subscription_recovery_expired' THEN 'retry_expired'
                 ELSE COALESCE(a.subscription_failure, CASE WHEN a.subscription_request IS NULL THEN 'awaiting_prerequisites' ELSE 'unknown_write' END) END,
            CASE WHEN a.error IS NULL OR a.error = 'subscription_activation_pending' THEN a.subscription_retry_at END,
            CASE WHEN a.error IS NULL OR a.error = 'subscription_activation_pending' THEN 1 ELSE 0 END
            FROM molliepayments_attempt a
            LEFT JOIN subscription s ON s.sid = a.subscription_id AND s.pay_gateway_id = a.gateway_id AND s.rel_type = 'invoice' AND s.rel_id = a.invoice_id
            WHERE a.subscription_terminated_at IS NULL AND a.settled_transaction_id IS NOT NULL
              AND (a.error IS NULL OR a.error NOT IN ('subscription_cancellation_pending', 'subscription_cancel_expired', 'subscription_cancel_blocked', 'subscription_status_pending', 'subscription_status_blocked'))
              AND (a.error IN ('subscription_rejected', 'subscription_recovery_expired', 'subscription_recovery_blocked')
                   OR (s.id IS NULL AND (a.subscription_request IS NOT NULL OR $enrollment)))";
        if (method_exists(\Box\Mod\Invoice\Entity\Transaction::class, 'getOriginalInvoiceId')
            && method_exists(\Box\Mod\Invoice\Entity\Transaction::class, 'getGatewayCompletionState')) {
            $transaction = $this->db->quoteSingleIdentifier('transaction');
            $queries[] = "$base, COALESCE(t.updated_at, a.updated_at), t.id, t.txn_id, 'renewal_settlement', 'native_renewal', NULL, 0
                FROM molliepayments_attempt a JOIN $transaction t
                  ON t.gateway_id = a.gateway_id AND t.s_id = a.subscription_id AND t.original_invoice_id = a.invoice_id
                WHERE t.txn_status = 'paid' AND (t.status = 'error' OR (t.status = 'processed' AND t.gateway_completion_state <> 0))";
        }
        $queries[] = "SELECT c.id, 'customer', c.client_id, NULL, c.gateway_id, c.environment, NULL, NULL, NULL, c.customer_id, 0, c.updated_at, NULL, NULL,
                       CASE WHEN c.status = 'deletion_pending' THEN 'cleanup' ELSE 'customer_mapping' END,
                       CASE WHEN c.error = 'customer_deletion_review' THEN 'cleanup_blocked'
                            WHEN c.error = 'profile_context_changed' THEN 'context_changed' ELSE 'customer_context_review' END,
                       c.deletion_due_at, 0
                  FROM molliepayments_customer c
                 WHERE c.status <> 'deleted' AND (c.status = 'deletion_pending' OR c.error IS NOT NULL)";

        return implode(' UNION ALL ', $queries);
    }

    public function page(int $page): array
    {
        $query = $this->query();
        $rows = $this->db->fetchAllAssociative(
            "SELECT * FROM ($query) recovery WHERE problem IS NOT NULL ORDER BY updated_at DESC, record_type, id, problem, transaction_id LIMIT 26 OFFSET " . (25 * ($page - 1)),
            ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700)],
        );

        return array_map($this->present(...), $rows);
    }

    public function detail(string $type, string $id, ?string $problem = null, ?int $transactionId = null): ?array
    {
        $query = $this->query();
        $filter = '';
        $params = ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700), 'type' => $type, 'id' => $id];
        if ($problem !== null) {
            $filter .= ' AND problem = :problem';
            $params['problem'] = $problem;
        }
        if ($transactionId !== null) {
            $filter .= ' AND transaction_id = :transaction';
            $params['transaction'] = $transactionId;
        }
        $row = $this->db->fetchAssociative(
            "SELECT * FROM ($query) recovery WHERE record_type = :type AND id = :id $filter ORDER BY problem, transaction_id DESC LIMIT 1",
            $params,
        );

        return $row ? $this->present($row) : null;
    }

    public static function resolve(Connection $db, string $type, string $id, string ...$problems): void
    {
        $db->executeStatement(
            'UPDATE molliepayments_subscription_discrepancy SET recovery_incident = NULL WHERE recovery_incident IN (?)',
            [array_map(static fn (string $problem): string => "$type:$id:$problem:0", $problems)],
            [ArrayParameterType::STRING],
        );
    }

    public function notify(SubscriptionNotice $notice, \Psr\Log\LoggerInterface $logger): void
    {
        $lock = 'molliepayments-recovery-notice';
        if (!\FOSSBilling\Core\Doctrine\NamedLock::acquire($this->db, $lock, 0)) {
            return;
        }
        try {
            $query = $this->query();
            $key = $this->db->getDatabasePlatform()->getConcatExpression('record_type', "':'", 'id', "':'", 'problem', "':'", 'COALESCE(transaction_id, 0)');
            $active = "SELECT recovery.*, $key AS incident_key FROM ($query) recovery";
            $params = ['stale' => Timestamps::now(-2700), 'creation_window' => Timestamps::now(-2700)];
            $table = 'molliepayments_subscription_discrepancy';
            $this->db->executeStatement(
                "UPDATE $table SET recovery_incident = NULL WHERE recovery_incident IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM ($active) active WHERE active.incident_key = $table.recovery_incident)",
                $params,
            );
            $rows = $this->db->fetchAllAssociative(
                "SELECT active.*, n.fingerprint FROM ($active) active
                  LEFT JOIN $table n ON n.recovery_incident = active.incident_key
                 WHERE active.retry_at IS NULL AND active.scheduled = 0
                   AND n.recovery_notified_at IS NULL AND (n.recovery_retry_at IS NULL OR n.recovery_retry_at <= :now)
                   AND active.updated_at <= :quiet
                 ORDER BY COALESCE(n.recovery_retry_at, active.updated_at), active.incident_key LIMIT 5",
                $params + ['now' => Timestamps::now(), 'quiet' => Timestamps::now(-300)],
            );
            foreach ($rows as $row) {
                $fingerprint = $row['fingerprint'] ?? bin2hex(random_bytes(32));
                $next = ['recovery_retry_at' => Timestamps::now(300)];
                if ($row['fingerprint'] === null) {
                    $this->db->insert($table, $next + ['fingerprint' => $fingerprint, 'recovery_incident' => $row['incident_key']]);
                } else {
                    $this->db->update($table, $next, ['fingerprint' => $fingerprint]);
                }
                try {
                    $notice->recovery($this->present($row), $fingerprint);
                    $this->db->update($table, ['recovery_notified_at' => Timestamps::now()], ['fingerprint' => $fingerprint]);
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
        $row['reason_text'] = match ($row['reason']) {
            'native_settlement', 'native_renewal' => 'Mollie verified the payment. Native settlement or receipt completion still needs review.',
            'unknown_write' => 'Mollie may have accepted the original request.',
            'creation_blocked' => 'The original creation request requires reconciliation before checkout can continue.',
            'request_rejected', 'provider_rejected' => 'Mollie rejected the saved request.',
            'retry_expired' => 'The automatic recovery window has expired.',
            'missing_invoice' => 'The original invoice is missing or is no longer paid.',
            'missing_order' => 'The order linked to the paid invoice could not be found.',
            'order_activation' => 'The order is awaiting native activation.',
            'order_inactive' => 'The order is canceled or its native activation failed.',
            'consent_conflict' => 'The current invoice, order or amount conflicts with the saved consent.',
            'collection_date' => 'The first collection date is missing or has elapsed.',
            'gateway_disabled' => 'The saved gateway currently disallows subscription enrollment.',
            'provider_context_conflict', 'context_changed' => 'The saved gateway credentials or provider profile require review.',
            'integrity_check_failed' => 'The saved authorization or provider response did not pass verification.',
            'mandate_invalid', 'mandate_review' => 'The mandate is invalid or could not be verified against the saved authorization.',
            'cleanup_blocked' => 'Customer deletion reached its recovery limit or the provider context needs review.',
            'cancellation_pending' => 'Mollie cancellation has not been confirmed.',
            'status_changed' => 'The authenticated Mollie schedule requires a status review.',
            'awaiting_mandate' => 'Mandate verification is pending.',
            'awaiting_prerequisites' => 'Provisioning is waiting for its native order and mandate prerequisites.',
            default => 'The saved provider context requires review.',
        };
        $row['next_action'] = match ($row['problem']) {
            'creation', 'settlement' => 'Find the original Mollie payment and reconcile it through the host CLI.',
            'renewal_settlement' => 'Review the native transaction and resolve its settlement error before using Process.',
            'mandate' => 'Review the original payment and the saved customer mandate.',
            'cancellation' => 'Verify the Mollie status and retry cancellation from the matching native subscription.',
            'cleanup' => 'Verify native client removal and retry cleanup for the saved mapping through the host CLI.',
            'customer_mapping' => 'Verify the original Mollie customer in the saved profile and reconcile its mapping.',
            default => 'Review the saved order, invoice, authorization and gateway. Reconcile any existing Mollie subscription before authorizing a replacement.',
        };
        unset($row['incident_key'], $row['fingerprint']);
        $row['updated_at'] = $row['transaction_id'] === null ? Timestamps::present($row['updated_at']) : $row['updated_at'];
        $row['retry_at'] = Timestamps::present($row['retry_at']);

        return $row;
    }
}

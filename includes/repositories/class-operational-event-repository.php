<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-database-lock-guard.php';

class Kiwi_Operational_Event_Repository
{
    private const LIFECYCLE_LOCK_TIMEOUT_SECONDS = 5;

    public function get_table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'kiwi_operational_events';
    }

    public function create_table(): void
    {
        global $wpdb;

        $table_name = $this->get_table_name();
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            occurred_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            area VARCHAR(64) NOT NULL,
            severity VARCHAR(20) NOT NULL,
            event_type VARCHAR(100) NOT NULL,
            lifecycle_action VARCHAR(20) NOT NULL,
            idempotency_key VARCHAR(191) NULL,
            correlation_key VARCHAR(191) NOT NULL,
            reference_type VARCHAR(64) NOT NULL DEFAULT '',
            reference_id VARCHAR(191) NOT NULL DEFAULT '',
            message VARCHAR(500) NOT NULL,
            raw_error_text TEXT NULL,
            context_json LONGTEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY correlation_id (correlation_key, id),
            KEY occurred_id (occurred_at, id),
            KEY created_id (created_at, id),
            KEY area_severity_occurred_id (area, severity, occurred_at, id),
            KEY event_type_occurred_id (event_type, occurred_at, id),
            KEY reference_id (reference_type, reference_id, id)
        ) {$charset_collate};";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta($sql);
    }

    private function insert_row(array $event): array
    {
        $row = [];
        foreach ([
            'occurred_at',
            'created_at',
            'area',
            'severity',
            'event_type',
            'lifecycle_action',
            'idempotency_key',
            'correlation_key',
            'reference_type',
            'reference_id',
            'message',
            'raw_error_text',
            'context_json',
        ] as $field) {
            if (array_key_exists($field, $event)) {
                $row[$field] = $event[$field];
            }
        }

        return $row;
    }

    public function insert_event(array $event): int
    {
        global $wpdb;
        $row = $this->insert_row($event);

        $result = $wpdb->insert(
            $this->get_table_name(),
            $row,
            array_fill(0, count($row), '%s')
        );

        if ($result !== false) {
            return (int) ($wpdb->insert_id ?? 0);
        }

        $idempotency_key = (string) ($row['idempotency_key'] ?? '');
        if ($idempotency_key === '') {
            return 0;
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$this->get_table_name()} WHERE idempotency_key = %s LIMIT 1",
                $idempotency_key
            )
        );
    }

    /** Atomic guard also covers wpdb reconnecting while executing this INSERT. */
    public function insert_event_if_lock_owned(array $event, Kiwi_Database_Lock_Guard $guard): int
    {
        global $wpdb;
        $row = $this->insert_row($event);
        if ($row === []) { return 0; }
        $values = []; $arguments = [];
        foreach ($row as $value) {
            $values[] = $value === null ? 'NULL' : '%s';
            if ($value !== null) { $arguments[] = (string) $value; }
        }
        $arguments[] = $guard->name();
        $arguments[] = $guard->connection_id();
        $sql = 'INSERT INTO ' . $this->get_table_name() . ' (' . implode(', ', array_keys($row)) . ')'
            . ' SELECT ' . implode(', ', $values)
            . ' WHERE IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d';
        $result = $wpdb->query($wpdb->prepare($sql, ...$arguments));
        if ($result === 1) { return (int) ($wpdb->insert_id ?? 0); }
        if ($result !== false || empty($row['idempotency_key'])) { return 0; }
        // A duplicate may confirm its original row only while this connection still owns the guard.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . $this->get_table_name()
            . ' WHERE idempotency_key = %s AND IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d LIMIT 1',
            $row['idempotency_key'], $guard->name(), $guard->connection_id()));
    }

    public function insert_event_if_correlation_open(array $event): int
    {
        global $wpdb;

        $correlation_key = (string) ($event['correlation_key'] ?? '');
        if ($correlation_key === '') {
            return 0;
        }

        $sql = "INSERT INTO {$this->get_table_name()} (
                    occurred_at, created_at, area, severity, event_type, lifecycle_action,
                    idempotency_key, correlation_key, reference_type, reference_id,
                    message, raw_error_text, context_json
                )
                SELECT %s, %s, %s, %s, %s, %s, NULLIF(%s, ''), %s, %s, %s, %s,
                       NULLIF(%s, ''), NULLIF(%s, '')
                FROM DUAL
                WHERE NOT EXISTS (
                    SELECT 1
                    FROM {$this->get_table_name()} duplicate
                    WHERE duplicate.idempotency_key = %s
                )
                  AND EXISTS (
                    SELECT 1
                    FROM {$this->get_table_name()} latest
                    WHERE latest.correlation_key = %s
                      AND latest.lifecycle_action IN ('raised', 'repeated')
                      AND NOT EXISTS (
                          SELECT 1
                          FROM {$this->get_table_name()} newer
                          WHERE newer.correlation_key = latest.correlation_key
                            AND (
                                newer.occurred_at > latest.occurred_at
                                OR (newer.occurred_at = latest.occurred_at AND newer.id > latest.id)
                            )
                      )
                    LIMIT 1
                )";
        $result = $wpdb->query($wpdb->prepare(
            $sql,
            (string) ($event['occurred_at'] ?? ''),
            (string) ($event['created_at'] ?? ''),
            (string) ($event['area'] ?? ''),
            (string) ($event['severity'] ?? ''),
            (string) ($event['event_type'] ?? ''),
            (string) ($event['lifecycle_action'] ?? ''),
            (string) ($event['idempotency_key'] ?? ''),
            $correlation_key,
            (string) ($event['reference_type'] ?? ''),
            (string) ($event['reference_id'] ?? ''),
            (string) ($event['message'] ?? ''),
            (string) ($event['raw_error_text'] ?? ''),
            (string) ($event['context_json'] ?? ''),
            (string) ($event['idempotency_key'] ?? ''),
            $correlation_key
        ));
        if ($result === false) {
            throw new RuntimeException('Conditional operational event insert failed.');
        }

        return (int) $result;
    }

    public function with_correlation_lifecycle_lock(string $correlation_key, callable $callback)
    {
        global $wpdb;

        $correlation_key = trim($correlation_key);
        if ($correlation_key === '') {
            throw new InvalidArgumentException('Operational event correlation key is required.');
        }

        $lock_name = 'kiwi_oe_lifecycle_' . hash('sha1', $correlation_key);
        $acquired = $wpdb->get_var($wpdb->prepare(
            'SELECT GET_LOCK(%s, %d)',
            $lock_name,
            self::LIFECYCLE_LOCK_TIMEOUT_SECONDS
        ));
        if ((string) $acquired !== '1') {
            throw new RuntimeException('Operational event lifecycle lock acquisition failed.');
        }

        $result = null;
        $callback_error = null;
        try {
            $result = $callback();
        } catch (Throwable $error) {
            $callback_error = $error;
        }

        $released = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        if ($callback_error instanceof Throwable) {
            throw $callback_error;
        }
        if ((string) $released !== '1') {
            throw new RuntimeException('Operational event lifecycle lock release failed.');
        }

        return $result;
    }

    public function find_by_idempotency_key(string $idempotency_key): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->get_table_name()} WHERE idempotency_key = %s LIMIT 1",
            $idempotency_key
        ), ARRAY_A);
        if (trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Operational event idempotency lookup failed.');
        }
        return is_array($row) ? $row : null;
    }

    public function has_legacy_failure_observed_between(
        string $correlation_key,
        string $reference_id,
        string $reason_code,
        DateTimeImmutable $start,
        DateTimeImmutable $end
    ): bool {
        global $wpdb;

        // Bound by the stored event time, then require that the original observation belongs to the same window.
        $context = "IF(JSON_VALID(context_json), context_json, '{}')";
        $operation_order = "JSON_UNQUOTE(JSON_EXTRACT($context, '$.operation_order'))";
        $present = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->get_table_name()}
             WHERE correlation_key = %s AND reference_id = %s
              AND lifecycle_action IN ('raised', 'repeated') AND idempotency_key REGEXP %s
              AND occurred_at >= %s AND occurred_at < %s
              AND JSON_UNQUOTE(JSON_EXTRACT($context, '$.reason_code')) = %s
              AND $operation_order REGEXP '^[0-9]{1,20}$'
              AND CAST($operation_order AS UNSIGNED) >= %d AND CAST($operation_order AS UNSIGNED) < %d
             LIMIT 1",
            $correlation_key,
            $reference_id,
            '^' . preg_quote($correlation_key) . '_[a-f0-9]{64}$',
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            $reason_code,
            (int) $start->format('Uu'),
            (int) $end->format('Uu')
        ));
        if (trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Operational event time-window lookup failed.');
        }
        return (int) $present > 0;
    }

    public function find_latest_by_correlation_key(string $correlation_key): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->get_table_name()}
                 WHERE correlation_key = %s
                 ORDER BY occurred_at DESC, id DESC
                 LIMIT 1",
                $correlation_key
            ),
            ARRAY_A
        );

        if (trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Operational event correlation lookup failed.');
        }

        return is_array($row) ? $row : null;
    }

    public function get_recent(array $filters = [], int $limit = 100): array
    {
        global $wpdb;

        $clauses = [];
        $args = [];
        $filter_columns = [
            'area' => 'area',
            'severity' => 'severity',
            'event_type' => 'event_type',
            'lifecycle_action' => 'lifecycle_action',
            'correlation_key' => 'correlation_key',
            'reference_type' => 'reference_type',
            'reference_id' => 'reference_id',
        ];

        foreach ($filter_columns as $filter => $column) {
            $value = trim((string) ($filters[$filter] ?? ''));
            if ($value === '') {
                continue;
            }
            $clauses[] = "{$column} = %s";
            $args[] = $value;
        }

        $where = empty($clauses) ? '' : ' WHERE ' . implode(' AND ', $clauses);
        $args[] = min(500, max(1, $limit));
        $sql = "SELECT * FROM {$this->get_table_name()}{$where}
                ORDER BY occurred_at DESC, id DESC
                LIMIT %d";

        return (array) $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
    }

    public function get_open_incidents(array $filters = [], int $limit = 100): array
    {
        global $wpdb;

        $clauses = ["latest.lifecycle_action IN ('raised', 'repeated')"];
        $args = [];

        foreach (['area', 'severity', 'event_type', 'reference_type', 'reference_id'] as $column) {
            $value = trim((string) ($filters[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            $clauses[] = "latest.{$column} = %s";
            $args[] = $value;
        }

        $order = 'latest.occurred_at DESC, latest.id DESC';
        if (isset($filters['after_id'])) {
            $clauses[] = 'latest.id > %d';
            $args[] = max(0, (int) $filters['after_id']);
            $order = 'latest.id ASC';
        }
        $args[] = min(500, max(1, $limit));
        $clauses[] = "NOT EXISTS (
            SELECT 1
            FROM {$this->get_table_name()} newer
            WHERE newer.correlation_key = latest.correlation_key
              AND (
                  newer.occurred_at > latest.occurred_at
                  OR (newer.occurred_at = latest.occurred_at AND newer.id > latest.id)
              )
        )";
        $sql = "SELECT latest.*
                FROM {$this->get_table_name()} latest
                WHERE " . implode(' AND ', $clauses) . "
                ORDER BY {$order}
                LIMIT %d";

        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
        if (!is_array($rows) || trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Operational incident lookup failed.');
        }

        return $rows;
    }

    public function delete_created_before(string $cutoff, int $limit): int
    {
        global $wpdb;

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->get_table_name()}
                 WHERE created_at < %s
                 ORDER BY created_at ASC, id ASC
                 LIMIT %d",
                $cutoff,
                max(1, $limit)
            )
        );

        if ($deleted === false) {
            throw new RuntimeException('Operational event cleanup query failed.');
        }

        return (int) $deleted;
    }
}

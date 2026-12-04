<?php

if (!defined('ABSPATH')) {
    exit;
}

class Kiwi_Retention_Cleanup_Run_Repository
{
    private const CHECKPOINT_COLUMNS = ['worker_runs', 'gate_results_json', 'archive_last_primary_key',
        'delete_last_primary_key', 'archived_rows', 'deleted_rows', 'archive_db_path', 'archive_batch_id'];

    /** Normalize fetched SQL values, preserving stored NULLs in checkpoint guards. */
    public function checkpoint_for_stored_run(array $run): array
    {
        $normalized = $this->normalize_row($run);
        $checkpoint = [];
        foreach (self::CHECKPOINT_COLUMNS as $column) {
            if (array_key_exists($column, $run)) { $checkpoint[$column] = $run[$column] === null ? null : $normalized[$column]; }
        }
        return $checkpoint;
    }

    /** The guards this update wrote, without adopting another worker's readback. */
    public function checkpoint_after_update(array $data, array $previous): array
    {
        return $this->checkpoint_for_stored_run(array_replace($previous, $this->normalize_row($data)));
    }

    public function get_table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'kiwi_retention_cleanup_runs';
    }

    public function create_table(): void
    {
        global $wpdb;

        $table_name = $this->get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id VARCHAR(100) NOT NULL DEFAULT '',
            source_key VARCHAR(100) NOT NULL DEFAULT '',
            source_table VARCHAR(191) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'skipped',
            triggered_by VARCHAR(30) NOT NULL DEFAULT 'cron',
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            dry_run TINYINT(1) NOT NULL DEFAULT 1,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            retention_days_effective INT UNSIGNED NOT NULL DEFAULT 0,
            cutoff_column VARCHAR(64) NOT NULL DEFAULT '',
            cutoff_value DATETIME NULL,
            eligible_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            archived_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            archive_inserted_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            archive_duplicate_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            deleted_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            delete_batches INT UNSIGNED NOT NULL DEFAULT 0,
            gate_status VARCHAR(20) NOT NULL DEFAULT 'skipped',
            gate_results_json LONGTEXT NULL,
            worker_phase VARCHAR(30) NOT NULL DEFAULT '',
            target_max_primary_key BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            archive_last_primary_key BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            delete_last_primary_key BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            worker_runs INT UNSIGNED NOT NULL DEFAULT 0,
            worker_last_started_at DATETIME NULL,
            worker_last_finished_at DATETIME NULL,
            archive_batch_id VARCHAR(100) NOT NULL DEFAULT '',
            archive_db_path TEXT NULL,
            archive_integrity_check VARCHAR(100) NOT NULL DEFAULT '',
            error_code VARCHAR(100) NOT NULL DEFAULT '',
            error_message TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY run_id (run_id),
            KEY source_key_started (source_key, started_at),
            KEY status_started (status, started_at),
            KEY source_status_started (source_key, status, started_at),
            KEY archive_batch_id (archive_batch_id)
        ) {$charset_collate};";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta($sql);
    }

    public function create_run(array $data): int
    {
        global $wpdb;

        $row = $this->new_run_row($data);
        $result = $wpdb->insert(
            $this->get_table_name(),
            $row,
            $this->formats_for(array_keys($row))
        );

        if ($result === false) {
            return 0;
        }

        return (int) ($wpdb->insert_id ?? 0);
    }

    /** Engagement starts serialize independently of the advisory transient. */
    public function acquire_source_creation_lock(string $source_key): ?string
    {
        global $wpdb;
        $name = $this->source_creation_lock_name($source_key);
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
        if (trim((string) ($wpdb->last_error ?? '')) !== '' || $acquired === null) {
            throw new RuntimeException('source_creation_lock_failed');
        }
        return (int) $acquired === 1 ? $name : null;
    }

    public function release_source_creation_lock(string $name): void
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    /** Verify the specific source lock on this connection before publishing an external change. */
    public function owns_source_creation_lock(string $source_key, string $name): bool
    {
        global $wpdb;
        if ($name !== $this->source_creation_lock_name($source_key)) { return false; }
        $owned = $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $name));
        return (string) ($wpdb->last_error ?? '') === '' && (int) $owned === 1;
    }

    /** A reconnect must not insert after losing the connection-owned lock. */
    public function create_run_with_source_lock(array $data, string $name): int
    {
        global $wpdb;
        if ($name !== $this->source_creation_lock_name((string) ($data['source_key'] ?? ''))) {
            return 0;
        }
        $row = $this->new_run_row($data);
        $values = [];
        $args = [];
        foreach ($row as $column => $value) {
            $values[] = $value === null ? 'NULL' : $this->formats_for([$column])[0];
            if ($value !== null) { $args[] = $value; }
        }
        $args[] = $name;
        $wpdb->insert_id = 0;
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $this->get_table_name() . ' (`' . implode('`,`', array_keys($row)) . '`)
             SELECT ' . implode(',', $values) . ' WHERE IS_USED_LOCK(%s)=CONNECTION_ID()',
            ...$args
        ));
        return $result === 1 && trim((string) ($wpdb->last_error ?? '')) === ''
            ? max(0, (int) ($wpdb->insert_id ?? 0)) : 0;
    }

    private function source_creation_lock_name(string $source_key): string
    {
        global $wpdb;
        $database = $wpdb->get_var('SELECT DATABASE()');
        if (!is_string($database) || $database === '' || trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('source_creation_lock_database_failed');
        }
        return 'kiwi-retention-' . substr(hash('sha256', $database . "\0" . $this->get_table_name() . "\0" . $source_key), 0, 48);
    }

    private function new_run_row(array $data): array
    {

        $now = $this->current_time_mysql();
        return $this->normalize_row(array_merge([
            'status' => 'skipped',
            'triggered_by' => 'cron',
            'enabled' => 0,
            'dry_run' => 1,
            'started_at' => $now,
            'finished_at' => null,
            'eligible_rows' => 0,
            'archived_rows' => 0,
            'archive_inserted_rows' => 0,
            'archive_duplicate_rows' => 0,
            'deleted_rows' => 0,
            'delete_batches' => 0,
            'gate_status' => 'skipped',
            'created_at' => $now,
            'updated_at' => $now,
        ], $data));

    }

    public function update_run(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }

        global $wpdb;

        $row = $this->normalize_row(array_merge($data, [
            'updated_at' => $this->current_time_mysql(),
        ]));

        if (empty($row)) {
            return true;
        }

        $result = $wpdb->update(
            $this->get_table_name(),
            $row,
            ['id' => $id, 'finished_at' => null],
            $this->formats_for(array_keys($row)),
            ['%d', '%s']
        );

        if ($result === false) {
            return false;
        }
        if ((int) $result > 0) {
            return true;
        }

        $current = $this->find_run_by_id($id);

        return is_array($current) && ($current['finished_at'] ?? null) === null;
    }

    /** Atomic engagement checkpoints without changing the shared source flow. */
    public function update_run_checkpoint(int $id, array $data, array $expected): bool
    {
        return $this->write_checkpoint($id, $data, $expected, null);
    }

    /** A reconnect must not acknowledge a delete after its transaction rolled back. */
    public function update_run_transaction_checkpoint(int $id, array $data, array $expected, int $connection_id): bool
    {
        return $connection_id > 0 && $this->write_checkpoint($id, $data, $expected, $connection_id);
    }

    private function write_checkpoint(int $id, array $data, array $expected, ?int $connection_id): bool
    {
        if ($id <= 0) { return false; }
        global $wpdb;
        $row = $this->normalize_row(array_merge($data, ['updated_at' => $this->current_time_mysql()]));
        $raw_expected = $expected;
        $expected = $this->normalize_row($expected);
        $guards = self::CHECKPOINT_COLUMNS;
        $set = [];
        $args = [];
        foreach ($row as $column => $value) {
            $set[] = '`' . $column . '`=' . ($value === null ? 'NULL' : $this->formats_for([$column])[0]);
            if ($value !== null) { $args[] = $value; }
        }
        $where = ['id=%d', 'finished_at IS NULL'];
        $args[] = $id;
        if ($connection_id !== null) {
            $where[] = '@@session.in_transaction=1 AND CONNECTION_ID()=%d';
            $args[] = $connection_id;
        }
        foreach ($guards as $column) {
            if (!array_key_exists($column, $expected)) { return false; }
            if ($raw_expected[$column] === null) {
                $expected[$column] = null;
                $where[] = '`' . $column . '` IS NULL';
                continue;
            }
            $format = $this->formats_for([$column])[0];
            $where[] = $format === '%d' ? '`' . $column . '` <=> %d'
                : 'BINARY `' . $column . '` <=> BINARY %s';
            $args[] = $expected[$column];
        }
        $result = $wpdb->query($wpdb->prepare('UPDATE ' . $this->get_table_name()
            . ' SET ' . implode(',', $set) . ' WHERE ' . implode(' AND ', $where), ...$args));
        if ($result === false) { return false; }
        if ((int) $result === 1) { return true; }
        if ($connection_id !== null && (int) $wpdb->get_var(
            'SELECT IF(@@session.in_transaction=1,CONNECTION_ID(),0)') !== $connection_id) {
            return false;
        }
        // MySQL returns zero for an identical write. Accept only that exact
        // no-op, never a checkpoint advanced by a different invocation.
        $current = $this->find_run_by_id($id);
        if (!is_array($current) || ($current['finished_at'] ?? null) !== null) { return false; }
        $raw_current = $current;
        $current = $this->normalize_row($current);
        foreach ($guards as $column) {
            $value = $raw_current[$column] === null ? null : $current[$column];
            if ($value !== $expected[$column]) { return false; }
        }
        foreach ($row as $column => $value) { if ($current[$column] !== $value) { return false; } }
        return true;
    }

    public function find_run_by_id(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT *
                 FROM {$this->get_table_name()}
                 WHERE id = %d
                 LIMIT 1",
                $id
            ),
            ARRAY_A
        );
        if (trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Retention cleanup run lookup failed.');
        }

        return is_array($row) ? $row : null;
    }

    public function find_open_run_for_source(string $source_key): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT *
                 FROM {$this->get_table_name()}
                 WHERE source_key = %s
                   AND status IN ('pending', 'running', 'partial', 'blocked')
                   AND finished_at IS NULL
                 ORDER BY started_at ASC, id ASC
                 LIMIT 1",
                $source_key
            ),
            ARRAY_A
        );
        if (trim((string) ($wpdb->last_error ?? '')) !== '') {
            throw new RuntimeException('Retention cleanup open-run lookup failed.');
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Returns null on lookup failure, an empty array when no run is open or
     * receipt-blocked, or the oldest such run's frozen archive state.
     */
    public function find_open_archive_state(): ?array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT archive_db_path,
                    archived_rows,
                    deleted_rows,
                    archive_last_primary_key,
                    delete_last_primary_key
             FROM {$this->get_table_name()}
             WHERE status IN ('pending', 'running', 'partial', 'blocked')
               AND finished_at IS NULL
               AND archive_db_path IS NOT NULL
               AND archive_db_path <> ''
             ORDER BY started_at ASC, id ASC
             LIMIT 1",
            ARRAY_A
        );
        if (!is_array($rows) || trim((string) ($wpdb->last_error ?? '')) !== '') {
            return null;
        }
        if (empty($rows)) {
            return [];
        }

        return [
            'archive_db_path' => trim((string) ($rows[0]['archive_db_path'] ?? '')),
            'archived_rows' => max(0, (int) ($rows[0]['archived_rows'] ?? 0)),
            'deleted_rows' => max(0, (int) ($rows[0]['deleted_rows'] ?? 0)),
            'archive_last_primary_key' => max(0, (int) ($rows[0]['archive_last_primary_key'] ?? 0)),
            'delete_last_primary_key' => max(0, (int) ($rows[0]['delete_last_primary_key'] ?? 0)),
        ];
    }

    /**
     * Marks unfinished runs as failed when their audit heartbeat has stopped.
     *
     * Returns the rows that this call actually transitioned, or null when the
     * audit read/update could not be executed.
     */
    public function mark_stale_unfinished_runs(string $source_key, int $stale_after_minutes = 30): ?array
    {
        global $wpdb;

        $stale_after_minutes = max(1, $stale_after_minutes);
        $now = $this->current_time_mysql();
        $resumable_worker_phases = [
            'sms_statistics',
            'sms_recheck',
            'sms_remeasure',
            'sms_correction',
            'sms_archive',
            'engagement_preparing',
            'engagement_archive',
            'engagement_after',
            'active_run_rescheduled',
            'archive_pending',
            'archive_running',
            'archive_corruption_blocked',
            'receipt_repair_running',
            'receipt_verified',
            'delete_running',
            'archive_partial',
            'snapshot_after_running',
            'finalizing',
            'lock_skipped',
        ];
        $resumable_placeholders = implode(', ', array_fill(0, count($resumable_worker_phases), '%s'));
        $candidates = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, run_id, source_key, worker_phase, updated_at
                 FROM {$this->get_table_name()}
                 WHERE source_key = %s
                   AND finished_at IS NULL
                   AND status IN ('skipped', 'running')
                   AND (
                       status = 'skipped'
                       OR worker_phase NOT IN ({$resumable_placeholders})
                   )
                   AND updated_at < DATE_SUB(%s, INTERVAL {$stale_after_minutes} MINUTE)",
                ...array_merge(
                    [$source_key],
                    $resumable_worker_phases,
                    [$now]
                )
            ),
            ARRAY_A
        );

        if (!is_array($candidates)) {
            return null;
        }

        $marked = [];
        foreach ($candidates as $candidate) {
            $id = (int) ($candidate['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $result = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$this->get_table_name()}
                     SET status = 'failed',
                         worker_phase = CASE
                             WHEN worker_phase IS NULL OR worker_phase = '' THEN 'stale_unknown'
                             ELSE worker_phase
                         END,
                         error_code = 'cron_timeout_suspected',
                         error_message = 'Retention cleanup run was marked failed because its heartbeat became stale.',
                         finished_at = %s,
                         updated_at = %s
                     WHERE id = %d
                       AND source_key = %s
                       AND finished_at IS NULL
                       AND status IN ('skipped', 'running')
                       AND (
                           status = 'skipped'
                           OR worker_phase NOT IN ({$resumable_placeholders})
                       )
                       AND updated_at < DATE_SUB(%s, INTERVAL {$stale_after_minutes} MINUTE)",
                    ...array_merge(
                        [$now, $now, $id, $source_key],
                        $resumable_worker_phases,
                        [$now]
                    )
                )
            );

            if ($result === false) {
                return null;
            }

            if ((int) $result === 1) {
                $candidate['worker_phase'] = (string) ($candidate['worker_phase'] ?? '') !== ''
                    ? (string) $candidate['worker_phase']
                    : 'stale_unknown';
                $candidate['error_code'] = 'cron_timeout_suspected';
                $candidate['finished_at'] = $now;
                $marked[] = $candidate;
            }
        }

        return $marked;
    }

    public function terminalize_open_run_for_manual_replacement(
        string $old_archive_db_path,
        string $replacement_archive_db_path
    ): bool {
        $old_archive = Kiwi_Retention_Archive_Name::normalize(basename($old_archive_db_path));
        $replacement_archive = Kiwi_Retention_Archive_Name::normalize(
            basename($replacement_archive_db_path)
        );
        if ($old_archive === ''
            || $replacement_archive === ''
            || $old_archive === $replacement_archive
        ) {
            return false;
        }

        global $wpdb;

        $table_name = $this->get_table_name();
        $now = $this->current_time_mysql();
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }

        try {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id
                     FROM {$table_name}
                     WHERE archive_db_path = %s
                       AND status IN ('pending', 'running', 'partial', 'blocked')
                       AND finished_at IS NULL
                     ORDER BY id ASC
                     FOR UPDATE",
                    $old_archive_db_path
                ),
                ARRAY_A
            );
            if (!is_array($rows) || trim((string) ($wpdb->last_error ?? '')) !== '') {
                throw new RuntimeException('Manual replacement run lookup failed.');
            }

            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0) {
                    throw new RuntimeException('Manual replacement run identity is invalid.');
                }
                $updated = $wpdb->update(
                    $table_name,
                    $this->normalize_row([
                        'status' => 'failed',
                        'worker_phase' => 'manual_replacement_verified',
                        'archive_integrity_check' => 'replacement_integrity_verified',
                        'error_code' => 'archive_manually_replaced',
                        'error_message' => 'Archive ' . $old_archive
                            . ' was replaced manually by fully verified archive '
                            . $replacement_archive . '.',
                        'finished_at' => $now,
                        'worker_last_finished_at' => $now,
                        'updated_at' => $now,
                    ]),
                    ['id' => $id],
                    null,
                    ['%d']
                );
                if ($updated === false) {
                    throw new RuntimeException('Manual replacement run update failed.');
                }
            }

            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Manual replacement run transition could not be committed.');
            }

            return true;
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');

            return false;
        }
    }

    private function normalize_row(array $data): array
    {
        $allowed = [
            'run_id' => 'string',
            'source_key' => 'string',
            'source_table' => 'string',
            'status' => 'string',
            'triggered_by' => 'string',
            'enabled' => 'bool',
            'dry_run' => 'bool',
            'started_at' => 'datetime',
            'finished_at' => 'datetime_nullable',
            'retention_days_effective' => 'int',
            'cutoff_column' => 'string',
            'cutoff_value' => 'datetime_nullable',
            'eligible_rows' => 'int',
            'archived_rows' => 'int',
            'archive_inserted_rows' => 'int',
            'archive_duplicate_rows' => 'int',
            'deleted_rows' => 'int',
            'delete_batches' => 'int',
            'gate_status' => 'string',
            'gate_results_json' => 'json_text',
            'worker_phase' => 'string',
            'target_max_primary_key' => 'int',
            'archive_last_primary_key' => 'int',
            'delete_last_primary_key' => 'int',
            'worker_runs' => 'int',
            'worker_last_started_at' => 'datetime_nullable',
            'worker_last_finished_at' => 'datetime_nullable',
            'archive_batch_id' => 'string',
            'archive_db_path' => 'text',
            'archive_integrity_check' => 'string',
            'error_code' => 'string',
            'error_message' => 'text',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
        $row = [];

        foreach ($allowed as $key => $type) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];

            if ($type === 'bool') {
                $row[$key] = !empty($value) ? 1 : 0;
                continue;
            }

            if ($type === 'int') {
                $row[$key] = max(0, (int) $value);
                continue;
            }

            if ($type === 'json_text' && is_array($value)) {
                $row[$key] = function_exists('wp_json_encode') ? wp_json_encode($value) : json_encode($value);
                continue;
            }

            if ($type === 'datetime_nullable' && ($value === null || $value === '')) {
                $row[$key] = null;
                continue;
            }

            $row[$key] = is_string($value) || is_numeric($value) ? (string) $value : '';
        }

        return $row;
    }

    private function formats_for(array $keys): array
    {
        $int_fields = [
            'enabled',
            'dry_run',
            'retention_days_effective',
            'eligible_rows',
            'archived_rows',
            'archive_inserted_rows',
            'archive_duplicate_rows',
            'deleted_rows',
            'delete_batches',
            'target_max_primary_key',
            'archive_last_primary_key',
            'delete_last_primary_key',
            'worker_runs',
        ];

        return array_map(static function (string $key) use ($int_fields): string {
            return in_array($key, $int_fields, true) ? '%d' : '%s';
        }, $keys);
    }

    private function current_time_mysql(): string
    {
        if (function_exists('current_time')) {
            return (string) current_time('mysql');
        }

        return gmdate('Y-m-d H:i:s');
    }
}

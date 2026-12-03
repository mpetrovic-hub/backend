<?php

/** Explicit, bounded external operation. Never loaded by normal plugin runtime. */
final class Kiwi_Handoff_Raw_Context_Compaction_Service
{
    private const SOURCE = 'landing_handoff_events';
    private $clock;
    private $compactor;
    private $settings_value;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable(current_time('mysql'), wp_timezone());
        };
        $this->compactor = new Kiwi_Handoff_Raw_Context_Compactor();
    }

    public function preview(string $packet, int $limit = 100, ?array $after = null): array
    {
        global $wpdb;
        if ($limit < 1 || $limit > 500) { throw new RuntimeException('limit_invalid'); }
        $this->validate_packet_path($packet);
        $window = $this->window(); $table = $this->table();
        $cursor = '';
        if ($after !== null) {
            if (!$this->valid_date($after['created_at'] ?? '') || !is_int($after['id'] ?? null) || $after['id'] < 1) {
                throw new RuntimeException('cursor_invalid');
            }
            $cursor = $wpdb->prepare(' AND (h.created_at > %s OR (h.created_at=%s AND h.id>%d))',
                $after['created_at'], $after['created_at'], $after['id']);
        }
        $columns = 'h.id,h.created_at,h.raw_context,h.' . implode(',h.', Kiwi_Handoff_Raw_Context_Compactor::COLUMNS);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT {$columns}, ({$this->ownership_sql()}) AS archive_owned
            FROM {$table} h WHERE h.created_at >= %s AND h.created_at < %s {$cursor}
            ORDER BY h.created_at,h.id LIMIT %d", $window['archive_cutoff'], $window['compaction_cutoff'], $limit + 1), ARRAY_A);
        $this->check_database();
        if (!is_array($rows)) { throw new RuntimeException('selection_failed'); }
        $has_more = count($rows) > $limit;
        if ($has_more) { array_pop($rows); }
        $result = $this->result('preview', $window); $items = [];
        foreach ($rows as $row) {
            $inspection = (int) $row['archive_owned'] === 1 ? ['reason' => 'archive_owned'] : $this->compactor->inspect($row);
            unset($row['archive_owned']);
            $item = ['id' => (int) $row['id'], 'created_at' => $row['created_at'],
                'before' => $this->fingerprint($row), 'reason' => $inspection['reason']];
            if ($inspection['reason'] === 'ready') {
                $item += ['bytes_before' => $inspection['bytes_before'], 'bytes_after' => $inspection['bytes_after']];
                $row['raw_context'] = $inspection['raw_context']; $item['after'] = $this->fingerprint($row);
                $result['eligible_rows']++;
                $result['estimated_bytes_before'] += $item['bytes_before'];
                $result['estimated_bytes_after'] += $item['bytes_after'];
            } else { $this->skip($result, $inspection['reason']); }
            $items[] = $item;
        }
        $result['inspected_rows'] = count($items);
        $result['estimated_saving_bytes'] = $result['estimated_bytes_before'] - $result['estimated_bytes_after'];
        $last = end($items);
        $result['next_cursor'] = $last ? ['created_at' => $last['created_at'], 'id' => $last['id']] : $after;
        $result['has_more'] = $has_more;
        $payload = ['schema' => 'kiwi_handoff_compaction_v1', 'nonce' => bin2hex(random_bytes(16)),
            'context' => $this->context(), 'window' => $window, 'rows' => $items, 'preview' => $result];
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $id = hash_hmac('sha256', $json, wp_salt('auth'));
        $previous_umask = umask(0077);
        try { $file = @fopen($packet, 'x'); } finally { umask($previous_umask); }
        if (!is_resource($file)) { throw new RuntimeException('packet_create_failed'); }
        try {
            @chmod($packet, 0600);
            $encoded = json_encode(['payload' => $json, 'packet_id' => $id], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) { throw new RuntimeException('packet_write_failed'); }
        } finally { fclose($file); }
        return $result + ['packet_id' => $id];
    }

    public function apply(string $packet, string $packet_id): array
    {
        global $wpdb;
        $this->validate_packet_path($packet);
        $file = @fopen($packet, 'rb'); $handle = null; $archive_lock = new Kiwi_Retention_Archive_Lock();
        if (!is_resource($file)) { throw new RuntimeException('packet_read_failed'); }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) { throw new RuntimeException('packet_in_use'); }
            $envelope = json_decode(stream_get_contents($file, 1048577), true, 32, JSON_THROW_ON_ERROR);
            if (!is_string($envelope['payload'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $packet_id)
                || !hash_equals(hash_hmac('sha256', $envelope['payload'], wp_salt('auth')), $packet_id)
                || ($envelope['packet_id'] ?? '') !== $packet_id) { throw new RuntimeException('packet_signature_invalid'); }
            $payload = json_decode($envelope['payload'], true, 32, JSON_THROW_ON_ERROR);
            if (($payload['schema'] ?? '') !== 'kiwi_handoff_compaction_v1' || ($payload['context'] ?? '') !== $this->context()
                || !is_array($payload['rows'] ?? null) || count($payload['rows']) > 500) { throw new RuntimeException('packet_context_invalid'); }
            $result = $this->result('apply', $this->window()) + ['packet_id' => $packet_id];
            $result['estimated_bytes_before'] = $payload['preview']['estimated_bytes_before'];
            $result['estimated_bytes_after'] = $payload['preview']['estimated_bytes_after'];
            $result['estimated_saving_bytes'] = $payload['preview']['estimated_saving_bytes'];
            $this->require_innodb();
            $archive = new Kiwi_Retention_Sqlite_Archive_Service();
            $path = $archive->resolve_archive_db_path();
            $locked = $archive_lock->acquire_for_archive($path);
            if (empty($locked['success']) || empty($locked['acquired'])) { throw new RuntimeException('archive_lock_active'); }
            $handle = $locked['handle'];
            if (!$handle instanceof Kiwi_Retention_Archive_Lock_Handle || $archive->resolve_archive_db_path() !== $path) {
                throw new RuntimeException('archive_generation_changed');
            }
            // Same non-waiting generation lock as the real archive worker: it cannot prepare a new page here.
            $started = microtime(true);
            foreach ($payload['rows'] as $item) {
                $result['inspected_rows']++;
                if ($item['reason'] !== 'ready') { $this->skip($result, $item['reason']); continue; }
                $result['eligible_rows']++;
                if (microtime(true) - $started > 30) { $this->skip($result, 'budget_exhausted'); continue; }
                $this->apply_row($item, $result);
            }
            $result['actual_saving_bytes'] = $result['actual_bytes_before'] - $result['actual_bytes_after'];
            return $result;
        } catch (Throwable $error) {
            if (!isset($result)) { throw $error; }
            $result['actual_saving_bytes'] = $result['actual_bytes_before'] - $result['actual_bytes_after'];
            $result['stopped'] = true;
            $result['error_code'] = $error instanceof RuntimeException && preg_match('/^[a-z_]+$/D', $error->getMessage())
                ? $error->getMessage() : 'compaction_failed';
            $result['failed_rows'] = $result['inspected_rows'] - $result['changed_rows'] - $result['skipped_rows'];
            $result['unprocessed_rows'] = count($payload['rows']) - $result['inspected_rows'];
            return $result;
        } finally {
            $archive_lock->release($handle);
            flock($file, LOCK_UN); fclose($file);
        }
    }

    private function apply_row(array $item, array &$result): void
    {
        global $wpdb;
        $table = $this->table(); $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()'); $commit_attempted = false;
        $this->check_database();
        if ($connection < 1 || $wpdb->query('START TRANSACTION') === false) { throw new RuntimeException('transaction_failed'); }
        try {
            $columns = 'h.id,h.created_at,h.raw_context,h.' . implode(',h.', Kiwi_Handoff_Raw_Context_Compactor::COLUMNS);
            $row = $wpdb->get_row($wpdb->prepare("SELECT {$columns}, ({$this->ownership_sql()}) AS archive_owned
                FROM {$table} h WHERE h.id=%d AND CONNECTION_ID()=%d FOR UPDATE", $item['id'], $connection), ARRAY_A);
            $this->check_database(); $reason = '';
            $window = $this->window();
            if (!is_array($row)) { $reason = 'missing_or_connection_changed'; }
            elseif ($row['created_at'] < $window['archive_cutoff'] || $row['created_at'] >= $window['compaction_cutoff']) { $reason = 'outside_window'; }
            elseif ((int) $row['archive_owned'] === 1) { $reason = 'archive_owned'; }
            else {
                unset($row['archive_owned']);
                if (hash_equals($item['after'], $this->fingerprint($row))) { $reason = 'already_compact'; }
                elseif (!hash_equals($item['before'], $this->fingerprint($row))) { $reason = 'changed_since_preview'; }
            }
            if ($reason !== '') { $this->skip($result, $reason); $wpdb->query('ROLLBACK'); return; }
            $inspection = $this->compactor->inspect($row);
            if ($inspection['reason'] !== 'ready') { throw new RuntimeException('inspection_changed'); }
            $where = []; $values = [$inspection['raw_context'], $connection];
            foreach ($row as $column => $value) {
                if ($value === null) { $where[] = "h.`{$column}` IS NULL"; }
                else { $where[] = "BINARY h.`{$column}` = BINARY %s"; $values[] = (string) $value; }
            }
            $settings_guard = $this->settings_value === null
                ? "NOT EXISTS (SELECT 1 FROM {$wpdb->options} WHERE option_name='kiwi_retention_settings')"
                : $wpdb->prepare("EXISTS (SELECT 1 FROM {$wpdb->options} WHERE option_name='kiwi_retention_settings' AND BINARY option_value=BINARY %s)", $this->settings_value);
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$table} h SET h.raw_context=%s
                WHERE CONNECTION_ID()=%d AND " . implode(' AND ', $where) . " AND NOT ({$this->ownership_sql()}) AND {$settings_guard}", ...$values));
            $this->check_database();
            if ($updated !== 1) { $this->skip($result, 'write_guard_changed'); $wpdb->query('ROLLBACK'); return; }
            $readback = $wpdb->get_row($wpdb->prepare("SELECT {$columns} FROM {$table} h WHERE h.id=%d AND CONNECTION_ID()=%d", $item['id'], $connection), ARRAY_A);
            $this->check_database();
            if (!is_array($readback) || !hash_equals($item['after'], $this->fingerprint($readback))) { throw new RuntimeException('write_readback_mismatch'); }
            $commit_attempted = true;
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException('commit_unconfirmed'); }
            // wpdb can retry COMMIT after reconnecting, when the original transaction no longer exists.
            $confirmed = $wpdb->get_row($wpdb->prepare("SELECT {$columns} FROM {$table} h WHERE h.id=%d", $item['id']), ARRAY_A);
            $this->check_database();
            if (!is_array($confirmed) || !hash_equals($item['after'], $this->fingerprint($confirmed))) {
                throw new RuntimeException('commit_readback_unconfirmed');
            }
            $result['changed_rows']++; $result['changed_ids'][] = $item['id'];
            $result['actual_bytes_before'] += strlen($row['raw_context']);
            $result['actual_bytes_after'] += strlen($confirmed['raw_context']);
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            if ($commit_attempted) { $result['uncertain_ids'][] = $item['id']; }
            throw $error;
        }
    }

    private function ownership_sql(): string
    {
        global $wpdb;
        $runs = $wpdb->prefix . 'kiwi_retention_cleanup_runs';
        // Include initialization, interrupted pages, and terminal frozen scopes with possible receipts.
        return "EXISTS (SELECT 1 FROM {$runs} r WHERE r.source_key='landing_handoff_events'
            AND r.enabled=1 AND r.dry_run=0 AND h.created_at < r.cutoff_value
            AND (r.target_max_primary_key=0 OR h.id<=r.target_max_primary_key)
            AND (r.finished_at IS NULL OR (r.target_max_primary_key>0 AND COALESCE(r.archive_db_path,'')<>'')))";
    }

    private function window(): array
    {
        global $wpdb;
        // Bypass the WordPress option cache: a concurrent retention-setting change takes effect now.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'kiwi_retention_settings'));
        $this->check_database();
        $this->settings_value = $raw;
        $settings = $raw === null ? [] : maybe_unserialize($raw);
        $defaults = (new Kiwi_Config())->get_default_retention_settings();
        $days = max(7, (int) (is_array($settings) ? ($settings[self::SOURCE]['retention_days'] ?? $defaults[self::SOURCE]['retention_days']) : $defaults[self::SOURCE]['retention_days']));
        $today = ($this->clock)()->setTime(0, 0);
        return ['timezone' => wp_timezone()->getName(), 'retention_days' => $days,
            'archive_cutoff' => $today->modify('-' . $days . ' days')->format('Y-m-d H:i:s'),
            'compaction_cutoff' => $today->modify('-7 days')->format('Y-m-d H:i:s')];
    }

    private function table(): string
    {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $wpdb->prefix)) { throw new RuntimeException('table_prefix_invalid'); }
        return $wpdb->prefix . 'kiwi_landing_handoff_events';
    }

    private function context(): string
    {
        global $wpdb;
        $identity = $wpdb->get_row('SELECT DATABASE() AS database_name, @@hostname AS host_name, @@port AS server_port', ARRAY_A);
        $this->check_database();
        if (!is_array($identity) || !is_string($identity['database_name'] ?? null) || $identity['database_name'] === '') {
            throw new RuntimeException('database_identity_failed');
        }
        return hash('sha256', json_encode([$identity, defined('DB_HOST') ? DB_HOST : '', $this->table(), get_option('siteurl')], JSON_THROW_ON_ERROR));
    }

    private function fingerprint(array $row): string
    {
        $values = [];
        foreach (array_merge(['id', 'created_at', 'raw_context'], Kiwi_Handoff_Raw_Context_Compactor::COLUMNS) as $column) {
            $values[] = $row[$column] === null ? null : (string) $row[$column];
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function require_innodb(): void
    {
        global $wpdb;
        $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $this->table()));
        $this->check_database();
        if (strtoupper((string) $engine) !== 'INNODB') { throw new RuntimeException('innodb_required'); }
    }

    private function validate_packet_path(string $packet): void
    {
        $parent = realpath(dirname($packet)); $uploads = wp_upload_dir(null, false);
        if ($parent === false || is_link($packet)) { throw new RuntimeException('packet_path_invalid'); }
        $public_roots = [ABSPATH, dirname(__DIR__, 2), $uploads['basedir'] ?? ABSPATH];
        foreach (['WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR'] as $constant) {
            if (defined($constant)) { $public_roots[] = constant($constant); }
        }
        foreach ($public_roots as $public) {
            $root = realpath($public);
            if ($root !== false && (strtolower($parent) === strtolower($root)
                || str_starts_with(strtolower($parent . DIRECTORY_SEPARATOR), strtolower(rtrim($root, '/\\') . DIRECTORY_SEPARATOR)))) {
                throw new RuntimeException('packet_must_be_private');
            }
        }
    }

    private function valid_date(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        return $date !== false && $date->format('Y-m-d H:i:s') === $value;
    }

    private function check_database(): void
    {
        global $wpdb;
        if ((string) $wpdb->last_error !== '') { throw new RuntimeException('database_operation_failed'); }
    }

    private function skip(array &$result, string $reason): void
    {
        $result['skipped_rows']++; $result['skip_reasons'][$reason] = ($result['skip_reasons'][$reason] ?? 0) + 1;
    }

    private function result(string $mode, array $window): array
    {
        return ['schema' => 'kiwi_handoff_compaction_result_v1', 'mode' => $mode, 'window' => $window,
            'inspected_rows' => 0, 'eligible_rows' => 0, 'changed_rows' => 0, 'changed_ids' => [], 'uncertain_ids' => [],
            'skipped_rows' => 0, 'skip_reasons' => [], 'estimated_bytes_before' => 0,
            'estimated_bytes_after' => 0, 'estimated_saving_bytes' => 0, 'actual_bytes_before' => 0,
            'actual_bytes_after' => 0, 'actual_saving_bytes' => 0];
    }
}

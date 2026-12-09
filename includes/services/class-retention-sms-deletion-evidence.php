<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Read the MySQL deletion acknowledgements associated with verified SMS archive rows. */
final class Kiwi_Retention_Sms_Deletion_Evidence
{
    private const GROUP_COLUMNS = Kiwi_Sms_Body_Variant_Repository::SUMMARY_GROUP_COLUMNS;
    private const AUDIT_FIELDS = 'id,run_id,source_key,source_table,dry_run,status,started_at,finished_at,archive_db_path,deleted_rows';
    private const MANIFEST = "JSON_EXTRACT(IF(JSON_VALID(gate_results_json),gate_results_json,'{}'),'$.deleted_batches')";
    private const PAGE_SIZE = 8;
    private $runs;
    private $page_entries_signature = null;
    private $page_entries = [];
    private $page_entries_run = null;
    private $page_entries_manifest_hash = null;
    private $page_entries_gate_hash = null;
    private $read_scope_guard;
    private $read_scope = 0;
    private $read_scope_connection;
    private $read_scope_valid = false;

    public function __construct(?Kiwi_Retention_Cleanup_Run_Repository $runs = null)
    {
        $this->runs = $runs ?? new Kiwi_Retention_Cleanup_Run_Repository();
    }

    public function begin_read_scope(callable $guard): void
    {
        global $wpdb;
        $this->read_scope_guard = $guard;
        $this->read_scope_valid = false;
        $this->read_scope_connection = (string)$wpdb->get_var('SELECT CONNECTION_ID()');
        if (!ctype_digit($this->read_scope_connection) || (int)$this->read_scope_connection < 1
            || (string)$wpdb->last_error !== '' || !$guard()) { throw new RuntimeException('sms_source_lock_lost'); }
        ++$this->read_scope;
        $this->read_scope_valid = true;
    }

    public function end_read_scope(): void
    {
        $this->read_scope_guard = null;
        $this->read_scope_valid = false;
        $this->read_scope_connection = null;
        $this->page_entries = [];
        $this->page_entries_signature = $this->page_entries_run = null;
        $this->page_entries_manifest_hash = $this->page_entries_gate_hash = null;
    }

    /** Full state tokens include changes outside a previously visited manifest page. */
    public function protected_read_token(): ?string
    {
        global $wpdb;
        if ($this->read_scope_guard === null) { return null; }
        $this->assert_read_scope();
        $rows = $this->read_rows($wpdb->prepare('SELECT ' . self::AUDIT_FIELDS
            . ",SHA2(COALESCE(gate_results_json,''),256) AS gate_hash,CONNECTION_ID() AS connection_id
            FROM {$this->runs->get_table_name()} WHERE source_key=%s AND dry_run=0 ORDER BY id",
            Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS));
        foreach ($rows as $row) {
            if (!is_string($row['gate_hash']) || preg_match('/^[a-f0-9]{64}$/D', $row['gate_hash']) !== 1
                || (string)$row['connection_id'] !== $this->read_scope_connection) { throw new RuntimeException('sms_deletion_audit_read_failed'); }
        }
        $this->assert_read_scope();
        return hash('sha256', json_encode([$this->read_scope, $this->read_scope_connection, $rows], JSON_THROW_ON_ERROR));
    }

    private function assert_read_scope(): void
    {
        global $wpdb;
        if (!$this->read_scope_valid || !(($this->read_scope_guard)())
            || (string)$wpdb->get_var('SELECT CONNECTION_ID()') !== $this->read_scope_connection
            || (string)$wpdb->last_error !== '') {
            $this->read_scope_valid = false;
            throw new RuntimeException('sms_source_lock_lost');
        }
    }

    public function visit(callable $visitor, ?callable $incomplete = null): void
    {
        $cursor = [];
        while (!$this->visit_page($cursor, self::PAGE_SIZE, $visitor, $incomplete)) {
            // Read the next bounded set of historical cleanup runs.
        }
    }

    /** A committed deletion identifies the exact original a restored or absent archive must cover. */
    public function acknowledged_id_batches(float $deadline): iterable
    {
        global $wpdb;
        $source = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
        $before = null;
        do {
            if (microtime(true) >= $deadline) { throw new RuntimeException('archive_code_search_timeout'); }
            // An omitted cached manifest must be consumed before a different audit can evict it.
            $page_size = $this->page_entries_run === null ? self::PAGE_SIZE : 1;
            $cursor = $before === null ? '' : ' AND id<%d';
            $args = $before === null ? [$source, $page_size] : [$source, $before, $page_size];
            $projection_args = [];
            $projection = $this->page_manifest_projection($projection_args);
            $rows = $this->read_rows($wpdb->prepare('SELECT ' . self::AUDIT_FIELDS . ',' . $projection
                . " FROM {$this->runs->get_table_name()} WHERE source_key=%s AND dry_run=0 AND deleted_rows>0
                {$cursor} ORDER BY id DESC LIMIT %d", ...array_merge($projection_args, $args)));
            foreach ($rows as $run) {
                $before = (int) $run['id'];
                $batches = [];
                $this->load_entries($run);
                foreach ($this->page_entries as $batch) {
                    if (isset($batch['error'])) { throw new RuntimeException($batch['error']); }
                    foreach ($batch['ids'] as $id) { $batches[$batch['batch_id']][] = $id; }
                }
                foreach ($batches as $batch_id => $members) {
                    foreach (array_chunk($members, 500) as $ids) {
                        yield [(string) $run['archive_db_path'], (string)$batch_id, $ids, (int)$run['id']];
                    }
                }
            }
        } while (count($rows) === $page_size);
    }

    /** A persisted cursor bounds visits to individual batches, including inside a large run. */
    public function visit_page(array &$cursor, int $limit, callable $visitor, ?callable $incomplete = null): bool
    {
        global $wpdb;

        $table = $this->runs->get_table_name();
        $source = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
        if ($cursor === []) {
            $max = $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(MAX(id),0) FROM {$table} WHERE source_key=%s AND dry_run=0", $source
            ));
            if (!ctype_digit((string) $max) || (string) ($wpdb->last_error ?? '') !== '') {
                throw new RuntimeException('sms_deletion_audit_read_failed');
            }
            $cursor = ['last_id' => 0, 'max_id' => (int) $max];
        }
        if (!is_int($cursor['last_id'] ?? null) || !is_int($cursor['max_id'] ?? null)
            || $cursor['last_id'] < 0 || $cursor['max_id'] < $cursor['last_id'] || $limit < 1) {
            throw new RuntimeException('sms_deletion_audit_cursor_invalid');
        }
        if ($cursor['last_id'] === $cursor['max_id']) { return true; }
        $row_limit = $this->page_entries_run !== null || isset($cursor['active']) ? 1 : min($limit, self::PAGE_SIZE);
        $projection_args = [];
        $projection = $this->page_manifest_projection($projection_args);
        $page = $this->read_rows($wpdb->prepare('SELECT ' . self::AUDIT_FIELDS . ',' . $projection . " FROM {$table}
            WHERE source_key=%s AND dry_run=0 AND id>%d AND id<=%d
                AND (deleted_rows>0 OR JSON_LENGTH(IF(JSON_VALID(gate_results_json),gate_results_json,'{}'),'$.deleted_batches')>0)
            ORDER BY id LIMIT %d",
            ...array_merge($projection_args, [$source, $cursor['last_id'], $cursor['max_id'], $row_limit])
        ));
        $resume = $cursor['active'] ?? null;
        if ($resume !== null && (!is_array($resume) || (int) ($page[0]['id'] ?? 0) !== ($resume['id'] ?? null))) {
            throw new RuntimeException('sms_deletion_audit_changed');
        }
        foreach ($page as $run) {
            if ($limit === 0) { return false; }
            $offset = $resume['offset'] ?? 0;
            $signature = $this->load_entries($run, $resume);
            $entries = $this->page_entries;
            if ($offset >= count($entries)) { throw new RuntimeException('sms_deletion_audit_cursor_invalid'); }
            foreach (array_slice($entries, $offset, $limit) as $entry) {
                $this->deliver($run, $entry, $visitor, $incomplete);
                $offset++;
                $limit--;
            }
            if ($offset < count($entries)) {
                $cursor['active'] = ['id' => (int) $run['id'], 'offset' => $offset, 'signature' => $signature];
                return false;
            }
            unset($cursor['active']);
            $resume = null;
            $cursor['last_id'] = (int) $run['id'];
        }
        if (count($page) < $row_limit) { $cursor['last_id'] = $cursor['max_id']; }
        return $cursor['last_id'] === $cursor['max_id'];
    }


    /** One validated manifest, guarded by its complete stored value and audit identity. */
    private function load_entries(array &$run, ?array $resume = null): string
    {
        $manifest = $run['manifest'];
        $gate_hash = $run['gate_hash'];
        $reused = (string) $run['manifest_reused'] === '1';
        unset($run['manifest'], $run['gate_hash'], $run['manifest_reused']);
        if (!is_string($gate_hash) || preg_match('/^[a-f0-9]{64}$/D', $gate_hash) !== 1) {
            throw new RuntimeException('sms_deletion_audit_read_failed');
        }
        if ($reused && ($this->page_entries_run !== $run || $this->page_entries_gate_hash !== $gate_hash
            || $this->page_entries_manifest_hash === null)) {
            throw new RuntimeException('sms_deletion_audit_read_failed');
        }
        $manifest_hash = $reused ? $this->page_entries_manifest_hash : hash('sha256', (string) $manifest);
        $signature = hash('sha256', json_encode($run, JSON_THROW_ON_ERROR) . $manifest_hash);
        if ($resume !== null && (($resume['signature'] ?? null) !== $signature || !is_int($resume['offset'] ?? null) || $resume['offset'] < 1)) {
            throw new RuntimeException('sms_deletion_audit_changed');
        }
        // Recheck the complete stored-state token and audit fields on every page.
        // Reuse only the validation of that exact unchanged value within this instance.
        if ($this->page_entries_signature !== $signature || $this->page_entries_gate_hash !== $gate_hash) {
            $this->page_entries = [];
            $this->page_entries_signature = null;
            $this->page_entries_run = null;
            $this->page_entries_manifest_hash = null;
            $this->page_entries_gate_hash = null;
            $this->page_entries = $this->entries($run, (string) $manifest);
            $this->page_entries_signature = $signature;
            $this->page_entries_run = $run;
            $this->page_entries_manifest_hash = $manifest_hash;
        }
        $this->page_entries_gate_hash = $gate_hash;
        return $signature;
    }

    /** Reread the complete change token, but return the large value only when validation is needed. */
    private function page_manifest_projection(array &$projection_args): string
    {
        global $wpdb;
        $manifest = self::MANIFEST;
        $hash = "SHA2(COALESCE(gate_results_json,''),256)";
        $value = $manifest;
        $reused = '0';
        if ($this->page_entries_run !== null && $this->page_entries_gate_hash !== null) {
            $guards = [];
            $args = [];
            foreach (explode(',', self::AUDIT_FIELDS) as $column) {
                if ($this->page_entries_run[$column] === null) {
                    $guards[] = '`' . $column . '` IS NULL';
                } else {
                    $guards[] = 'BINARY `' . $column . '` <=> BINARY %s';
                    $args[] = $this->page_entries_run[$column];
                }
            }
            $args[] = $this->page_entries_gate_hash;
            $unchanged = implode(' AND ', $guards) . ' AND ' . $hash . '=%s';
            $projection_args = array_merge($args, $args);
            $value = 'CASE WHEN ' . $unchanged . ' THEN NULL ELSE ' . $manifest . ' END';
            $reused = 'CASE WHEN ' . $unchanged . ' THEN 1 ELSE 0 END';
        }
        return $value . ' AS manifest,' . $hash . ' AS gate_hash,' . $reused . ' AS manifest_reused';
    }

    private function read_rows(string $sql): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || (string) ($wpdb->last_error ?? '') !== '') {
            throw new RuntimeException('sms_deletion_audit_read_failed');
        }
        return $rows;
    }

    private function entries(array $run, string $manifest): array
    {
        $batches = json_decode($manifest, true);
        if (!is_array($batches) || array_values($batches) !== $batches || !$batches) {
            return [['group' => null, 'error' => 'sms_deletion_manifest_missing']];
        }
        $valid = [];
        $group_values = [];
        $issues = [];
        $owner = [];
        $slots = 0;
        $unreadable_list = false;
        $source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
        foreach ($batches as $batch) {
            $group = $this->group($batch['group'] ?? null);
            if ($group !== null) {
                // Share only byte-identical group values; native comparison semantics do not change.
                $raw_group = json_encode($group, JSON_THROW_ON_ERROR);
                $group_values[$raw_group] = $group_values[$raw_group] ?? $group;
                $group = $group_values[$raw_group];
            }
            $key = $this->group_key($group);
            $ids = $batch['ids'] ?? null;
            if (!is_array($ids) || array_values($ids) !== $ids) {
                $unreadable_list = true;
                $issues[$key] = [$group, 'sms_deletion_ids_invalid'];
                continue;
            }
            $slots += count($ids);
            if ($group === null || !is_string($batch['batch_id'] ?? null) || trim($batch['batch_id']) === ''
                || $run['source_table'] !== $source['source_table'] || trim((string) $run['archive_db_path']) === ''
                || trim((string) $run['run_id']) === '') {
                $issues[$key] = [$group, 'sms_deletion_manifest_invalid'];
                continue;
            }
            $normalized = [];
            foreach ($ids as $raw_id) {
                $id = $this->positive_id($raw_id);
                if ($id === null) {
                    $issues[$key] = [$group, 'sms_deletion_ids_invalid'];
                    continue;
                }
                if (isset($owner[$id])) {
                    $old_group = $owner[$id];
                    $issues[$this->group_key($old_group)] = [$old_group, 'sms_deletion_id_repeated'];
                    $issues[$key] = [$group, 'sms_deletion_id_repeated'];
                    continue;
                }
                $owner[$id] = $group;
                $normalized[] = $id;
            }
            if (!$ids) { $issues[$key] = [$group, 'sms_deletion_ids_invalid']; }
            $valid[] = ['batch_id' => $batch['batch_id'], 'group' => $group, 'ids' => $normalized];
        }
        if (!$unreadable_list && $slots < (int) $run['deleted_rows']) {
            // The missing receipt might belong to a group not named anywhere in this run.
            $issues[''] = [null, 'sms_deletion_count_mismatch'];
        } elseif ($slots > (int) $run['deleted_rows']) {
            foreach ($valid as $batch) {
                $issues[$this->group_key($batch['group'])] = [$batch['group'], 'sms_deletion_count_mismatch'];
            }
        }
        if (!$issues) { return $valid; }
        $entries = [];
        foreach ($issues as [$group, $reason]) { $entries[] = ['group' => $group, 'error' => $reason]; }
        if (isset($issues[''])) { return $entries; }
        foreach ($valid as $batch) {
            if (!isset($issues[$this->group_key($batch['group'])])) { $entries[] = $batch; }
        }
        return $entries;
    }

    private function group($row): ?array
    {
        $group = [];
        foreach (self::GROUP_COLUMNS as $name) {
            if (!is_string($row[$name] ?? null)) { return null; }
            $group[$name] = $row[$name];
        }
        return $group;
    }

    private function group_key(?array $group): string
    {
        return $group === null ? '' : Kiwi_Sms_Body_Variant_Repository::group_comparison()->key($group);
    }

    private function positive_id($value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || (int) $value < 1 || (string) (int) $value !== (string) $value) {
            return null;
        }
        return (int) $value;
    }

    private function deliver(array $run, array $entry, callable $visitor, ?callable $report): void
    {
        if (!isset($entry['error'])) { $visitor($run, $entry); return; }
        if ($report === null) { throw new RuntimeException($entry['error']); }
        $report($run, $entry['group'], $entry['error']);
    }

    /** The caller supplies the newest row already verified by the archive reader. */
    public function finished_after_deletion(array $archived_row, string $archive_path, array $group): ?string
    {
        return $this->deletion_receipt($archived_row, $archive_path, $group)['finished_at'] ?? null;
    }

    /** The committed per-ID receipt can establish membership even when its run supplies no usable upper time bound. */
    public function deletion_receipt(array $archived_row, string $archive_path, array $group): ?array
    {
        global $wpdb;

        $batch_id = $archived_row['_archive_batch_id'] ?? null;
        $id = $this->positive_id($archived_row['id'] ?? null);
        if (!is_string($batch_id) || $batch_id === '' || $id === null || $archive_path === '') { return null; }
        $key = $this->group_key($this->group($group));
        if ($key === '' || $key !== $this->group_key($this->group($archived_row))
            || $id !== $this->positive_id($archived_row['_source_pk'] ?? null)) { return null; }
        $found = null;
        $match = function (array $run, array $batch) use ($batch_id, $id, $key, $archived_row, $archive_path, $group, &$found): void {
            if ($batch['batch_id'] !== $batch_id || $this->group_key($batch['group']) !== $key
                || !in_array($id, $batch['ids'], true)) { return; }
            if ($found !== null) { throw new RuntimeException('sms_deletion_conflicting_runs'); }
            $found = ['audit_id' => (int)$run['id'], 'finished_at' => $this->completed_bound($run, $batch, $archived_row, $archive_path, $group)];
        };
        $incomplete = function (array $run, ?array $affected, string $reason) use ($key): void {
            if ($affected === null || $this->group_key($affected) === $key) { throw new RuntimeException($reason); }
        };
        $last_id = 0;
        do {
            $page_size = $this->page_entries_run === null ? self::PAGE_SIZE : 1;
            // Interactive lookup selects only the requested file and batch. The worker can join all rows in a single visit.
            $projection_args = [];
            $projection = $this->page_manifest_projection($projection_args);
            $rows = $this->read_rows($wpdb->prepare('SELECT ' . self::AUDIT_FIELDS . ',' . $projection . " FROM {$this->runs->get_table_name()}
                WHERE source_key=%s AND dry_run=0 AND BINARY archive_db_path=BINARY %s AND id>%d
                    AND JSON_CONTAINS(IF(JSON_VALID(gate_results_json),gate_results_json,'{}'),
                        JSON_OBJECT('batch_id',%s),'$.deleted_batches')=1 ORDER BY id LIMIT %d",
                ...array_merge($projection_args, [Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS,
                    $archive_path, $last_id, $batch_id, $page_size])
            ));
            foreach ($rows as $run) {
                $this->load_entries($run);
                foreach ($this->page_entries as $entry) {
                    $this->deliver($run, $entry, $match, $incomplete);
                }
                $last_id = (int) $run['id'];
            }
        } while (count($rows) === $page_size);
        return $found;
    }

    public function completed_bound(array $run, array $batch, array $archived_row, string $archive_path, array $group): ?string
    {
        $id = $this->positive_id($archived_row['id'] ?? null);
        $key = $this->group_key($this->group($group));
        $finish = (string) ($run['finished_at'] ?? '');
        $timestamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $finish, new DateTimeZone('UTC'));
        $source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
        if ($id === null || $id !== $this->positive_id($archived_row['_source_pk'] ?? null)
            || $key === '' || $key !== $this->group_key($this->group($archived_row))
            || $key !== $this->group_key($this->group($batch['group'] ?? null))
            || ($run['status'] ?? '') !== 'completed' || (string) ($run['dry_run'] ?? '') !== '0'
            || ($run['source_key'] ?? '') !== $source['source_key'] || ($run['source_table'] ?? '') !== $source['source_table']
            || $archive_path === '' || ($run['archive_db_path'] ?? '') !== $archive_path
            || trim((string) ($run['run_id'] ?? '')) === '' || !$timestamp || $timestamp->format('Y-m-d H:i:s') !== $finish
            || empty($run['started_at']) || strcmp($finish, $run['started_at']) < 0
            || empty($batch['batch_id']) || $batch['batch_id'] !== ($archived_row['_archive_batch_id'] ?? null)
            || !in_array($id, $batch['ids'] ?? [], true)) {
            return null;
        }
        return $finish;
    }
}

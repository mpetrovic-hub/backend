<?php

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-retention-sms-worker-support.php';

/** One bounded archive or delete step, called while the SMS source and worker locks are held. */
final class Kiwi_Retention_Sms_Archive_Batches extends Kiwi_Retention_Sms_Worker_Support
{
    public function advance(array $run, int $limit, string $source_lock): array
    {
        $handles = [];
        try {
            $source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
            $connection = $this->lock_owner($source_lock);
            $path = $this->archive_service->resolve_existing_archive_db_path_read_only((string) $run['archive_db_path']);
            $run = $this->confirmed_run($run);
            $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
            $group_release = $this->requires_group_release($run);
            if (!is_array($state) || $path !== $run['archive_db_path']
                || $run['source_key'] !== $source['source_key'] || $run['source_table'] !== $source['source_table']
                || $run['cutoff_column'] !== $source['cutoff_column']
                || ($group_release && (($state['archive_scope'] ?? null) !== $this->archive_scope($run)
                    || ($state['progress']['phase'] ?? '') !== 'released' || !is_array($state['groups'] ?? null)))) {
                throw new RuntimeException('sms_archive_scope_invalid');
            }
            $required = $group_release ? $this->required_archive_paths($run, $state) : [];
            $busy = $this->lock_archives(array_merge($required, [$path]), $handles);
            if ($busy !== null) { return ['status'=>'wait', 'reason'=>$busy, 'history_blocked'=>$group_release]; }
            $handle = $handles[$path];
            $this->assert_release_basis($run, $state, $handles);
            if ($group_release) {
                if (!empty($state['recheck_groups'])) {
                    return $this->recheck(array_values($state['recheck_groups']));
                }
                // An incomplete audit is run-wide even when this page contains only other groups.
                foreach (array_keys($state['groups']) as $group) { $this->released($state, $group); }
            }
            if (is_file($path) && empty($state['archive_target_existed'])) {
                $state['archive_target_existed'] = true;
                $this->save($run, $state);
            }
            $gate = $this->inspect_archive_write_gate($path);
            if (empty($gate['allowed'])) {
                return ['status'=>'wait', 'reason'=>$gate['reason_code'] ?? 'archive_gate_active'];
            }
            $limit = min(500, max(1, $limit), $this->config->get_retention_default_batch_limit());
            if (!array_key_exists('pending_archive', $state)) {
                $start = $this->plan_page($source, $run, $state, $limit);
                if ($start !== null) { return $start; }
            }
            $this->validate_page($run, $state);
            return $state['pending_archive']['stage'] === 'copy'
                ? $this->archive_page($source, $run, $state, $handle, $source_lock, $connection, $limit, $handles)
                : $this->delete_page($source, $run, $state, $handle, $source_lock, $connection, $limit, $handles);
        } catch (Kiwi_Retention_Sms_Basis_Changed $error) {
            return $this->recheck(array_column($state['groups'], 'key'));
        } catch (Kiwi_Retention_Sms_History_Blocked $error) {
            return ['status'=>'wait', 'reason'=>$error->getMessage(), 'history_blocked'=>$this->requires_group_release($run)];
        } catch (Throwable $error) {
            $reason = $error->getMessage();
            return ['status'=>'failed', 'reason'=>str_starts_with($reason, 'sms_archive_') ? $reason : 'sms_archive_batch_failed'];
        } finally {
            $this->release_archives($handles);
        }
    }

    private function requires_group_release(array $run): bool
    {
        return $run['gate_status'] !== 'not_required';
    }

    private function assert_release_basis(array $run, array $state, array $handles): void
    {
        if (!$this->requires_group_release($run)) {
            $path = $run['archive_db_path'];
            clearstatcache(true, $path);
            if ((!empty($state['archive_target_existed']) || (int) $run['archived_rows'] > 0) && !is_file($path)) {
                throw new Kiwi_Retention_Sms_History_Blocked('sms_archive_confirmed_file_missing');
            }
            return;
        }
        Kiwi_Retention_Sms_Statistics::verify_group_schema($state);
        $blocked = $this->historical_block($this->required_archive_paths($run, $state));
        if ($blocked !== null) { throw new Kiwi_Retention_Sms_History_Blocked($blocked); }
        if ($this->archive_basis_changed($run, $state, $handles)) { throw new Kiwi_Retention_Sms_Basis_Changed(); }
    }

    private function lock_owner(string $source_lock): int
    {
        global $wpdb;
        $owner = $wpdb->get_var($wpdb->prepare(
            'SELECT IF(IS_USED_LOCK(%s)=CONNECTION_ID(),CONNECTION_ID(),0)', $source_lock));
        if ((int) $owner <= 0 || (string) ($wpdb->last_error ?? '') !== '') {
            throw new RuntimeException('sms_archive_source_lock_lost');
        }
        return (int) $owner;
    }

    private function confirmed_run(array $expected, bool $for_update = false): array
    {
        global $wpdb;
        $id = (int) $expected['id'];
        $row = $for_update ? $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . $this->run_repository->get_table_name() . ' WHERE id=%d FOR UPDATE', $id), ARRAY_A)
            : $this->run_repository->find_run_by_id($id);
        if (!is_array($row) || (string) ($wpdb->last_error ?? '') !== '' || $row['finished_at'] !== null
            || !in_array($row['status'], ['running','pending','partial'], true) || $row['worker_phase'] !== 'sms_archive'
            || (int) $row['enabled'] !== 1 || (int) $row['dry_run'] !== 0
            || $row['source_key'] !== $expected['source_key'] || $row['source_table'] !== $expected['source_table']
            || $row['cutoff_column'] !== $expected['cutoff_column']
            || $row['gate_status'] !== $expected['gate_status']
            || $this->archive_scope($row) !== $this->archive_scope($expected)
            || $this->run_repository->checkpoint_for_stored_run($row) !== $this->run_repository->checkpoint_for_stored_run($expected)) {
            throw new RuntimeException('sms_archive_audit_readback_failed');
        }
        return $row;
    }

    /** Persist and confirm the exact state this invocation wrote, including after a lost acknowledgement. */
    private function save(array &$run, array $state, array $changes = [], ?int $connection = null): void
    {
        $changes['gate_results_json'] = $state;
        $expected = $this->run_repository->checkpoint_for_stored_run($run);
        if ($connection === null) {
            $this->run_repository->update_run_checkpoint((int) $run['id'], $changes, $expected);
        } else {
            $this->run_repository->update_run_transaction_checkpoint((int) $run['id'], $changes, $expected, $connection);
        }
        $run = $this->confirmed_run(array_replace($run, $changes));
    }

    private function plan_page(array $source, array &$run, array &$state, int $limit): ?array
    {
        global $wpdb;
        $cursor = (int) ($state['archive_scan_cursor'] ?? 0);
        $group_release = $this->requires_group_release($run);
        $columns = $group_release ? 'id,' . implode(',', Kiwi_Sms_Body_Variant_Repository::SUMMARY_GROUP_COLUMNS) : 'id';
        $rows = $this->rows($wpdb->prepare('SELECT ' . $columns
            . " FROM {$source['source_table']} WHERE id>%d AND id<=%d AND created_at<%s ORDER BY id LIMIT %d",
            $cursor, $run['target_max_primary_key'], $run['cutoff_value'], $limit));
        if (!$rows) { return ['status'=>'done']; }
        $members = [];
        foreach ($rows as $row) {
            if (!$group_release) {
                $members[(int) $row['id']] = '';
                continue;
            }
            $group = Kiwi_Retention_Sms_Statistics::group_key($row);
            $token = Kiwi_Retention_Sms_Statistics::group_id($group);
            if (!isset($state['groups'][$token])) { return $this->recheck([$group]); }
            if ($this->released($state, $token)) { $members[(int) $row['id']] = $token; }
        }
        $through = (int) end($rows)['id'];
        if (!$members) {
            $state['archive_scan_cursor'] = $through;
            $this->save($run,$state);
            return ['status'=>'more'];
        }
        $batch = $this->generate_archive_batch_id($source['source_key']);
        $state['pending_archive'] = ['stage'=>'copy', 'through'=>$through, 'members'=>$members,
            'hashes'=>[], 'ready_ids'=>[], 'batch_id'=>$batch];
        if ($group_release) { $state['pending_archive']['counted'] = []; }
        $this->save($run,$state,['archive_batch_id'=>$batch]);
        return null;
    }

    private function rows(string $sql): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows) || (string) ($wpdb->last_error ?? '') !== '') {
            throw new RuntimeException('sms_archive_original_read_failed');
        }
        return $rows;
    }

    private function validate_page(array $run, array $state): void
    {
        $page = $state['pending_archive'];
        $group_release = $this->requires_group_release($run);
        $cursor = (int) ($state['archive_scan_cursor'] ?? 0);
        $through = $page['through'] ?? null;
        if (!is_array($page) || !in_array($page['stage'] ?? null, ['copy','delete'], true)
            || !is_int($through) || $through <= $cursor || $through > (int) $run['target_max_primary_key']
            || empty($page['batch_id']) || $page['batch_id'] !== $run['archive_batch_id']
            || !is_array($page['members'] ?? null) || !$page['members'] || count($page['members']) > 500
            || !is_array($page['hashes'] ?? null)
            || ($group_release ? !is_array($page['counted'] ?? null) : array_key_exists('counted', $page))) {
            throw new RuntimeException('sms_archive_pending_invalid');
        }
        $ready = $page['ready_ids'] ?? [];
        if (!is_array($ready) || ($group_release && (count($page['counted']) > 500
            || count($page['counted']) > (int) $run['archived_rows']))
            || ($page['stage'] === 'delete' && (!$ready || $ready !== array_slice(array_keys($page['members']), 0, count($ready))))) {
            throw new RuntimeException('sms_archive_unconfirmed_progress');
        }
        if (!$group_release) {
            if ($page['stage'] === 'copy' && $ready) { throw new RuntimeException('sms_archive_unconfirmed_progress'); }
            foreach ($page['hashes'] as $id => $hash) {
                if (!isset($page['members'][$id]) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                    throw new RuntimeException('sms_archive_unconfirmed_progress');
                }
            }
        }
        foreach ($page['members'] as $id=>$group) {
            if (!is_int($id) || $id <= $cursor || $id > $through || !is_string($group) || (!$group_release && $group !== '')) {
                throw new RuntimeException('sms_archive_pending_id_invalid');
            }
            if (in_array($id, $ready, true) && ($id > (int) $run['archive_last_primary_key']
                || ($group_release && !in_array($id, $page['counted'], true)) || empty($page['hashes'][$id]))) {
                throw new RuntimeException('sms_archive_unconfirmed_progress');
            }
            $cursor = $id;
        }
    }

    private function originals(array $source, array $ids, bool $lock = false): array
    {
        global $wpdb;
        $marks = implode(',', array_fill(0,count($ids),'%d'));
        return array_column($this->rows($wpdb->prepare("SELECT * FROM {$source['source_table']}
            WHERE id IN ({$marks}) ORDER BY id" . ($lock ? ' FOR UPDATE' : ''), ...$ids)), null, 'id');
    }

    private function released(array $state, string $group): bool
    {
        $finding = $state['groups'][$group] ?? null;
        if (!is_array($finding) || !isset($finding['key']) || Kiwi_Retention_Sms_Statistics::group_id($finding['key']) !== $group
            || !in_array($finding['after']['status'] ?? null, ['passed','outside_tolerance','incomplete'], true)) {
            throw new RuntimeException('sms_archive_group_finding_invalid');
        }
        if ($finding['after']['status'] !== 'passed') { return false; }
        if (($finding['after']['reasons'] ?? null) !== []) { throw new RuntimeException('sms_archive_group_finding_invalid'); }
        foreach (array_keys(Kiwi_Retention_Sms_Statistics::MARKERS) as $counter) {
            if (($finding['after']['counters'][$counter]['status'] ?? null) !== 'passed') {
                throw new RuntimeException('sms_archive_group_finding_invalid');
            }
        }
        return true;
    }

    private function recheck(array $groups): array
    {
        return ['status'=>'recheck', 'group'=>$groups[0], 'groups'=>$groups, 'reason'=>'sms_archive_group_changed'];
    }

    private function checked_copies(array $source, array $run, array $ids, Kiwi_Retention_Archive_Lock_Handle $handle): array
    {
        $path = $run['archive_db_path'];
        if (!is_file($path) && (int) $run['archived_rows'] > 0) {
            throw new Kiwi_Retention_Sms_History_Blocked('sms_archive_confirmed_file_missing');
        }
        if (!is_file($path)) { return []; }
        $reader = new Kiwi_Retention_Archive_Reader($this->archive_service,$this->archive_lock,$this->corruption_safety_gate);
        try {
            $pdo = $reader->open($path,$handle);
            $statement = $pdo->prepare('SELECT cutoff_column,cutoff_value,source_key,source_table,status,finished_at,
                archive_db_path,archived_rows FROM archive_batches WHERE archive_batch_id=?');
            $statement->execute([$run['archive_batch_id']]);
            $binding = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$binding && !$this->requires_group_release($run)) {
                $this->assert_batch_not_written($pdo, $source, $run['archive_batch_id'], $ids);
            }
            $rows = $reader->receipted_rows($source,$path,$ids);
            if ($binding && !$this->requires_group_release($run)) {
                $this->assert_batch_receipts($pdo, $source, $run, $binding, $ids, $rows);
            }
            if ($binding && ($binding['cutoff_column'] !== $run['cutoff_column'] || $binding['cutoff_value'] !== $run['cutoff_value'])) {
                foreach ($rows as &$row) {
                    if ($row['row']['_archive_batch_id'] === $run['archive_batch_id']) { $row['verified'] = false; }
                }
                unset($row);
            }
            return $rows;
        } finally { $reader->close(); }
    }

    private function assert_batch_not_written(PDO $pdo, array $source, string $batch, array $ids): void
    {
        // A missing batch record can still leave receipts or tagged copies after an interrupted run.
        $receipt = $pdo->prepare('SELECT 1 FROM archive_batch_rows WHERE archive_batch_id=? LIMIT 1');
        $receipt->execute([$batch]);
        if ($receipt->fetchColumn() !== false) { throw new RuntimeException('sms_archive_receipt_invalid'); }

        $table = Kiwi_Retention_Archive_Reader::identifier($source['source_table']);
        $exists = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
        $exists->execute([$table]);
        if ($exists->fetchColumn() === false) { return; }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $payload = $pdo->prepare('SELECT 1 FROM "' . $table . '" WHERE _source_pk IN (' . $marks . ')
            AND _archive_batch_id=? LIMIT 1');
        $payload->execute(array_merge($ids, [$batch]));
        if ($payload->fetchColumn() !== false) { throw new RuntimeException('sms_archive_receipt_invalid'); }
    }

    private function assert_batch_receipts(PDO $pdo, array $source, array $run, array $binding, array $ids, array $copies): void
    {
        if ($binding['cutoff_column'] !== $run['cutoff_column'] || $binding['cutoff_value'] !== $run['cutoff_value']
            || $binding['source_key'] !== $source['source_key'] || $binding['source_table'] !== $source['source_table']
            || $binding['status'] !== 'success' || empty($binding['finished_at'])
            || $binding['archive_db_path'] !== $run['archive_db_path']) {
            throw new RuntimeException('sms_archive_receipt_invalid');
        }
        // A missing payload can leave only its receipt. A missing receipt can also leave only the batch count.
        $read = $pdo->prepare('SELECT source_pk FROM archive_batch_rows WHERE archive_batch_id=? LIMIT 501');
        $read->execute([$run['archive_batch_id']]);
        $receipts = array_map('intval', $read->fetchAll(PDO::FETCH_COLUMN));
        if (!$receipts || count($receipts) > 500 || count($receipts) !== (int) $binding['archived_rows']) {
            throw new RuntimeException('sms_archive_receipt_invalid');
        }
        foreach (array_intersect($ids, $receipts) as $id) {
            if (empty($copies[$id]['verified']) || $copies[$id]['row']['_archive_batch_id'] !== $run['archive_batch_id']) {
                throw new RuntimeException('sms_archive_receipt_invalid');
            }
        }
    }

    private function checked_pending_copies(array $source, array $run, array $pending, Kiwi_Retention_Archive_Lock_Handle $handle): array
    {
        $copies = $this->checked_copies($source, $run, array_keys($pending['members']), $handle);
        foreach ($pending['hashes'] as $id => $hash) {
            $copy = $copies[$id] ?? null;
            if (empty($copy['verified'])) { throw new RuntimeException('sms_archive_receipt_invalid'); }
            // The currently planned copy may have committed in SQLite before the audit was acknowledged.
            if ($pending['stage'] === 'copy' && $copy['row']['_archive_batch_id'] === $pending['batch_id']) { continue; }
            if ($this->content_hash($source, $copy['row']) !== $hash) {
                throw new RuntimeException('sms_archive_receipt_invalid');
            }
        }
        return $copies;
    }

    private function same_copy(array $source, array $live, ?array $copy, string $batch): bool
    {
        return !empty($copy['verified']) && $copy['row']['_archive_batch_id'] === $batch
            && Kiwi_Retention_Archive_Reader::snapshot($source,$live) === Kiwi_Retention_Archive_Reader::snapshot($source,$copy['row']);
    }

    private function content_hash(array $source, array $row): string
    {
        return hash('sha256', json_encode(Kiwi_Retention_Archive_Reader::snapshot($source, $row), JSON_THROW_ON_ERROR));
    }

    private function archive_page(array $source, array $run, array $state, Kiwi_Retention_Archive_Lock_Handle $handle,
        string $source_lock, int $connection, int $limit, array $handles): array
    {
        $pending = &$state['pending_archive'];
        $batch = $pending['batch_id'];
        $path = $run['archive_db_path'];
        $members = array_slice($pending['members'], 0, $limit, true);
        $live = $this->originals($source, array_keys($members));
        $group_release = $this->requires_group_release($run);
        $copies = $group_release ? [] : $this->checked_pending_copies($source, $run, $pending, $handle);
        $eligible = [];
        $changed = [];
        foreach ($members as $id=>$old_group) {
            if (!isset($live[$id]) || strcmp($live[$id]['created_at'],$run['cutoff_value']) >= 0) {
                unset($pending['members'][$id], $pending['hashes'][$id]);
                continue;
            }
            if (!$group_release) {
                $eligible[$id] = $live[$id];
                continue;
            }
            $key = Kiwi_Retention_Sms_Statistics::group_key($live[$id]);
            $group = Kiwi_Retention_Sms_Statistics::group_id($key);
            if ($group !== $old_group) {
                $changed[$old_group] = $state['groups'][$old_group]['key'];
                $changed[$group] = $key;
                $pending['members'][$id] = $group;
            } elseif ($this->released($state,$group)) {
                $eligible[$id] = $live[$id];
            } else {
                unset($pending['members'][$id], $pending['hashes'][$id]);
            }
        }
        if ($changed) {
            $state['recheck_groups'] = $changed;
            $this->save($run,$state);
            return $this->recheck(array_values($changed));
        }
        if (!$eligible) {
            $this->save_page($run,$state);
            return ['status'=>'more'];
        }
        $ids = array_keys($eligible);
        if ($group_release) { $copies = $this->checked_copies($source, $run, $ids, $handle); }
        $replace = [];
        foreach ($eligible as $id=>$row) {
            if (($copies[$id]['row']['_archive_batch_id'] ?? null) === $batch && empty($copies[$id]['verified'])) {
                throw new RuntimeException('sms_archive_receipt_invalid');
            }
            if (!$this->same_copy($source,$row,$copies[$id] ?? null,$batch)
                || ($group_release && isset($pending['hashes'][$id])
                    && $pending['hashes'][$id] !== $this->content_hash($source,$row))) {
                if (($copies[$id]['row']['_archive_batch_id'] ?? null) === $batch) {
                    return $this->recopy($source, $run, $state, $copies);
                }
                $replace[] = $row;
            }
        }
        if ($replace) {
            $this->assert_release_basis($run,$state,$handles);
            if ($this->lock_owner($source_lock) !== $connection) { throw new RuntimeException('sms_archive_source_lock_lost'); }
            $gate = $this->inspect_archive_write_gate($path);
            if (empty($gate['allowed'])) { return ['status'=>'wait','reason'=>$gate['reason_code'] ?? 'archive_gate_active']; }
            $this->archive_service->archive_snapshot_batch($source,$replace,$run['cutoff_value'],$batch,$path);
            if ($group_release) {
                // Only this successful write may advance its token; every other generation keeps its measured basis.
                $state['archive_basis'][$path] = Kiwi_Retention_Archive_Reader::file_basis($path, $handle);
                uksort($state['archive_basis'], [Kiwi_Retention_Archive_Name::class, 'compare_paths']);
            }
        }
        $copies = $group_release ? $this->checked_copies($source, $run, $ids, $handle)
            : $this->checked_pending_copies($source, $run, $pending, $handle);
        $current = $this->originals($source,$ids);
        foreach ($ids as $id) {
            if (empty($copies[$id]['verified'])) { throw new RuntimeException('sms_archive_receipt_invalid'); }
            if (!isset($current[$id]) || !$this->same_copy($source,$current[$id],$copies[$id] ?? null,$batch)) {
                return $this->recopy($source, $run, $state, $copies);
            }
            $pending['hashes'][$id] = $this->content_hash($source,$current[$id]);
        }
        $archive_last = (int) $run['archive_last_primary_key'];
        $new_ids = $group_release ? array_values(array_diff($ids, $pending['counted']))
            : array_values(array_filter($ids, static fn(int $id): bool => $id > $archive_last));
        $changes = ['archive_last_primary_key'=>max((int)$run['archive_last_primary_key'],max($ids))];
        if ($new_ids) {
            $receipt = $this->archive_service->verify_batch_receipt($source,$path,$batch,$new_ids);
            if (empty($receipt['success'])) { throw new RuntimeException('sms_archive_receipt_invalid'); }
            $changes['archived_rows'] = (int)$run['archived_rows'] + count($new_ids);
            $changes['archive_inserted_rows'] = (int)$run['archive_inserted_rows'] + $receipt['archive_inserted_count'];
            $changes['archive_duplicate_rows'] = (int)$run['archive_duplicate_rows'] + $receipt['archive_duplicate_count'];
            if ($group_release) { $pending['counted'] = array_merge($pending['counted'], $new_ids); }
        }
        $pending['stage'] = 'delete';
        $pending['ready_ids'] = $ids;
        $state['archive_target_existed'] = true;
        $this->save($run,$state,$changes);
        return ['status'=>'more', 'processed_rows'=>count($ids)];
    }

    private function save_page(array &$run, array $state, array $changes = [], ?int $connection = null): void
    {
        if (!$state['pending_archive']['members']) {
            $state['archive_scan_cursor'] = $state['pending_archive']['through'];
            unset($state['pending_archive']);
        }
        $this->save($run,$state,$changes,$connection);
    }

    /** A replacement version gets a fresh receipt identity, including after a lost archive acknowledgement. */
    private function recopy(array $source, array $run, array $state, array $copies): array
    {
        $batch = $this->generate_archive_batch_id($run['source_key']);
        $pending = &$state['pending_archive'];
        if ($this->requires_group_release($run)) {
            $pending['hashes'] = [];
        } else {
            // Keep proof of the earlier copy until the replacement is confirmed.
            foreach ($copies as $id => $copy) {
                if (isset($pending['members'][$id]) && !empty($copy['verified'])
                    && $copy['row']['_archive_batch_id'] === $pending['batch_id']) {
                    $pending['hashes'][$id] = $this->content_hash($source, $copy['row']);
                }
            }
        }
        $pending['stage'] = 'copy';
        $pending['batch_id'] = $batch;
        $pending['ready_ids'] = [];
        $this->save($run,$state,['archive_batch_id'=>$batch]);
        return ['status'=>'more', 'reason'=>'sms_archive_recopy_required'];
    }

    private function delete_page(array $source, array $run, array $state, Kiwi_Retention_Archive_Lock_Handle $handle,
        string $source_lock, int $connection, int $limit, array $handles): array
    {
        global $wpdb;
        $pending = $state['pending_archive'];
        $group_release = $this->requires_group_release($run);
        $ids = array_slice($pending['ready_ids'], 0, $limit);
        $path = $run['archive_db_path'];
        $copies = $group_release ? $this->checked_copies($source, $run, $ids, $handle)
            : $this->checked_pending_copies($source, $run, $pending, $handle);
        foreach ($ids as $id) {
            if (empty($copies[$id]['verified'])
                || (!$group_release && $copies[$id]['row']['_archive_batch_id'] !== $pending['batch_id'])) {
                throw new RuntimeException('sms_archive_receipt_invalid');
            }
        }
        if ((string)$wpdb->get_var('SELECT @@session.in_transaction') !== '0') {
            throw new RuntimeException('sms_archive_transaction_unavailable');
        }
        try {
            if ($wpdb->query('START TRANSACTION') === false
                || (int) $wpdb->get_var('SELECT IF(@@session.in_transaction=1,CONNECTION_ID(),0)') !== $connection) {
                throw new RuntimeException('sms_archive_transaction_unavailable');
            }
            $this->confirmed_run($run,true);
            $live = $this->originals($source,$ids,true);
            if ($group_release) {
                // Hold the summary table's column definitions through this short delete transaction.
                $wpdb->get_var('SELECT id FROM ' . $wpdb->prefix . 'kiwi_sms_body_variant_summary LIMIT 1');
                if ((string) ($wpdb->last_error ?? '') !== '') { throw new RuntimeException('sms_archive_group_schema_unconfirmed'); }
            }
            // These locks hold the byte-exact originals and the release until DELETE and its audit commit together.
            // The SQL connection guard prevents wpdb from replaying a DELETE in autocommit after reconnecting.
            $tables = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s) AND ENGINE='InnoDB'",
                $source['source_table'], $this->run_repository->get_table_name()));
            if ((int) $tables !== 2) { throw new RuntimeException('sms_archive_nontransactional_tables'); }
            foreach ($ids as $id) {
                if (!isset($live[$id]) || strcmp($live[$id]['created_at'],$run['cutoff_value']) >= 0
                    || ($group_release && (Kiwi_Retention_Sms_Statistics::group_id($live[$id]) !== $pending['members'][$id]
                        || !$this->released($state,$pending['members'][$id])))
                    || !$this->same_copy($source,$live[$id],$copies[$id] ?? null,$pending['batch_id'])
                    || $this->content_hash($source,$live[$id]) !== $pending['hashes'][$id]) {
                    $wpdb->query('ROLLBACK');
                    return $this->recopy($source, $run, $state, $copies);
                }
            }
            $this->assert_release_basis($run,$state,$handles);
            $gate = $this->inspect_archive_write_gate($path);
            if (empty($gate['allowed'])) {
                $wpdb->query('ROLLBACK');
                return ['status'=>'wait','reason'=>$gate['reason_code'] ?? 'archive_gate_active'];
            }
            $marks = implode(',',array_fill(0,count($ids),'%d'));
            $arguments = array_merge($ids,[$run['target_max_primary_key'],$run['cutoff_value'],$connection,$source_lock]);
            $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$source['source_table']}
                WHERE id IN ({$marks}) AND id<=%d AND created_at<%s AND @@session.in_transaction=1
                    AND CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()", ...$arguments));
            if ($deleted !== count($ids)) { throw new RuntimeException('sms_archive_delete_count_mismatch'); }
            if ($group_release) { $this->record_deletions($state, $ids); }
            $this->remove_deleted_prefix($state['pending_archive'], $ids);
            $this->save_page($run,$state,['deleted_rows'=>(int)$run['deleted_rows']+$deleted,
                'delete_last_primary_key'=>max((int)$run['delete_last_primary_key'],max($ids)),
                'delete_batches'=>(int)$run['delete_batches']+1], $connection);
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException('sms_archive_delete_commit_unknown'); }
            $this->confirmed_run($run);
            return ['status'=>'more', 'processed_rows'=>$deleted];
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    private function record_deletions(array &$state, array $ids): void
    {
        $page = &$state['pending_archive'];
        $state['deleted_batches'] ??= [];
        $manifest = &$state['deleted_batches'];
        $group_entries = [];
        for ($i = count($manifest) - 1; $i >= 0 && $manifest[$i]['batch_id'] === $page['batch_id']; --$i) {
            $group_entries[Kiwi_Retention_Sms_Statistics::group_id($manifest[$i]['group'])] = $i;
        }
        foreach ($ids as $id) {
            $group = $page['members'][$id];
            if (!isset($group_entries[$group])) {
                $group_entries[$group] = count($manifest);
                $manifest[] = ['batch_id'=>$page['batch_id'], 'group'=>$state['groups'][$group]['key'], 'ids'=>[]];
            }
            $manifest[$group_entries[$group]]['ids'][] = $id;
        }
    }

    private function remove_deleted_prefix(array &$page, array $ids): void
    {
        foreach ($ids as $id) {
            unset($page['members'][$id], $page['hashes'][$id]);
        }
        $page['ready_ids'] = array_slice($page['ready_ids'], count($ids));
        if (!$page['ready_ids']) { $page['stage'] = 'copy'; }
    }
}

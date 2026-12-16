<?php

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-retention-sms-group-incidents.php';
require_once __DIR__ . '/class-retention-sms-worker-support.php';

/** One source-owned run freezes its cutoff, candidate ceiling and settings at admission. */
class Kiwi_Retention_Sms_Worker extends Kiwi_Retention_Sms_Worker_Support
{
    private $active_source_lock;
    private $active_connection;
    private $statistics;
    private $snapshots;
    private $archive_step_row_limit = null;

    public function __construct(Kiwi_Retention_Sms_Statistics $statistics, Kiwi_Config $config,
        Kiwi_Retention_Source_Registry $registry, Kiwi_Retention_Cleanup_Run_Repository $runs,
        Kiwi_Retention_Sqlite_Archive_Service $archives, Kiwi_Operational_Event_Service $events,
        Kiwi_Retention_Archive_Lock $archive_lock, Kiwi_Retention_Corruption_Safety_Gate_Coordinator $gate,
        Kiwi_Retention_Archive_Health_Store $health, Kiwi_Retention_Table_Growth_Snapshot_Repository $snapshots)
    {
        parent::__construct($config, $registry, $runs, $archives, $events, $archive_lock, $gate, $health);
        $this->statistics = $statistics;
        $this->snapshots = $snapshots;
    }

    public function run_source(string $source_key, string $triggered_by = 'cron'): array
    {
        $lock = null;
        try {
            $lock = $this->run_repository->acquire_source_creation_lock($source_key);
            if ($lock === null || $this->has_lock($source_key)) {
                return $this->retry_start($triggered_by, 'source_lock_active');
            }
            if (!$this->mark_stale_runs($source_key)) {
                return $this->retry_start($triggered_by, 'stale_run_detection_failed');
            }
            $open = $this->run_repository->find_open_run_for_source($source_key);
            if ($open !== null) { return $this->receipt_block_guard($open, $lock) ?? $this->scheduled($open); }
            $this->set_lock($source_key);
            try {
                return $this->start($source_key, $triggered_by, $lock);
            } finally {
                $this->clear_lock($source_key);
            }
        } catch (Throwable $error) {
            return $this->retry_start($triggered_by, 'sms_run_start_failed');
        } finally {
            if (is_string($lock)) { $this->run_repository->release_source_creation_lock($lock); }
        }
    }

    private function start(string $key, string $trigger, string $lock): array
    {
        $source = $this->source_registry->get($key);
        $settings = $this->config->get_retention_source_settings($key);
        $started = $this->current_time_mysql();
        $days = $this->resolve_retention_days($settings, $source);
        $cutoff = (new DateTimeImmutable(substr($started, 0, 10), new DateTimeZone('UTC')))
            ->modify('-' . $days . ' days')->format('Y-m-d') . ' 00:00:00';
        $run = ['run_id' => $this->generate_run_id(), 'source_key' => $key, 'source_table' => $source['source_table'],
            'enabled' => $settings['enabled'], 'dry_run' => $settings['dry_run'], 'started_at' => $started,
            'triggered_by' => $this->normalize_triggered_by($trigger), 'cutoff_column' => $source['cutoff_column'],
            'retention_days_effective' => $days, 'cutoff_value' => $cutoff, 'status' => 'skipped',
            'finished_at' => $started, 'worker_phase' => 'cleanup_disabled', 'gate_status' => 'skipped'];
        if (empty($run['enabled'])) { return $this->record_observation_run($run, $lock); }
        $run = $this->with_candidate_scope($run);
        if (!empty($run['dry_run']) || $run['eligible_rows'] === 0) {
            $run['status'] = 'completed';
            $run['worker_phase'] = !empty($run['dry_run']) ? 'completed' : 'completed_noop';
            $run['gate_status'] = 'not_required';
            $run['finished_at'] = $this->current_time_mysql();
            return $this->record_observation_run($run, $lock);
        }
        $run['gate_results_json'] = $this->statistics->begin($cutoff, $run['target_max_primary_key'], $settings);
        $run['archive_db_path'] = $this->archive_service->resolve_archive_db_path();
        $run['gate_results_json']['archive_scope'] = $this->archive_scope($run);
        $run['worker_phase'] = 'sms_statistics';
        $run['status'] = 'pending';
        $run['gate_status'] = 'pending';
        $run['finished_at'] = null;
        $id = $this->run_repository->create_run_with_source_lock($run, $lock);
        if ($id <= 0) { return $this->retry_start($trigger, 'run_audit_create_failed'); }
        $this->capture_growth($run, 'before_cleanup');
        return $this->scheduled($run);
    }

    private function with_candidate_scope(array $run): array
    {
        global $wpdb;
        $max = $wpdb->get_var('SELECT COALESCE(MAX(id),0) FROM ' . $run['source_table']);
        if ($max === null || (string) $wpdb->last_error !== '') { throw new RuntimeException('sms_candidate_ceiling_failed'); }
        $run['target_max_primary_key'] = (int) $max;
        $eligible = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $run['source_table']
            . ' WHERE created_at<%s AND id<=%d', $run['cutoff_value'], $run['target_max_primary_key']));
        if ($eligible === null || (string) $wpdb->last_error !== '') { throw new RuntimeException('sms_growth_count_failed'); }
        $run['eligible_rows'] = (int) $eligible;
        return $run;
    }

    /** Publish an observation-only audit and its growth measurements in one transaction. */
    private function record_observation_run(array $run, string $lock): array
    {
        global $wpdb;
        $id = 0;
        $transaction_started = false;
        try {
            if ((string) $wpdb->get_var('SELECT @@session.in_transaction') !== '0') {
                throw new RuntimeException('sms_disabled_transaction_active');
            }
            $tables = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s) AND ENGINE='InnoDB'",
                $this->run_repository->get_table_name(), $this->snapshots->get_table_name()));
            if ((int) $tables !== 2) { throw new RuntimeException('sms_disabled_transaction_unavailable'); }
            $transaction_started = true;
            if ($wpdb->query('START TRANSACTION') === false) { throw new RuntimeException('sms_disabled_transaction_unavailable'); }
            $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
            $guard = new Kiwi_Database_Lock_Guard($lock, $connection);
            if (empty($run['enabled'])) { $run = $this->with_candidate_scope($run); }
            $id = $this->run_repository->create_run_with_source_lock($run, $lock);
            if ($id <= 0) { throw new RuntimeException('run_audit_create_failed'); }
            $this->capture_growth($run, 'before_cleanup', $guard);
            $this->capture_growth($run, 'after_cleanup', $guard);
            if (!$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)
                || (int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $connection
                || (string) $wpdb->get_var('SELECT @@session.in_transaction') !== '1'
                || $wpdb->query('COMMIT') === false) {
                throw new RuntimeException('sms_disabled_commit_unconfirmed');
            }
        } catch (Throwable $error) {
            if ($transaction_started) { $wpdb->query('ROLLBACK'); }
        }
        // Even a reported-success COMMIT may be an empty replay after reconnection.
        try {
            if ($transaction_started && (string) $wpdb->get_var('SELECT @@session.in_transaction') === '1') { $wpdb->query('ROLLBACK'); }
            $stored = $id > 0 ? $this->run_repository->find_run_by_id($id) : null;
            $phases = $stored ? $wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT snapshot_phase) FROM '
                . $this->snapshots->get_table_name() . ' WHERE source_key=%s AND cleanup_run_id=%s'
                . " AND snapshot_phase IN ('before_cleanup','after_cleanup')", $run['source_key'], $run['run_id'])) : 0;
            $confirmed = $stored && $stored['run_id'] === $run['run_id'] && $stored['source_key'] === $run['source_key']
                && $stored['status'] === $run['status'] && $stored['worker_phase'] === $run['worker_phase']
                && $stored['gate_status'] === $run['gate_status'] && $stored['finished_at'] === $run['finished_at']
                && (int) $stored['enabled'] === (int) $run['enabled'] && (int) $stored['dry_run'] === (int) $run['dry_run']
                && (int) $stored['eligible_rows'] === $run['eligible_rows']
                && $stored['cutoff_value'] === $run['cutoff_value'] && (int) $stored['target_max_primary_key'] === $run['target_max_primary_key']
                && (int) $phases === 2;
        } catch (Throwable $read_error) { $confirmed = false; }
        if (!$confirmed) {
            return $this->retry_start($run['triggered_by'], empty($run['enabled'])
                ? 'sms_disabled_start_unconfirmed' : 'sms_observation_start_unconfirmed');
        }
        if ($stored['worker_phase'] === 'completed_noop') {
            $this->record_timeout_recovery($id, $stored, $stored['source_key']);
        }
        return ['success' => true, 'run_id' => $stored['run_id'], 'status' => $stored['status'],
            'worker_phase' => $stored['worker_phase'],
            'error_code' => $stored['worker_phase'] === 'cleanup_disabled' ? 'cleanup_disabled' : ''];
    }

    /** The source lock serializes these lookups and makes a repeated callback idempotent. */
    private function capture_growth(array $run, string $phase, ?Kiwi_Database_Lock_Guard $guard = null): void
    {
        global $wpdb;
        $existing = $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . $this->snapshots->get_table_name()
            . ' WHERE source_key=%s AND cleanup_run_id=%s AND snapshot_phase=%s LIMIT 1',
            $run['source_key'], $run['run_id'], $phase));
        if ((string) $wpdb->last_error !== '') { throw new RuntimeException('sms_growth_lookup_failed'); }
        if ($existing !== null) { return; }
        $source = $this->source_registry->get($run['source_key']);
        $eligible = $phase === 'before_cleanup' ? $run['eligible_rows'] : $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$source['source_table']} WHERE created_at<%s", $run['cutoff_value']));
        if ($eligible === null || (string) $wpdb->last_error !== '') { throw new RuntimeException('sms_growth_count_failed'); }
        if ($this->snapshots->capture_snapshot($source, $phase, (int) $run['retention_days_effective'], $run['cutoff_value'],
            (int) $eligible, $run['run_id'], (string) ($run['archive_batch_id'] ?? ''), (int) ($run['archived_rows'] ?? 0),
            (int) ($run['deleted_rows'] ?? 0), $guard) <= 0) { throw new RuntimeException('sms_growth_write_failed'); }
    }

    public function run_worker(string $key): array
    {
        global $wpdb;
        $lock = null;
        $worker_lock = false;
        try {
            $lock = $this->run_repository->acquire_source_creation_lock($key);
            if ($lock === null || $this->has_worker_lock($key)) { return $this->scheduled([], 'worker_lock_active'); }
            $this->active_source_lock = $lock;
            $this->active_connection = (string)$wpdb->get_var('SELECT CONNECTION_ID()');
            $run = $this->run_repository->find_open_run_for_source($key);
            if (!$run) { return ['success' => true, 'status' => 'skipped', 'error_code' => 'no_open_run']; }
            $blocked = $this->receipt_block_guard($run, $lock);
            if ($blocked !== null) { return $blocked; }
            $this->set_worker_lock($key);
            $worker_lock = true;
            $started = $this->persist_checkpoint($run, ['worker_last_started_at' => $this->current_time_mysql()]);
            if ($started === null || !$this->run_repository->owns_source_creation_lock($key, $lock)) {
                return $this->audit_wait($run, 'sms_start_audit_unconfirmed');
            }
            $run = $started;
            unset($started);
            $this->statistics->begin_worker_read_scope($key, $lock);
            $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
            if (($state['version'] ?? 0) !== 1 || !isset($state['progress']['phase'], $state['groups'], $state['tolerance'])) {
                throw new RuntimeException('sms_audit_invalid');
            }
            if (empty($run['dry_run'])) {
                return $run['worker_phase'] === 'sms_archive'
                    ? $this->archive_with_budget($run, $state, $lock)
                    : $this->live_step($run, $state, $lock);
            }
            if ($run['worker_phase'] !== 'sms_statistics') { throw new RuntimeException('sms_phase_invalid'); }
            if ((int) $run['worker_runs'] === 0) { $this->capture_growth($run, 'before_cleanup'); }
            if (Kiwi_Retention_Sms_Statistics::reconcile_group_schema($state)) {
                $state = array_replace($state, $this->statistics->new_measurement($state['groups'], $state['tolerance'],
                    $state['group_schema'], $state['group_definition_schema']));
                return $this->continue_with($run, $state, 'sms_statistics', ['gate_status' => 'pending']);
            }
            $checkpoint = $this->run_repository->checkpoint_for_stored_run($run);
            $done = $this->measure($state);
            $update = ['gate_results_json' => $state, 'worker_runs' => (int) $run['worker_runs'] + 1,
                'worker_last_finished_at' => $this->current_time_mysql(), 'status' => $done ? 'completed' : 'running',
                'worker_phase' => $done ? 'completed' : 'sms_statistics'];
            if ($done) {
                Kiwi_Retention_Sms_Statistics::verify_group_schema($state);
                $update['finished_at'] = $this->current_time_mysql();
                $update['gate_status'] = 'passed';
                foreach ($state['groups'] as $group) {
                    if ($group['before']['status'] !== 'passed') { $update['gate_status'] = 'blocked'; break; }
                }
                $this->capture_growth($run, 'after_cleanup');
            }
            if (!$this->run_repository->update_run_checkpoint((int) $run['id'], $update, $checkpoint)) {
                return $this->scheduled($run, 'sms_audit_write_failed');
            }
            return $done ? ['success' => true, 'run_id' => $run['run_id'], 'status' => 'completed', 'worker_phase' => 'completed']
                : $this->scheduled($run);
        } catch (Throwable $error) {
            if (!isset($run['id'])) { return $this->scheduled([], 'sms_audit_read_failed'); }
            if (empty($run['dry_run'])) {
                // Preserve the evidence (including exact earlier deletions) even when its JSON cannot be decoded.
                $reason = $error->getMessage() === 'sms_group_schema_changed' ? 'sms_group_schema_changed' : 'sms_run_evidence_failed';
                $detail = $error instanceof RuntimeException && preg_match('/^[a-z][a-z0-9_]{0,100}$/D', $error->getMessage())
                    ? $error->getMessage() : 'unclassified_evidence_error';
                $message = 'The SMS run stopped before further work: ' . $detail . '.';
                $stored = $this->store_progress($run, [], 'failed', ['status' => 'failed', 'gate_status' => 'blocked',
                    'gate_results_json' => $run['gate_results_json'], 'finished_at' => $this->current_time_mysql(),
                    'error_code' => $reason, 'error_message' => $message]);
                return $stored === null ? $this->audit_wait($run) : ['success' => false, 'run_id' => $run['run_id'],
                    'status' => 'failed', 'error_code' => $reason, 'error_message' => $message];
            }
            return $this->finish_run((int) $run['id'], ['success' => false, 'run_id' => $run['run_id'],
                'status' => 'failed', 'gate_status' => 'blocked',
                'error_code' => 'sms_statistics_failed', 'error_message' => 'The SMS statistics audit could not be verified.']);
        } finally {
            $this->statistics->end_worker_read_scope();
            $this->active_source_lock = $this->active_connection = null;
            if ($worker_lock) { $this->clear_worker_lock($key); }
            if (is_string($lock)) { $this->run_repository->release_source_creation_lock($lock); }
        }
    }

    /** Advance guarded package steps within a conservative row-action budget. */
    private function archive_with_budget(array &$run, array &$state, string $lock): array
    {
        $remaining = $this->config->get_retention_worker_row_limit();
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        $result = $this->scheduled($run);
        try {
            do {
                $this->archive_step_row_limit = min(500, $remaining);
                $result = $this->live_step($run, $state, $lock);
                if (empty($result['success']) || !empty($result['error_code']) || empty($result['schedule_worker'])) {
                    return $result;
                }
                $fresh = $this->run_repository->find_run_by_id((int) $run['id']);
                if (!$fresh || $this->archive_scope($fresh) !== $this->archive_scope($run)
                    || (int) $fresh['dry_run'] !== 0 || (int) $fresh['enabled'] !== 1) {
                    return $this->audit_wait($run);
                }
                $archived = (int) $fresh['archived_rows'] - (int) $run['archived_rows'];
                $deleted = (int) $fresh['deleted_rows'] - (int) $run['deleted_rows'];
                if ($archived < 0 || $deleted < 0) { return $this->audit_wait($run); }
                $remaining -= $archived + $deleted;
                if ($archived + $deleted === 0 || $remaining <= 0 || microtime(true) >= $deadline
                    || $fresh['finished_at'] !== null || $fresh['worker_phase'] !== 'sms_archive') {
                    return $result;
                }
                $run = $fresh;
                $state = json_decode($fresh['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
            } while ($remaining > 0 && microtime(true) < $deadline);
        } finally { $this->archive_step_row_limit = null; }
        return $result;
    }

    private function measure(array &$state): bool
    {
        $remaining = $this->config->get_retention_worker_row_limit();
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        do {
            $cost = $this->statistics->advance($state, min(250, $remaining));
            if ($cost < 0) { return false; }
            $remaining -= max(1, $cost);
        } while ($state['progress']['phase'] !== 'done' && $remaining > 0 && microtime(true) < $deadline);
        return $state['progress']['phase'] === 'done';
    }

    private function live_step(array $run, array $state, string $lock): array
    {
        $source = $this->source_registry->get($run['source_key']);
        if (empty($run['enabled']) || $run['source_table'] !== $source['source_table'] || $run['cutoff_column'] !== $source['cutoff_column']
            || ($state['archive_scope'] ?? null) !== $this->archive_scope($run)) {
            throw new RuntimeException('sms_frozen_scope_changed');
        }
        if ($run['worker_phase'] === 'sms_correcting') { return $this->interrupt_correction($run, $state); }
        if (!in_array($run['worker_phase'], ['sms_statistics','sms_recheck','sms_correction','sms_remeasure','sms_archive'], true)) {
            throw new RuntimeException('sms_phase_invalid');
        }
        if (Kiwi_Retention_Sms_Statistics::reconcile_group_schema($state)) {
            if ($run['worker_phase'] === 'sms_statistics') {
                $state = array_replace($state, $this->statistics->new_measurement($state['groups'], $state['tolerance'],
                    $state['group_schema'], $state['group_definition_schema']));
                return $this->continue_with($run, $state, 'sms_statistics', ['gate_status' => 'pending']);
            }
            foreach ($state['groups'] as $id => $group) { $state['recheck_groups'][$id] = $group['key']; }
            return $this->start_recheck($run, $state);
        }
        if ((int) $run['worker_runs'] === 0) { $this->capture_growth($run, 'before_cleanup'); }
        if (!$state['groups']) {
            if ((int) $run['eligible_rows'] !== 0) { throw new RuntimeException('sms_eligible_groups_missing'); }
            return $this->complete($run, $state, $lock);
        }
        $inventory = $this->inventory_transition($run, $state);
        if ($inventory !== null) { return $inventory; }
        switch ($run['worker_phase']) {
            case 'sms_archive':
                if (!empty($state['recheck_groups'])) { return $this->start_recheck($run, $state); }
                return $this->archive($run, $state, $lock);
            case 'sms_recheck':
                return $this->review($run, $state);
            case 'sms_correction':
                return $this->correct($run, $state, $lock);
            case 'sms_remeasure':
                return $this->after($run, $state);
            case 'sms_statistics':
                break;
            default:
                throw new RuntimeException('sms_phase_invalid');
        }
        $done = $this->measure($state);
        if ($done) {
            $state['required_archive_paths'] = $state['progress']['files'] ?? [];
            $state['archive_basis'] = $state['progress']['archive_basis'] ?? null;
            $state['archive_target_existed'] = in_array($run['archive_db_path'], $state['required_archive_paths'], true);
            foreach ($state['groups'] as &$group) {
                $group['initial_mysql_baseline'] = $group['before']['mysql_baseline'];
            }
            unset($group);
            $state['progress'] = ['phase' => 'correct', 'cursor' => 0, 'groups' => array_keys($state['groups'])];
        }
        return $this->continue_with($run, $state, $done ? 'sms_correction' : 'sms_statistics');
    }

    /** Remember observed generations even across a resumed or targeted recheck. */
    private function inventory_transition(array $run, array $state, ?array $held_handles = null): ?array
    {
        if (!isset($state['required_archive_paths'])) { return null; }
        $required = $this->required_archive_paths($run, $state);
        $target = $run['archive_db_path'];
        $handles = $held_handles ?? [];
        try {
            $blocked = ($held_handles === null ? $this->lock_archives($required, $handles) : null)
                ?? $this->historical_block($required);
            $current = array_column($this->archive_service->list_archive_files(), 'path');
            if (array_diff($required, $current)) { return $this->wait_for_inventory($run, $state); }
            $basis = $blocked === null ? $this->current_archive_basis($current, $handles) : null;
            $basis_changed = $basis === null || ($state['archive_basis'] ?? null) !== $basis;
        } catch (Throwable $error) {
            return $this->wait_for_inventory($run, $state);
        } finally {
            if ($held_handles === null) { $this->release_archives($handles); }
        }
        if ($blocked !== null) { return $this->wait_for_inventory($run, $state, $blocked); }
        $added = array_diff($current, $required);
        if (isset($state['pending_archive']) || (int) $run['archived_rows'] > 0) {
            $added = array_diff($added, [$target]);
        }
        if ($added || $basis_changed || !empty($state['inventory_interrupted'])) {
            unset($state['inventory_interrupted']);
            $state['required_archive_paths'] = $current;
            // This is the next full measurement's anchor, never a release of the discarded findings.
            $state['archive_basis'] = $basis;
            $state['archive_target_existed'] = in_array($target, $current, true);
            foreach ($state['groups'] as $id => $group) { $state['recheck_groups'][$id] = $group['key']; }
            return $this->start_recheck($run, $state);
        }
        return null;
    }

    private function wait_for_inventory(array $run, array $state, string $reason = 'sms_archive_history_missing'): array
    {
        // Contention at any generation-lock boundary does not prove a changed or missing file.
        if ($reason === 'archive_lock_active') { return $this->audit_wait($run, $reason); }
        if (empty($state['inventory_interrupted'])) {
            $state['inventory_interrupted'] = true;
            $stored = $this->store_progress($run, $state, $run['worker_phase'],
                ['gate_status' => 'blocked', 'error_code' => $reason]);
            if ($stored === null) { return $this->audit_wait($run); }
            $run = $stored;
        }
        return $this->audit_wait($run, $reason);
    }

    /**
     * Called inside a separately authorized manual repair transaction, with the SMS source lock
     * held until commit. The repair and invalidation then become visible to the worker together.
     */
    public static function invalidate_group(Kiwi_Retention_Cleanup_Run_Repository $runs, array $key, string $lock): bool
    {
        global $wpdb;
        $source_key = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
        try {
            foreach (Kiwi_Sms_Body_Variant_Repository::SUMMARY_GROUP_COLUMNS as $column) {
                if (!is_string($key[$column] ?? null)) { return false; }
            }
            if (!$runs->owns_source_creation_lock($source_key, $lock)) { return false; }
            $connection = (int) $wpdb->get_var('SELECT IF(@@session.in_transaction=1,CONNECTION_ID(),0)');
            if ($connection < 1 || (string) $wpdb->last_error !== '') { return false; }
            $run = $runs->find_open_run_for_source($source_key);
            if ($run === null || !empty($run['dry_run'])) { return true; }
            $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
            Kiwi_Retention_Sms_Statistics::verify_group_schema($state);
            $id = Kiwi_Retention_Sms_Statistics::group_id($key);
            if (!isset($state['groups'][$id])) { return true; }
            $state['recheck_groups'][$id] = Kiwi_Retention_Sms_Statistics::group_key($key);
            $update = ['gate_results_json' => $state];
            $checkpoint = $runs->checkpoint_for_stored_run($run);
            $runs->update_run_transaction_checkpoint((int) $run['id'], $update, $checkpoint, $connection);
            $fresh = $runs->find_run_by_id((int) $run['id']);
            return $fresh !== null && $fresh['finished_at'] === null
                && $runs->checkpoint_for_stored_run($fresh) === $runs->checkpoint_after_update($update, $checkpoint)
                && (int) $wpdb->get_var('SELECT IF(@@session.in_transaction=1,CONNECTION_ID(),0)') === $connection
                && $runs->owns_source_creation_lock($source_key, $lock);
        } catch (Throwable $error) {
            return false;
        }
    }

    private function start_recheck(array $run, array $state): array
    {
        $selected = [];
        foreach ($state['recheck_groups'] as $id => $key) {
            if (Kiwi_Retention_Sms_Statistics::group_id($key) !== $id) { throw new RuntimeException('sms_recheck_key_invalid'); }
            if (!isset($state['groups'][$id])) {
                // A candidate can move group while the original ID and cutoff scope remain frozen.
                $state['groups'][$id] = ['key' => $key, 'eligible_rows' => 0];
            }
            $group = &$state['groups'][$id];
            if (isset($group['before'], $group['correction'], $group['after'])) {
                $group['reviews'][] = ['before' => $group['before'], 'correction' => $group['correction'], 'after' => $group['after']];
            }
            unset($group['before'], $group['correction'], $group['after']);
            $selected[$id] = $group;
            unset($group);
        }
        unset($state['recheck_groups']);
        $state['measurement'] = $this->statistics->new_measurement($selected, $state['tolerance'], $state['group_schema'], $state['group_definition_schema'] ?? null);
        $state['measurement']['progress']['archive_basis'] = $state['archive_basis'] ?? null;
        $state['progress'] = ['phase' => 'review'];
        return $this->continue_with($run, $state, 'sms_recheck', ['gate_status' => 'pending', 'error_code' => '', 'error_message' => '']);
    }

    private function review(array $run, array $state): array
    {
        if (!$this->measure($state['measurement'])) { return $this->continue_with($run, $state, 'sms_recheck'); }
        $selected = array_keys($state['measurement']['groups']);
        foreach ($state['measurement']['groups'] as $id => $group) {
            $state['groups'][$id]['before'] = $group['before'];
            if (!isset($state['groups'][$id]['initial_mysql_baseline'])) {
                $state['groups'][$id]['initial_mysql_baseline'] = $group['before']['mysql_baseline'];
            }
        }
        $state['archive_basis'] = $state['measurement']['progress']['archive_basis'] ?? null;
        unset($state['measurement']);
        $state['progress'] = ['phase' => 'correct', 'cursor' => 0, 'groups' => $selected];
        return $this->continue_with($run, $state, 'sms_correction');
    }

    private function correct(array $run, array $state, string $lock): array
    {
        $paths = $this->required_archive_paths($run, $state);
        $handles = [];
        try {
            $reason = $this->lock_archives($paths, $handles) ?? $this->historical_block($paths);
            if ($reason !== null) { return $this->wait_for_inventory($run, $state, $reason); }
            $transition = $this->inventory_transition($run, $state, $handles);
            if ($transition !== null) { return $transition; }
            return $this->apply_corrections($run, $state, $lock);
        } finally {
            $this->release_archives($handles);
        }
    }

    private function apply_corrections(array $run, array $state, string $lock): array
    {
        $progress = $state['progress'];
        if ($progress['phase'] !== 'correct' || !is_int($progress['cursor']) || !is_array($progress['groups'])) {
            throw new RuntimeException('sms_correction_cursor_invalid');
        }
        $limit = min(25, $this->config->get_retention_worker_row_limit());
        $batch = array_slice($progress['groups'], $progress['cursor'], $limit);
        if (!$batch) { throw new RuntimeException('sms_correction_groups_missing'); }
        // Persist the write intent first. If PHP exits mid-attempt, another invocation must not replay it.
        foreach ($batch as $id) {
            if (!isset($state['groups'][$id]['before'], $state['groups'][$id]['key'])
                || Kiwi_Retention_Sms_Statistics::group_id($state['groups'][$id]['key']) !== $id) {
                throw new RuntimeException('sms_correction_group_invalid');
            }
            $state['groups'][$id]['correction'] = ['status' => 'unconfirmed', 'reason' => 'correction_attempt_started'];
        }
        $state['progress']['in_flight'] = $batch;
        $reserved = $this->store_progress($run, $state, 'sms_correcting', []);
        if ($reserved === null) { return $this->audit_wait($run); }
        $repository = new Kiwi_Sms_Body_Variant_Repository();
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        foreach ($batch as $id) {
            Kiwi_Retention_Sms_Statistics::verify_group_schema($state);
            $group = &$state['groups'][$id];
            if (isset($state['recheck_groups'][$id])) {
                $group['correction'] = ['status' => 'skipped', 'reason' => 'group_basis_changed'];
            } else {
                try {
                    $group['correction'] = $repository->correct_summary_counters($group['key'], $group['before'], $lock);
                } catch (Throwable $error) {
                    $group['correction'] = ['status' => 'failed', 'reason' => 'summary_correction_failed'];
                }
            }
            unset($group);
            ++$state['progress']['cursor'];
            if (microtime(true) >= $deadline) { break; }
        }
        unset($state['progress']['in_flight']);
        if ($state['progress']['cursor'] < count($progress['groups'])) {
            return $this->continue_with($reserved, $state, 'sms_correction');
        }
        $selected = array_intersect_key($state['groups'], array_flip($progress['groups']));
        $state['measurement'] = $this->statistics->new_measurement($selected, $state['tolerance'], $state['group_schema'], $state['group_definition_schema'] ?? null);
        $state['measurement']['progress']['archive_basis'] = $state['archive_basis'] ?? null;
        $state['progress'] = ['phase' => 'remeasure'];
        return $this->continue_with($reserved, $state, 'sms_remeasure');
    }

    private function interrupt_correction(array $run, array $state): array
    {
        foreach ($state['progress']['in_flight'] ?? [] as $id) {
            $state['groups'][$id]['correction'] = ['status' => 'unconfirmed', 'reason' => 'correction_interrupted'];
        }
        $stored = $this->store_progress($run, $state, 'sms_interrupted', ['status' => 'failed', 'gate_status' => 'blocked',
            'error_code' => 'sms_correction_interrupted', 'finished_at' => $this->current_time_mysql()]);
        return $stored === null ? $this->audit_wait($run) : ['success' => false, 'run_id' => $run['run_id'],
            'status' => 'failed', 'error_code' => 'sms_correction_interrupted'];
    }

    private function after(array $run, array $state): array
    {
        if (!$this->measure($state['measurement'])) {
            return $this->continue_with($run, $state, 'sms_remeasure');
        }
        foreach ($state['measurement']['groups'] as $id => $group) {
            $state['groups'][$id]['after'] = $group['before'];
        }
        $state['pending_group_events'] = array_values(array_unique(array_merge(
            $state['pending_group_events'] ?? [], array_keys($state['measurement']['groups'])
        )));
        $observed = $state['measurement']['progress']['files'] ?? [];
        $state['archive_basis'] = $state['measurement']['progress']['archive_basis'] ?? null;
        $state['required_archive_paths'] = array_values(array_unique(array_merge($state['required_archive_paths'] ?? [], $observed)));
        $state['archive_target_existed'] = !empty($state['archive_target_existed']) || in_array($run['archive_db_path'], $observed, true);
        unset($state['measurement']);
        $state['progress'] = ['phase' => 'released'];
        return $this->continue_with($run, $state, 'sms_archive', ['gate_status' => $this->release_status($state['groups'])]);
    }

    private function archive(array $run, array $state, string $lock): array
    {
        if ($state['progress']['phase'] !== 'released') { throw new RuntimeException('sms_group_release_missing'); }
        foreach ($state['groups'] as $id => $group) {
            if ($id !== Kiwi_Retention_Sms_Statistics::group_id($group['key']) || !isset($group['before'], $group['correction'], $group['after']['status'])) {
                throw new RuntimeException('sms_group_release_missing');
            }
        }
        if (!empty($state['pending_group_events'])) {
            $stored = $this->report_groups($run, $state, $lock);
            if ($stored === null) { return $this->audit_wait($run); }
            $run = $stored;
            if (!empty($state['pending_group_events'])) { return $this->scheduled($run); }
        }
        if ($this->release_status($state['groups']) === 'blocked' && empty($state['pending_archive'])) {
            return $this->complete($run, $state, $lock);
        }
        $batches = new Kiwi_Retention_Sms_Archive_Batches($this->config, $this->source_registry, $this->run_repository,
            $this->archive_service, $this->operational_event_service, $this->archive_lock, $this->corruption_safety_gate, $this->health_store);
        $result = $batches->advance($run, min(500, $this->config->get_retention_worker_row_limit(), $this->archive_step_row_limit ?? PHP_INT_MAX), $lock);
        if ($result['status'] === 'recheck' || !empty($result['history_blocked'])) {
            $fresh = $this->run_repository->find_run_by_id((int) $run['id']);
            if (!$fresh || $fresh['finished_at'] !== null || $fresh['worker_phase'] !== 'sms_archive') { return $this->audit_wait($run); }
            $state = json_decode($fresh['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!empty($result['history_blocked'])) {
                return $this->wait_for_inventory($fresh, $state, $result['reason']);
            }
            foreach ($result['groups'] ?? [$result['group']] as $key) {
                $state['recheck_groups'][Kiwi_Retention_Sms_Statistics::group_id($key)] = $key;
            }
            return $this->start_recheck($fresh, $state);
        }
        if ($result['status'] === 'failed') {
            if (($result['reason'] ?? '') === 'sms_archive_receipt_invalid') { return $this->block_receipt($run, $lock); }
            return $this->audit_wait($run, $result['reason'] ?? 'sms_package_failed');
        }
        if (in_array($result['status'], ['more', 'wait'], true)) {
            return $this->scheduled($run, $result['reason'] ?? '');
        }
        if ($result['status'] !== 'done') { throw new RuntimeException('sms_archive_result_unknown'); }
        // A package owns its own archive/delete checkpoints. Finalize only the state read back after it.
        $fresh = $this->run_repository->find_run_by_id((int) $run['id']);
        if (!$fresh || $fresh['finished_at'] !== null || $fresh['worker_phase'] !== 'sms_archive') { return $this->audit_wait($run); }
        $state = json_decode($fresh['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
        if (($state['archive_scope'] ?? null) !== $this->archive_scope($fresh)
            || ($state['progress']['phase'] ?? '') !== 'released' || !empty($state['recheck_groups']) || !empty($state['pending_archive'])) {
            return $this->audit_wait($fresh);
        }
        return $this->complete($fresh, $state, $lock);
    }

    private function group_incidents(string $lock): Kiwi_Retention_Sms_Group_Incidents
    {
        global $wpdb;
        $connection = $wpdb->get_var($wpdb->prepare('SELECT IF(IS_USED_LOCK(%s)=CONNECTION_ID(),CONNECTION_ID(),0)', $lock));
        $guard = new Kiwi_Database_Lock_Guard($lock, (int) $connection);
        return new Kiwi_Retention_Sms_Group_Incidents($this->operational_event_service, $this->run_repository, $guard);
    }

    /** A pending report survives a crash between confirming the group and attempting its separate incident. */
    private function report_groups(array $run, array &$state, string $lock): ?array
    {
        try {
            $reporter = $this->group_incidents($lock);
        } catch (Throwable $error) {
            return null;
        }
        $limit = min(25, $this->config->get_retention_worker_row_limit());
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        $attempted = 0;
        foreach (array_slice($state['pending_group_events'], 0, $limit) as $id) {
            try {
                $reporter->report($id, $state['groups'][$id], $run['run_id']);
            } catch (Throwable $error) {
                // The saved finding remains authoritative. The next regular run evaluates the group again.
            }
            ++$attempted;
            if (microtime(true) >= $deadline) { break; }
        }
        $state['pending_group_events'] = array_slice($state['pending_group_events'], $attempted);
        if (!$state['pending_group_events']) { unset($state['pending_group_events']); }
        if (!$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)) { return null; }
        return $this->store_progress($run, $state, 'sms_archive', []);
    }

    private function complete(array $run, array $state, string $lock): array
    {
        try {
            $next = $this->group_incidents($lock)->retry_open($run, $state, (int) ($state['open_incident_cursor'] ?? 0),
                min(25, $this->config->get_retention_worker_row_limit()), microtime(true) + $this->config->get_retention_worker_time_limit_seconds());
        } catch (Throwable $error) { $next = null; }
        if (!$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)) { return $this->audit_wait($run); }
        if ($next !== null) {
            $state['open_incident_cursor'] = $next;
            return $this->continue_with($run, $state, $run['worker_phase']);
        }
        unset($state['open_incident_cursor']);
        $fields = ['status' => 'completed', 'gate_status' => $this->release_status($state['groups']),
            'finished_at' => $this->current_time_mysql(), 'error_code' => '', 'error_message' => '',
            'archive_integrity_check' => (int) $run['archived_rows'] > 0 ? 'receipt_verified_external_health_deferred' : ''];
        try { $this->capture_growth($run, 'after_cleanup'); }
        catch (Throwable $error) {
            $fields['error_code'] = 'snapshot_after_failed';
            $fields['error_message'] = 'Retention cleanup completed, but the after-cleanup growth snapshot could not be persisted.';
        }
        if (!$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)) { return $this->audit_wait($run); }
        $stored = $this->store_progress($run, $state, 'completed', $fields);
        if ($stored === null) { return $this->audit_wait($run); }
        $this->record_timeout_recovery((int) $stored['id'], $stored, $stored['source_key']);
        return ['success' => true, 'run_id' => $run['run_id'], 'status' => 'completed', 'worker_phase' => 'completed',
            'error_code' => $stored['error_code'], 'error_message' => $stored['error_message']];
    }

    /** A durable receipt incident remains a stop even if its first audit-block acknowledgement failed. */
    private function receipt_block_guard(array $run, string $lock): ?array
    {
        if ($run['status'] === 'blocked') { return $this->blocked_receipt_result($run); }
        if (!empty($run['dry_run']) || empty($run['archive_batch_id'])) { return null; }
        $incidents = $this->operational_event_service->get_open_incidents(['area' => 'retention',
            'event_type' => 'retention_archive_receipt_invalid', 'reference_type' => 'retention_cleanup_run',
            'reference_id' => $run['run_id']], 1);
        if ($incidents === null) { return $this->audit_wait($run, 'sms_receipt_incident_lookup_failed'); }
        return $incidents ? $this->block_receipt($run, $lock) : null;
    }

    private function block_receipt(array $run, string $lock): array
    {
        $fresh = $this->run_repository->find_run_by_id((int) $run['id']);
        if (!$fresh || $fresh['finished_at'] !== null || $this->archive_scope($fresh) !== $this->archive_scope($run)
            || $fresh['source_key'] !== $run['source_key'] || $fresh['source_table'] !== $run['source_table']
            || $fresh['cutoff_column'] !== $run['cutoff_column'] || (int) $fresh['dry_run'] !== 0 || (int) $fresh['enabled'] !== 1
            || !$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)) { return $this->audit_wait($run); }
        if ($fresh['status'] === 'blocked') { return $this->blocked_receipt_result($fresh); }
        $saved = $this->record_invalid_receipt_incident($fresh, $fresh['archive_db_path'], 'sms_archive_receipt_invalid');
        $stored = $this->persist_checkpoint($fresh, ['status' => 'blocked', 'worker_phase' => 'receipt_blocked',
            'archive_integrity_check' => 'receipt_invalid', 'worker_last_finished_at' => $this->current_time_mysql(),
            'error_code' => $saved ? 'archive_receipt_verification_failed' : 'archive_receipt_incident_persist_failed',
            'error_message' => 'Persisted SMS archive receipt verification failed; cleanup requires controlled recovery.']);
        return $stored === null ? $this->audit_wait($fresh) : $this->blocked_receipt_result($stored, false);
    }

    private function blocked_receipt_result(array $run, bool $retry_incident = true): array
    {
        if ($retry_incident && $run['error_code'] === 'archive_receipt_incident_persist_failed'
            && $this->record_invalid_receipt_incident($run, $run['archive_db_path'], 'sms_archive_receipt_invalid')) {
            $run = $this->persist_checkpoint($run, ['error_code' => 'archive_receipt_verification_failed']) ?? $run;
        }
        return ['success' => false, 'run_id' => $run['run_id'], 'status' => 'blocked',
            'worker_phase' => $run['worker_phase'], 'error_code' => $run['error_code'], 'error_message' => $run['error_message']];
    }

    private function release_status(array $groups): string
    {
        $passed = 0;
        foreach ($groups as $group) {
            if (($group['after']['status'] ?? '') === 'passed') { ++$passed; }
        }
        if ($passed === count($groups)) { return 'passed'; }
        return $passed === 0 ? 'blocked' : 'partial';
    }

    private function continue_with(array $run, array $state, string $phase, array $fields = []): array
    {
        $stored = $this->store_progress($run, $state, $phase, $fields);
        return $stored !== null ? $this->scheduled($stored) : $this->audit_wait($run);
    }

    private function store_progress(array $run, array $state, string $phase, array $fields): ?array
    {
        $json = array_key_exists('gate_results_json', $fields) ? $fields['gate_results_json'] : wp_json_encode($state);
        if (!is_string($json) || $json === '') { return null; }
        $update = $fields + ['gate_results_json' => $json, 'worker_runs' => (int) $run['worker_runs'] + 1,
            'worker_last_finished_at' => $this->current_time_mysql(), 'status' => 'running', 'worker_phase' => $phase];
        return $this->persist_checkpoint($run, $update);
    }

    private function persist_checkpoint(array $run, array $update): ?array
    {
        global $wpdb;
        if ($this->active_source_lock !== null
            && ((string)$wpdb->get_var('SELECT CONNECTION_ID()') !== $this->active_connection
                || !$this->run_repository->owns_source_creation_lock($run['source_key'], $this->active_source_lock))) {
            return null;
        }
        $prior = $this->run_repository->checkpoint_for_stored_run($run);
        $expected = $this->run_repository->checkpoint_after_update($update, $prior);
        try {
            $this->run_repository->update_run_checkpoint((int) $run['id'], $update, $prior);
        } catch (Throwable $error) {
            // The database may have committed an update whose acknowledgement was lost.
        }
        try {
            $stored = $this->run_repository->find_run_by_id((int) $run['id']);
        } catch (Throwable $error) {
            return null;
        }
        if (!$stored || $this->run_repository->checkpoint_for_stored_run($stored) !== $expected
            || $this->archive_scope($stored) !== $this->archive_scope($run)
            || $stored['source_key'] !== $run['source_key'] || $stored['source_table'] !== $run['source_table']
            || $stored['worker_phase'] !== ($update['worker_phase'] ?? $run['worker_phase'])
            || $stored['status'] !== ($update['status'] ?? $run['status'])
            || ($stored['finished_at'] ?? null) !== ($update['finished_at'] ?? ($run['finished_at'] ?? null))
            || $stored['gate_status'] !== ($update['gate_status'] ?? $run['gate_status'])
            || (isset($update['worker_last_started_at']) && $stored['worker_last_started_at'] !== $update['worker_last_started_at'])) {
            return null;
        }
        return $stored;
    }

    private function audit_wait(array $run, string $reason = 'sms_audit_unconfirmed'): array
    {
        return ['success' => false, 'status' => 'blocked', 'error_code' => $reason]
            + $this->scheduled($run);
    }

    private function retry_start(string $trigger, string $reason): array
    {
        return $this->scheduled([], $reason) + ['retry_source' => true, 'triggered_by' => $this->normalize_triggered_by($trigger)];
    }

    private function scheduled(array $run, string $reason = ''): array
    {
        return ['success' => true, 'run_id' => $run['run_id'] ?? '', 'status' => $run['status'] ?? 'pending',
            'worker_phase' => $run['worker_phase'] ?? 'sms_statistics',
            'schedule_worker' => true, 'reschedule_delay_seconds' => $this->config->get_retention_worker_reschedule_delay_seconds(),
            'error_code' => $reason];
    }
}

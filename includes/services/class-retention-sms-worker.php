<?php

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-retention-sms-worker-support.php';

/** One source-owned run freezes its cutoff, candidate ceiling and settings at admission. */
class Kiwi_Retention_Sms_Worker extends Kiwi_Retention_Sms_Worker_Support
{
    private $active_source_lock;
    private $active_connection;
    private $snapshots;

    public function __construct(Kiwi_Config $config,
        Kiwi_Retention_Source_Registry $registry, Kiwi_Retention_Cleanup_Run_Repository $runs,
        Kiwi_Retention_Sqlite_Archive_Service $archives, Kiwi_Operational_Event_Service $events,
        Kiwi_Retention_Archive_Lock $archive_lock, Kiwi_Retention_Corruption_Safety_Gate_Coordinator $gate,
        Kiwi_Retention_Archive_Health_Store $health, Kiwi_Retention_Table_Growth_Snapshot_Repository $snapshots)
    {
        parent::__construct($config, $registry, $runs, $archives, $events, $archive_lock, $gate, $health);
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
            $open = $this->run_repository->find_open_run_for_source($source_key);
            if ($open !== null) {
                if ($open['gate_status'] !== 'not_required') { return $this->previous_version_open($open); }
                return $this->receipt_block_guard($open, $lock) ?? $this->scheduled($open);
            }
            if (!$this->mark_stale_runs($source_key)) {
                return $this->retry_start($triggered_by, 'stale_run_detection_failed');
            }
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
        $run['archive_db_path'] = $this->archive_service->resolve_archive_db_path();
        $run['gate_results_json'] = ['archive_scan_cursor' => 0];
        if (is_file($run['archive_db_path'])) { $run['gate_results_json']['archive_target_existed'] = true; }
        $run['worker_phase'] = 'sms_archive';
        $run['status'] = 'pending';
        $run['gate_status'] = 'not_required';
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
            if ($run['gate_status'] !== 'not_required') { return $this->previous_version_open($run); }
            $blocked = $this->receipt_block_guard($run, $lock);
            if ($blocked !== null) { return $blocked; }
            if (!$this->is_archive_run($run)) { return $this->audit_wait($run, 'sms_run_evidence_failed'); }
            $this->set_worker_lock($key);
            $worker_lock = true;
            $started = $this->persist_checkpoint($run, ['worker_last_started_at' => $this->current_time_mysql()]);
            if ($started === null || !$this->run_repository->owns_source_creation_lock($key, $lock)) {
                return $this->audit_wait($run, 'sms_start_audit_unconfirmed');
            }
            $run = $started;
            return $this->archive_with_budget($run, $lock);
        } catch (Throwable $error) {
            return isset($run['id']) ? $this->audit_wait($run, 'sms_run_evidence_failed')
                : $this->scheduled([], 'sms_audit_read_failed');
        } finally {
            $this->active_source_lock = $this->active_connection = null;
            if ($worker_lock) { $this->clear_worker_lock($key); }
            if (is_string($lock)) { $this->run_repository->release_source_creation_lock($lock); }
        }
    }

    private function is_archive_run(array $run): bool
    {
        $source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
        return $run['source_key'] === $source['source_key'] && $run['source_table'] === $source['source_table']
            && $run['cutoff_column'] === $source['cutoff_column']
            && $run['gate_status'] === 'not_required' && $run['worker_phase'] === 'sms_archive'
            && in_array($run['status'], ['pending', 'running', 'partial'], true) && $run['finished_at'] === null
            && (int) $run['enabled'] === 1 && (int) $run['dry_run'] === 0;
    }

    /** Advance guarded package steps within the existing row-action and time allowances. */
    private function archive_with_budget(array $run, string $lock): array
    {
        if ((int) $run['worker_runs'] === 0) { $this->capture_growth($run, 'before_cleanup'); }
        $batches = new Kiwi_Retention_Sms_Archive_Batches($this->config, $this->source_registry, $this->run_repository,
            $this->archive_service, $this->operational_event_service, $this->archive_lock, $this->corruption_safety_gate, $this->health_store);
        $remaining = $this->config->get_retention_worker_row_limit();
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        $reason = '';
        $progressed = false;
        while ($remaining > 0 && microtime(true) < $deadline) {
            $result = $batches->advance($run, $remaining, $lock);
            $reason = $result['reason'] ?? '';
            if ($result['status'] === 'failed') {
                return $reason === 'sms_archive_receipt_invalid' ? $this->block_receipt($run, $lock)
                    : $this->audit_wait($run, $reason ?: 'sms_package_failed');
            }
            if ($result['status'] === 'wait') { break; }
            if (!in_array($result['status'], ['more', 'done'], true)) { return $this->audit_wait($run); }
            $fresh = $this->run_repository->find_run_by_id((int) $run['id']);
            if ($fresh === null || !$this->is_archive_run($fresh) || $this->archive_scope($fresh) !== $this->archive_scope($run)
                || !$this->run_repository->owns_source_creation_lock($run['source_key'], $lock)) {
                return $this->audit_wait($run);
            }
            $row_actions = $result['processed_rows'] ?? 0;
            $archived = (int) $fresh['archived_rows'] - (int) $run['archived_rows'];
            $deleted = (int) $fresh['deleted_rows'] - (int) $run['deleted_rows'];
            if ($archived < 0 || $deleted < 0 || $archived + $deleted > $row_actions || $row_actions > $remaining) {
                return $this->audit_wait($run);
            }
            $run = $fresh;
            if ($result['status'] === 'done') {
                $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($state) || array_key_exists('pending_archive', $state)) { return $this->audit_wait($run); }
                unset($state['archive_target_existed']);
                return $this->complete($run, $state, $lock);
            }
            $progressed = true;
            if ($row_actions === 0) { break; }
            $remaining -= $row_actions;
        }
        if ($progressed) {
            $stored = $this->persist_checkpoint($run, [
                'status' => 'running', 'worker_runs' => (int) $run['worker_runs'] + 1,
                'worker_last_finished_at' => $this->current_time_mysql(),
            ]);
            if ($stored === null) { return $this->audit_wait($run); }
            $run = $stored;
        }
        return $this->scheduled($run, $reason);
    }

    private function complete(array $run, array $state, string $lock): array
    {
        $fields = ['status' => 'completed',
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

    private function previous_version_open(array $run): array
    {
        return ['success' => false, 'run_id' => $run['run_id'], 'status' => $run['status'],
            'worker_phase' => $run['worker_phase'], 'error_code' => 'sms_previous_version_open',
            'error_message' => 'The SMS run was started by the previous version and must be reviewed before switching.'];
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
            'worker_phase' => $run['worker_phase'] ?? 'sms_archive',
            'schedule_worker' => true, 'reschedule_delay_seconds' => $this->config->get_retention_worker_reschedule_delay_seconds(),
            'error_code' => $reason];
    }
}

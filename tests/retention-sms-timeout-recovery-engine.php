<?php

require __DIR__ . '/retention-sms-test-support.php';

class Sms_Timeout_Test_Runs extends Sms_Retention_Test_Runs
{
    public $unconfirm_completion = false;
    public function find_run_by_id(int $id): ?array
    {
        $row = parent::find_run_by_id($id);
        if ($this->unconfirm_completion && ($row['status'] ?? '') === 'completed') {
            $this->unconfirm_completion = false;
            throw new RuntimeException('controlled_final_audit_read_failure');
        }
        return $row;
    }
}

class Sms_Timeout_Test_Events extends Kiwi_Operational_Event_Service
{
    public $throw_recovery = false;
    public function record_recovery(array $event): bool
    {
        if ($this->throw_recovery) { throw new RuntimeException('controlled_event_service_failure'); }
        return parent::record_recovery($event);
    }
}

$root = sys_get_temp_dir() . '/kiwi-test-sms-timeout-' . bin2hex(random_bytes(8));
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/sqlite/*') ?: [] as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
    if (is_dir($root . '/sqlite')) { rmdir($root . '/sqlite'); }
    if (is_dir($root)) { rmdir($root); }
});
sms_test_create_tables();
$key = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$GLOBALS['retention_test_options']['kiwi_retention_settings'] = [$key => [
    'enabled'=>false, 'dry_run'=>false, 'retention_days'=>90,
]];
$config = new Sms_Retention_Test_Config(); $config->root = $root; $config->rows = 3;
$runs = new Sms_Timeout_Test_Runs();
$events = new Sms_Timeout_Test_Events();
$service = new Kiwi_Retention_Cleanup_Service($config, new Kiwi_Retention_Source_Registry(), $runs,
    new Kiwi_Retention_Table_Growth_Snapshot_Repository(), new Kiwi_Retention_Sqlite_Archive_Service($config), null, $events);
$plugin = new Sms_Retention_Test_Plugin($service);
$start = static function () use ($plugin, $key, $runs, $wpdb): array {
    $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $result['run_id']), ARRAY_A);
};
$last = [];
$step = static function (array $run) use ($plugin, $key, $runs, &$last): array {
    $last = $plugin->run_retention_cleanup_worker($key);
    return $runs->find_run_by_id((int) $run['id']);
};
$until = static function (array $run, callable $condition) use ($step): array {
    for ($i = 0; $i < 100; ++$i) {
        if ($condition($run)) { return $run; }
        if ($run['finished_at'] !== null) { break; }
        $run = $step($run);
    }
    throw new RuntimeException('SMS timeout fixture stopped before its expected checkpoint');
};
$finish = static fn(array $run): array => $until($run, static fn(array $row): bool => $row['finished_at'] !== null);
$event_table = (new Kiwi_Operational_Event_Repository())->get_table_name();
$history = static fn(): array => $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$event_table} WHERE correlation_key=%s ORDER BY id", 'retention_' . $key), ARRAY_A);
$actions = static fn(): array => array_column($history(), 'lifecycle_action');
$raise = static function (string $id) use ($events, $key): void {
    et_check($events->record_failure(['area'=>'retention', 'severity'=>'error', 'event_type'=>'retention_cleanup_timeout',
        'correlation_key'=>'retention_' . $key, 'idempotency_key'=>$id, 'reference_type'=>'retention_cleanup_run',
        'reference_id'=>$id, 'message'=>'Controlled stale SMS run']), 'The fixture persists a new timeout lifecycle');
};
$old_id = $runs->create_run(['run_id'=>'old_stale_sms', 'source_key'=>$key, 'source_table'=>$source['source_table'],
    'status'=>'skipped', 'enabled'=>1, 'dry_run'=>0, 'worker_phase'=>'lock_skipped',
    'started_at'=>'2026-10-12 09:00:00', 'updated_at'=>'2026-10-12 09:00:00']);
$disabled = $start();
$old = $runs->find_run_by_id($old_id);
et_check($old['status'] === 'failed' && $old['finished_at'] !== null && $actions() === ['raised']
    && $disabled['status'] === 'skipped', 'Real stale detection raises the timeout; a disabled start cannot resolve it');
$original_event = $history()[0];
$GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['enabled'] = true;
$GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['dry_run'] = true;
$preview = $finish($start());
et_check($preview['status'] === 'completed' && $actions() === ['raised'], 'A completed dry-run leaves the timeout open');
$group = ['landing_key'=>'timeout-test', 'service_key'=>'sms', 'variant_key'=>'bare_id', 'seed'=>'', 'allocation_version'=>'v1'];
$original = static function (int $id, string $created) use ($source, $group): void {
    et_full_row($source, $group + ['id'=>$id, 'created_at'=>$created, 'updated_at'=>$created,
        'transaction_id'=>'timeout_txn_' . $id, 'visible_token'=>'TimeoutCode' . $id]);
};
$original(1, '2026-01-01 00:00:00');
$original(2, '2026-10-01 00:00:00');
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$wpdb->insert($summary, $group + ['assignments'=>2, 'created_at'=>'2026-01-01', 'updated_at'=>'2026-10-01']);
$GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['dry_run'] = false;
$failed = $start();
$wpdb->update($runs->get_table_name(), ['gate_results_json'=>'not-json'], ['id'=>$failed['id']]);
$waiting = $step($failed);
et_check($waiting['finished_at'] === null && (int) $waiting['deleted_rows'] === 0
    && ($last['error_code'] ?? '') === 'sms_archive_batch_failed' && $actions() === ['raised'],
    'A real worker with unreadable progress waits on the same audit without resolving the timeout');
$runs->update_run((int) $failed['id'], ['gate_results_json'=>$failed['gate_results_json']]);

$pending = $start();
et_check($pending['status'] === 'pending' && $actions() === ['raised'], 'Admission and queued continuation are not recovery');
$audit = $runs->get_table_name();
$wpdb->pdo->exec("CREATE TRIGGER timeout_audit_fault BEFORE UPDATE ON {$audit} FOR EACH ROW BEGIN
    IF NEW.status='completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled final audit failure'; END IF; END");
$held = $until($pending, static function (array $row) use (&$last): bool {
    return ($last['error_code'] ?? '') === 'sms_audit_unconfirmed';
});
et_check($held['finished_at'] === null && $actions() === ['raised'], 'An unpersisted final audit cannot resolve the timeout');
$wpdb->pdo->exec('DROP TRIGGER timeout_audit_fault');
$runs->unconfirm_completion = true;
$unconfirmed = $step($held);
et_check($unconfirmed['status'] === 'completed' && empty($last['success']) && $actions() === ['raised']
    && (int) $unconfirmed['deleted_rows'] === 1, 'Even a committed completion needs confirmed readback before recovery');

$original(3, '2026-01-02 00:00:00');
$wpdb->update($summary, ['assignments'=>3], $group);
$success = $finish($start());
$entries = $history();
et_check($success['status'] === 'completed' && (int) $success['deleted_rows'] === 1 && $actions() === ['raised', 'resolved'],
    'A confirmed real archive/delete completion resolves the old source timeout');
$recovery = $entries[1];
$context = json_decode($recovery['context_json'], true, 512, JSON_THROW_ON_ERROR);
et_check($recovery['event_type'] === 'retention_cleanup_timeout' && $recovery['reference_type'] === 'retention_cleanup_run'
    && $recovery['reference_id'] === $success['run_id'] && $recovery['severity'] === 'info'
    && $context['audit_id'] === (int) $success['id'] && $context['source_key'] === $key
    && $context['worker_phase'] === 'completed', 'Recovery carries the confirmed successful run and compact source audit context');
et_check((new Kiwi_Operational_Event_Repository())->get_open_incidents(['event_type'=>'retention_cleanup_timeout']) === [],
    'The timeout disappears from the actual open-incident read');
$plugin->run_retention_cleanup_worker($key);
$noop = $finish($start());
et_check((int) $noop['deleted_rows'] === 0 && $actions() === ['raised', 'resolved'],
    'A repeated worker and later zero-candidate success append no duplicate resolution');
et_check($runs->find_run_by_id($old_id) === $old && $history()[0] === $original_event,
    'Recovery never rewrites the failed run or original immutable failure event');

$raise('new_timeout_after_recovery');
$original(4, '2026-01-03 00:00:00');
$wpdb->update($summary, ['assignments'=>4], $group);
$wpdb->pdo->exec("CREATE TRIGGER timeout_event_fault BEFORE INSERT ON {$event_table} FOR EACH ROW BEGIN
    IF NEW.event_type='retention_cleanup_timeout' AND NEW.lifecycle_action='resolved'
    THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled event failure'; END IF; END");
$lost = $finish($start());
et_check($lost['status'] === 'completed' && !empty($last['success']) && (int) $lost['deleted_rows'] === 1
    && $actions() === ['raised', 'resolved', 'raised'], 'A real event-insert failure does not invalidate completed cleanup');
$wpdb->pdo->exec('DROP TRIGGER timeout_event_fault');
$retry = $finish($start());
et_check((int) $retry['deleted_rows'] === 0 && $actions() === ['raised', 'resolved', 'raised', 'resolved']
    && $history()[3]['reference_id'] === $retry['run_id'], 'The next natural-style zero-candidate success retries recovery of the new timeout');
$raise('timeout_service_exception');
$events->throw_recovery = true;
$contained = $finish($start());
et_check($contained['status'] === 'completed' && !empty($last['success'])
    && $actions() === ['raised', 'resolved', 'raised', 'resolved', 'raised'], 'An unexpected event-service exception cannot rewrite a confirmed completion as failed');
$events->throw_recovery = false;
$finish($start());
et_check($actions() === ['raised', 'resolved', 'raised', 'resolved', 'raised', 'resolved'],
    'A later regular success resolves the incident after an event-service exception');
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

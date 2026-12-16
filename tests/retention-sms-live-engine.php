<?php

// Public schedule/worker checks with an isolated MariaDB and a real annual SQLite archive.
foreach (['repositories/class-sms-body-variant-repository.php', 'repositories/class-sales-repository.php',
    'repositories/class-nth-event-repository.php', 'repositories/class-nth-flow-transaction-repository.php',
    'providers/nth/class-nth-premium-sms-normalizer.php', 'providers/nth/class-nth-sms-sale-evidence.php',
    'services/class-sms-body-variant-service.php'] as $file) {
    require_once ABSPATH . 'includes/' . $file;
}
$root = sys_get_temp_dir() . '/kiwi-test-sms-live-' . bin2hex(random_bytes(8));
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/sqlite/*') ?: [] as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
    if (is_dir($root . '/sqlite')) { rmdir($root . '/sqlite'); }
    if (is_dir($root)) { rmdir($root); }
});
define('KIWI_RETENTION_ARCHIVE_ROOT', $root);
define('KIWI_RETENTION_WORKER_ROW_LIMIT', ($argv[1] ?? '') === '--sms-scheduling' ? 1 : 3);
$key = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$originals = new Kiwi_Sms_Body_Variant_Repository();
$runs = new Kiwi_Retention_Cleanup_Run_Repository();
$snapshots = new Kiwi_Retention_Table_Growth_Snapshot_Repository();
et_create_health_options();
foreach ([$originals, $runs, $snapshots, new Kiwi_Nth_Event_Repository(), new Kiwi_Nth_Flow_Transaction_Repository(),
    new Kiwi_Sales_Repository(), new Kiwi_Operational_Event_Repository()] as $repository) {
    $repository->create_table();
}
$plugin = new class extends Kiwi_Plugin {
    public function __construct() {}
    protected function log_retention_cleanup(string $message): void {}
};
$GLOBALS['retention_test_options']['kiwi_retention_settings'] = [$key => ['enabled'=>true,'dry_run'=>false,'retention_days'=>90]];
$start = static function () use ($plugin, $key, $runs, $wpdb): array {
    $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    if (empty($result['run_id'])) { throw new RuntimeException('Missing live run: ' . json_encode($result)); }
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $result['run_id']), ARRAY_A);
};
$step = static function (array $run) use ($plugin, $key, $runs): array {
    $GLOBALS['sms_live_last_step'] = $plugin->run_retention_cleanup_worker($key);
    return $runs->find_run_by_id((int) $run['id']);
};
$until = static function (array $run, callable $condition) use ($step): array {
    for ($i = 0; $i < 200; ++$i) {
        if ($condition($run)) { return $run; }
        if ($run['finished_at'] !== null) { break; }
        $run = $step($run);
    }
    throw new RuntimeException('Live run stopped before its expected checkpoint: ' . json_encode([$run['status'], $run['worker_phase'],
        $run['error_code'], $GLOBALS['sms_live_last_step'] ?? []]));
};
if (($argv[1] ?? '') === '--sms-parity') {
    require __DIR__ . '/retention-sms-parity-engine.php';
    return;
}
if (($argv[1] ?? '') === '--sms-heartbeat') {
    require __DIR__ . '/retention-sms-heartbeat-engine.php';
    return;
}
if (($argv[1] ?? '') === '--sms-recovery') {
    require __DIR__ . '/retention-sms-recovery-engine.php';
    return;
}
if (($argv[1] ?? '') === '--sms-scheduling') {
    require __DIR__ . '/retention-sms-scheduling-engine.php';
    return;
}

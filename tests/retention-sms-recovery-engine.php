<?php

// Re-enter through the daily scheduler after a missing continuation, using real InnoDB audits.
foreach (['pending', 'running', 'partial'] as $status) {
    $wpdb->pdo->exec('DELETE FROM ' . $runs->get_table_name());
    $GLOBALS['engagement_test_cron'] = [];
    $GLOBALS['engagement_test_transients'] = [];
    $id = $runs->create_run([
        'run_id' => 'recovery_' . $status, 'source_key' => $key, 'source_table' => $source['source_table'],
        'status' => $status, 'enabled' => 1, 'dry_run' => 0, 'gate_status' => 'not_required',
        'started_at' => '2026-10-12 09:00:00', 'updated_at' => '2026-10-12 10:00:00',
        'worker_phase' => 'sms_archive', 'cutoff_column' => 'created_at', 'cutoff_value' => '2026-07-14 00:00:00',
        'target_max_primary_key' => 0, 'archive_db_path' => $root . '/sqlite/kiwi_retention_archive_2026.sqlite',
        'gate_results_json' => ['archive_scan_cursor' => 0],
    ]);
    $before = $runs->find_run_by_id($id);
    $plugin->run_retention_cleanup_scheduler_daily();
    $after = $runs->find_run_by_id($id);
    $open = $runs->find_open_run_for_source($key);
    et_check($after === $before && $open !== null && (int) $open['id'] === $id
        && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) !== false,
        'The daily scheduler preserves and wakes the same Variant 2 SMS run with status ' . $status);
}

foreach (['sms_statistics', 'sms_recheck', 'sms_remeasure', 'sms_correction', 'sms_correcting', 'sms_archive', 'unknown_phase'] as $phase) {
    $wpdb->pdo->exec('DELETE FROM ' . $runs->get_table_name());
    $GLOBALS['engagement_test_cron'] = [];
    $id = $runs->create_run([
        'run_id' => 'unconfirmed_' . $phase, 'source_key' => $key, 'source_table' => $source['source_table'],
        'status' => 'running', 'enabled' => 1, 'dry_run' => 0, 'gate_status' => 'pending',
        'started_at' => '2026-10-12 09:00:00', 'updated_at' => '2026-10-12 10:00:00', 'worker_phase' => $phase,
    ]);
    $prior = $runs->find_run_by_id($id);
    $daily = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    $worker = $plugin->run_retention_cleanup_worker($key);
    $after = $runs->find_run_by_id($id);
    et_check($after === $prior && $daily['error_code'] === 'sms_previous_version_open'
        && $worker['error_code'] === 'sms_previous_version_open'
        && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) === false,
        'Variant 2 leaves the previous version open run untouched for review: ' . $phase);
}

$wpdb->pdo->exec('DELETE FROM ' . $runs->get_table_name());
$GLOBALS['engagement_test_cron'] = [];
$id = $runs->create_run([
    'run_id' => 'closed_sms_run', 'source_key' => $key, 'source_table' => $source['source_table'],
    'status' => 'failed', 'enabled' => 1, 'dry_run' => 0, 'worker_phase' => 'sms_recheck',
    'started_at' => '2026-10-12 09:00:00', 'finished_at' => '2026-10-12 10:00:00',
]);
$before = $runs->find_run_by_id($id);
$plugin->run_retention_cleanup_scheduler_daily();
$after = $runs->find_run_by_id($id);
$open = $runs->find_open_run_for_source($key);
et_check($after === $before && $open === null,
    'A closed SMS run is never reset or revived by daily recovery');
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

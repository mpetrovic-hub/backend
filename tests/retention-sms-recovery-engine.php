<?php

// Re-enter through the daily scheduler after a missing continuation, using real InnoDB audits.
foreach (['sms_statistics', 'sms_recheck', 'sms_remeasure', 'sms_correction', 'sms_archive'] as $phase) {
    $wpdb->pdo->exec('DELETE FROM ' . $runs->get_table_name());
    $GLOBALS['engagement_test_cron'] = [];
    $GLOBALS['engagement_test_transients'] = [];
    $id = $runs->create_run([
        'run_id' => 'recovery_' . $phase, 'source_key' => $key, 'source_table' => $source['source_table'],
        'status' => 'running', 'enabled' => 1, 'dry_run' => 0,
        'started_at' => '2026-10-12 09:00:00', 'updated_at' => '2026-10-12 10:00:00',
        'worker_phase' => $phase, 'cutoff_column' => 'created_at', 'cutoff_value' => '2026-07-14 00:00:00',
        'target_max_primary_key' => 0, 'archive_db_path' => $root . '/sqlite/kiwi_retention_archive_2026.sqlite',
        'gate_results_json' => ['version' => 1, 'groups' => [], 'progress' => ['phase' => 'archive']],
    ]);
    $before = $runs->find_run_by_id($id);
    $plugin->run_retention_cleanup_scheduler_daily();
    $after = $runs->find_run_by_id($id);
    $open = $runs->find_open_run_for_source($key);
    et_check($after['status'] === 'running' && $after['finished_at'] === null && $open !== null
        && (int) $open['id'] === $id && $after['gate_results_json'] === $before['gate_results_json']
        && $after['cutoff_value'] === $before['cutoff_value']
        && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) !== false,
        'The daily scheduler preserves and wakes the same paused SMS run in ' . $phase);
}

foreach (['sms_correcting', 'unknown_phase'] as $phase) {
    $wpdb->pdo->exec('DELETE FROM ' . $runs->get_table_name());
    $GLOBALS['engagement_test_cron'] = [];
    $id = $runs->create_run([
        'run_id' => 'unconfirmed_' . $phase, 'source_key' => $key, 'source_table' => $source['source_table'],
        'status' => 'running', 'enabled' => 1, 'dry_run' => 0,
        'started_at' => '2026-10-12 09:00:00', 'updated_at' => '2026-10-12 10:00:00', 'worker_phase' => $phase,
    ]);
    $plugin->run_retention_cleanup_scheduler_daily();
    $after = $runs->find_run_by_id($id);
    et_check($after['status'] === 'failed' && $after['finished_at'] !== null,
        'An unconfirmed write or unknown SMS phase is not silently made resumable: ' . $phase);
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
et_check($after === $before && $open !== null && (int) $open['id'] !== $id,
    'A closed SMS run is never reset or revived by daily recovery');

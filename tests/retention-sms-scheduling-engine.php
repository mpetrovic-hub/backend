<?php

// WordPress scheduling is the external boundary; source admission and worker execution remain real.
$group = ['landing_key'=>'schedule192', 'service_key'=>'sms192', 'variant_key'=>'bare_id', 'seed'=>'', 'allocation_version'=>'legacy'];
et_full_row($source, $group + ['id'=>1, 'created_at'=>'2025-01-01 00:00:00', 'updated_at'=>'2025-01-01 00:00:00',
    'visible_token'=>'schedule192', 'transaction_id'=>'txn_schedule192']);
$wpdb->insert($wpdb->prefix . 'kiwi_sms_body_variant_summary', $group + [
    'created_at'=>'2025-01-01', 'updated_at'=>'2025-01-01', 'assignments'=>1,
]);
$GLOBALS['engagement_test_cron'] = [];
$GLOBALS['retention_test_schedule_failures'] = 1;
$result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
$admitted = $runs->find_open_run_for_source($key);
et_check($admitted !== null && $result['success'] === false
    && $result['scheduling_error_code'] === 'retention_worker_schedule_failed'
    && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) === false,
    'A persisted SMS admission reports a missing next WordPress event instead of claiming success');

$result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
et_check($result['success'] === true && $runs->find_open_run_for_source($key)['id'] === $admitted['id']
    && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) !== false,
    'Retrying admission confirms the next event for the existing SMS run');
$result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
et_check($result['success'] === true && count(array_filter($GLOBALS['engagement_test_cron'],
    static fn(array $event): bool => $event['hook'] === 'kiwi_retention_cleanup_worker' && $event['args'] === [$key])) === 1,
    'An already queued SMS event is a confirmed continuation, not a scheduling failure or duplicate');

// WordPress consumes the current single event before entering its callback.
$GLOBALS['engagement_test_cron'] = [];
$GLOBALS['retention_test_schedule_failures'] = 1;
$result = $plugin->run_retention_cleanup_worker($key);
$progressed = $runs->find_run_by_id((int) $admitted['id']);
et_check($progressed['finished_at'] === null && $result['success'] === false
    && (int) $progressed['archived_rows'] === 1 && (int) $progressed['deleted_rows'] === 0
    && $result['scheduling_error_code'] === 'retention_worker_schedule_failed'
    && wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) === false,
    'A real SMS worker exposes an unconfirmed continuation after storing its progress');
$GLOBALS['engagement_test_now'] = '2026-10-12 12:31:00';
$result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
et_check($result['success'] === true && $runs->find_open_run_for_source($key)['id'] === $admitted['id'],
    'Daily recovery after a lost event preserves the same paused SMS run beyond thirty minutes');

$originalDb = $wpdb;
$peer = new Engagement_Test_Wpdb($other);
$GLOBALS['wpdb'] = $peer;
$peerRuns = new Kiwi_Retention_Cleanup_Run_Repository();
$lock = $peerRuns->acquire_source_creation_lock($key);
$GLOBALS['wpdb'] = $originalDb;
if ($lock === null) { throw new RuntimeException('Fixture peer could not hold the source lock'); }
try {
    $GLOBALS['engagement_test_cron'] = [];
    $GLOBALS['retention_test_schedule_failures'] = 1;
    $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    et_check($result['success'] === false && $result['error_code'] === 'source_lock_active'
        && $result['scheduling_error_code'] === 'retention_worker_schedule_failed',
        'An admission retry keeps the source wait reason while exposing its failed scheduling');
    $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    et_check($result['success'] === true && wp_next_scheduled('kiwi_retention_cleanup_worker',
        [$key, ['retry_source'=>true, 'triggered_by'=>'cron']]) !== false,
        'Source retries confirm their exact retry context rather than looking for an ordinary worker event');
} finally {
    $GLOBALS['wpdb'] = $peer;
    $peerRuns->release_source_creation_lock($lock);
    $GLOBALS['wpdb'] = $originalDb;
}

et_full_row($source, $group + ['id'=>2, 'created_at'=>'2025-01-02 00:00:00', 'updated_at'=>'2025-01-02 00:00:00',
    'visible_token'=>'schedule192late', 'transaction_id'=>'txn_schedule192_late']);
$GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['enabled'] = false;
$GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['retention_days'] = 7;
$GLOBALS['engagement_test_now'] = '2026-10-13 12:00:00';
$resumed = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
$frozen = $runs->find_open_run_for_source($key);
et_check($resumed['run_id'] === $admitted['run_id'] && $frozen['source_key'] === $key
    && $frozen['cutoff_value'] === '2026-07-14 00:00:00' && (int) $frozen['retention_days_effective'] === 90
    && (int) $frozen['target_max_primary_key'] === 1 && (int) $frozen['eligible_rows'] === 1,
    'A paused source resumes the admitted scope after a new day, changed settings and a later old assignment');
$finished = $until($admitted, static fn(array $run): bool => $run['finished_at'] !== null);
et_check($finished['status'] === 'completed' && (int) $finished['deleted_rows'] === 1
    && $originals->find_assignment_by_id(1) === null && $originals->find_assignment_by_id(2) !== null,
    'The admitted live run finishes without a preview and leaves the later ID above its frozen ceiling');

echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

<?php

require __DIR__ . '/retention-sms-test-support.php';
define('DOING_CRON', ($argv[2] ?? '') !== 'web');
function wp_schedule_event($timestamp, $schedule, $hook, $args = []): bool {
    $GLOBALS['engagement_test_cron'][] = ['time'=>$timestamp,'hook'=>$hook,'args'=>$args,'schedule'=>$schedule];
    return true;
}
sms_test_create_tables();
$fixture = sms_test_components(sys_get_temp_dir() . '/sms-continuation-' . bin2hex(random_bytes(6)));
extract($fixture);
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$id = $runs->create_run(['run_id'=>'open_continuation', 'source_key'=>$key, 'source_table'=>$source['source_table'],
    'enabled'=>1, 'dry_run'=>0, 'status'=>'running', 'worker_phase'=>'sms_archive', 'gate_status'=>'not_required',
    'started_at'=>'2026-10-12 08:00:00', 'gate_results_json'=>['archive_scan_cursor'=>0]]);
$old = $runs->find_run_by_id($id);
$GLOBALS['engagement_test_cron'] = [['time'=>time()+1000,'hook'=>'kiwi_retention_cleanup_scheduler_daily','args'=>[],'schedule'=>'daily']];
$plugin->schedule_retention_cleanup();
if (!DOING_CRON) {
    et_check(wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) === false && $runs->find_run_by_id($id) === $old,
        'An ordinary web bootstrap neither repairs a queue nor touches the open SMS run');
    echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";
    return;
}
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) !== false,
    'Cron bootstrap restores a missing SMS continuation even when the daily scheduler already exists');
$plugin->schedule_retention_cleanup();
et_check(count(array_filter($GLOBALS['engagement_test_cron'], static fn($job)=>$job['hook']==='kiwi_retention_cleanup_worker'))===1
    && $runs->find_run_by_id($id)===$old, 'Reconciliation neither duplicates a queued worker nor edits the frozen run');
$GLOBALS['engagement_test_cron'] = [['time'=>time()+10,'hook'=>'kiwi_retention_cleanup_worker',
    'args'=>[$key,['retry_source'=>true,'triggered_by'=>'cron']]]];
$plugin->schedule_retention_cleanup();
et_check(count(array_filter($GLOBALS['engagement_test_cron'], static fn($job)=>$job['hook']==='kiwi_retention_cleanup_worker'))===1,
    'An existing source retry remains the sole continuation');
$GLOBALS['engagement_test_cron'] = [];
$runs->update_run($id, ['status'=>'failed','worker_phase'=>'failed','finished_at'=>'2026-10-12 10:00:00']);
$closed = $runs->find_run_by_id($id);
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker', [$key])===false && $runs->find_run_by_id($id)===$closed,
    'A closed failed run is never revived or scheduled by reconciliation');
$retryId=$runs->create_run(['run_id'=>'open_retry','source_key'=>$key,'source_table'=>$source['source_table'],
    'enabled'=>1,'dry_run'=>0,'status'=>'running','worker_phase'=>'sms_archive','gate_status'=>'not_required',
    'started_at'=>'2026-10-12 10:01:00']);
$GLOBALS['engagement_test_cron']=[];
$wpdb->fail_open_audit_reads=1;
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])===false,
    'An unreadable open-run query does not invent a continuation');
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])!==false,
    'A later healthy cron bootstrap retries the same persisted open run');
$GLOBALS['engagement_test_cron']=[];$GLOBALS['retention_test_schedule_failures']=1;
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])===false,
    'A refused event write remains missing and does not change run state');
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])!==false,
    'A subsequent bootstrap recovers after the event write becomes available');
$GLOBALS['engagement_test_cron']=[];$runs->update_run($retryId,['enabled'=>0]);
$plugin->schedule_retention_cleanup();
et_check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])===false,
    'Reconciliation does not activate a run whose frozen enablement is false');
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

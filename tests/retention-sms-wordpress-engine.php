<?php

// php tests/retention-sms-wordpress-engine.php PRIVATE_ROOT install|fixture|inspect|due|expire-lease|verify
// PRIVATE_ROOT contains an official disposable WordPress and a static loopback-only wp-config.php.
$smsWpRoot = realpath($argv[1] ?? '');
$smsWpAction = $argv[2] ?? '';
if (!$smsWpRoot || !is_file($smsWpRoot . '/wordpress/wp-load.php')) { throw new RuntimeException('An explicit local WordPress fixture is required'); }
$smsWpConfig = file_get_contents($smsWpRoot . '/wordpress/wp-config.php');
$smsWpLiteral = static function (string $name) use ($smsWpConfig): string {
    if (!preg_match('/define\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $smsWpConfig, $m)) {
        throw new RuntimeException('Static disposable configuration required');
    }
    return $m[1];
};
if (!preg_match('/^codex_test_198_wp_[a-f0-9]{12}$/D', $smsWpLiteral('DB_NAME'))
    || !preg_match('/^127\.0\.0\.1:[1-9][0-9]{0,4}$/D', $smsWpLiteral('DB_HOST'))
    || $smsWpLiteral('WP_ENVIRONMENT_TYPE') !== 'local' || !str_starts_with($smsWpLiteral('WP_HOME'), 'http://127.0.0.1:')) {
    throw new RuntimeException('Refused a non-disposable WordPress target');
}
if ($smsWpAction === 'install') { define('WP_INSTALLING', true); }
$_SERVER += ['HTTP_HOST'=>'127.0.0.1:19800','SERVER_NAME'=>'127.0.0.1','SERVER_PORT'=>19800,
    'SERVER_PROTOCOL'=>'HTTP/1.1','REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/','REMOTE_ADDR'=>'127.0.0.1'];
require $smsWpRoot . '/wordpress/wp-load.php';
if (wp_get_environment_type() !== 'local' || $wpdb->prefix !== 's198_' || !DISABLE_WP_CRON || !WP_HTTP_BLOCK_EXTERNAL) {
    throw new RuntimeException('Disposable local bootstrap boundaries changed');
}
if ($smsWpAction === 'install') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    add_filter('pre_wp_mail', '__return_true');
    wp_install('SMS continuation fixture', 'fixture_admin', 'admin@example.invalid', false, '', 'local-fixture-password');
    update_option('gmt_offset', 2); update_option('timezone_string', '');
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $activated = activate_plugin('backend/kiwi-backend.php');
    if (is_wp_error($activated)) { throw new RuntimeException('Local plugin activation failed'); }
    foreach ([new Kiwi_Sms_Body_Variant_Repository(), new Kiwi_Retention_Cleanup_Run_Repository(),
        new Kiwi_Retention_Table_Growth_Snapshot_Repository(), new Kiwi_Nth_Event_Repository(),
        new Kiwi_Nth_Flow_Transaction_Repository(), new Kiwi_Sales_Repository(), new Kiwi_Operational_Event_Repository(),
        new Kiwi_Click_Attribution_Repository(), new Kiwi_Landing_Session_Engagement_Repository()] as $repository) { $repository->create_table(); }
    echo json_encode(['installed'=>true,'wordpress'=>$wp_version,'database'=>DB_NAME]), "\n";
    exit;
}
if (!class_exists('Kiwi_Retention_Cleanup_Service')) { throw new RuntimeException('The actual backend plugin must be active'); }
$key = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$runs = new Kiwi_Retention_Cleanup_Run_Repository();
$file = $smsWpRoot . '/fixture.json';
$sql = static function (string $query) use ($wpdb): void {
    if ($wpdb->query($query) === false) { throw new RuntimeException('Local fixture SQL failed'); }
};
if ($smsWpAction === 'fixture') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    foreach ([new Kiwi_Sms_Body_Variant_Repository(), $runs, new Kiwi_Retention_Table_Growth_Snapshot_Repository(),
        new Kiwi_Nth_Event_Repository(), new Kiwi_Nth_Flow_Transaction_Repository(), new Kiwi_Sales_Repository(),
        new Kiwi_Operational_Event_Repository(), new Kiwi_Click_Attribution_Repository(),
        new Kiwi_Landing_Session_Engagement_Repository()] as $repository) { $repository->create_table(); }
    update_option('kiwi_retention_settings', [$key=>['enabled'=>true,'dry_run'=>false,'retention_days'=>90]]);
    update_option(Kiwi_Retention_Archive_Health_Store::STATE_OPTION, json_encode(['format_version'=>1,'revision'=>0,
        'activated_at'=>null,'active_attempt_id'=>null,'last_confirmed_attempt_id'=>null,
        'last_freshness_completed_at'=>null,'last_attempt_sequence'=>0]), false);
    $summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
    $counters = array_keys(Kiwi_Retention_Sms_Statistics::MARKERS);
    $values = array_fill(0, 4, array_fill_keys($counters, 0));
    $sql('START TRANSACTION');
    for ($id=1; $id<=2002; ++$id) {
        $g=$id%4; $created=$id<=2000?'2026-01-01 01:00:00':'2099-01-01 00:00:00';
        $row=['id'=>$id,'created_at'=>$created,'updated_at'=>$created,'landing_key'=>'wordpress-fixture',
            'service_key'=>'sms-fixture','variant_key'=>'v'.$g,'seed'=>'Fixture','allocation_version'=>'test',
            'visible_token'=>'WpToken'.$id,'transaction_id'=>'wp_txn_'.$id,
            'raw_context'=>json_encode(['synthetic'=>true,'id'=>$id,'text'=>str_repeat('UTF-8: é "quoted" ',50)],JSON_UNESCAPED_UNICODE)];
        ++$values[$g]['assignments'];
        foreach (['cta1'=>2,'handoff_attempted'=>3,'handoff_hidden'=>6,'handoff_no_hide'=>9,'handoff_returned'=>12,'conv'=>20] as $counter=>$divisor) {
            if ($id<=2000 && $id%$divisor===0) { $row[Kiwi_Retention_Sms_Statistics::MARKERS[$counter]]=$created; ++$values[$g][$counter]; }
        }
        if ($wpdb->insert($source['source_table'],$row)===false) { throw new RuntimeException('Local original insert failed'); }
    }
    $sql('COMMIT');
    foreach ($values as $g=>$counts) {
        foreach (['cta1_cr'=>['cta1','assignments'],'handoff_hidden_cr'=>['handoff_hidden','handoff_attempted'],
            'conv_cr'=>['conv','assignments'],'conv_per_cta1_cr'=>['conv','cta1'],'conv_per_hidden_cr'=>['conv','handoff_hidden']] as $rate=>[$top,$bottom]) {
            $counts[$rate]=$counts[$bottom]?round(100*$counts[$top]/$counts[$bottom],2):0;
        }
        if ($wpdb->insert($summary,$counts+['created_at'=>'2026-01-01','updated_at'=>'2026-01-01',
            'landing_key'=>'wordpress-fixture','service_key'=>'sms-fixture','variant_key'=>'v'.$g,'seed'=>'Fixture','allocation_version'=>'test'])===false) {
            throw new RuntimeException('Local summary insert failed');
        }
    }
    $oldId=$runs->create_run(['run_id'=>'closed_historical_fixture','source_key'=>$key,'source_table'=>$source['source_table'],
        'enabled'=>1,'dry_run'=>0,'status'=>'failed','worker_phase'=>'failed','started_at'=>'2026-01-01 00:00:00','finished_at'=>'2026-01-01 00:01:00']);
    $result=(new Kiwi_Retention_Cleanup_Service())->run_source($key,'cron');
    $run=$runs->find_open_run_for_source($key);
    if (!$run || $run['run_id']!==$result['run_id'] || (int)$run['eligible_rows']!==2000) { throw new RuntimeException('Public source admission failed'); }
    wp_clear_scheduled_hook('kiwi_retention_cleanup_worker',[$key]);
    wp_clear_scheduled_hook('kiwi_retention_cleanup_scheduler_daily');
    wp_schedule_event(time()+DAY_IN_SECONDS,'daily','kiwi_retention_cleanup_scheduler_daily');
    $event=new Kiwi_Operational_Event_Service();
    $event->record_failure(['area'=>'retention','severity'=>'error','event_type'=>'retention_cleanup_timeout',
        'correlation_key'=>'retention_'.$key,'reference_type'=>'retention_cleanup_run','reference_id'=>'closed_historical_fixture',
        'idempotency_key'=>'wordpress_old_timeout','message'=>'Controlled local timeout']);
    $fixture=['run_id'=>$run['run_id'],'audit_id'=>(int)$run['id'],'closed_id'=>$oldId,'closed_row'=>$runs->find_run_by_id($oldId),
        'originals'=>$wpdb->get_results('SELECT * FROM '.$source['source_table'].' ORDER BY id',ARRAY_A),
        'summary'=>$wpdb->get_results('SELECT * FROM '.$summary.' ORDER BY id',ARRAY_A)];
    file_put_contents($file,json_encode($fixture,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    echo json_encode(['fixture'=>true,'audit_id'=>$run['id'],'run_id'=>$run['run_id'],'eligible'=>2000,'closed_id'=>$oldId]),"\n";
    exit;
}
$fixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
$run=$runs->find_run_by_id($fixture['audit_id']);
if ($smsWpAction === 'due') {
    $event=wp_get_scheduled_event('kiwi_retention_cleanup_worker',[$key]);
    if ($event) { wp_unschedule_event($event->timestamp,$event->hook,$event->args); }
    if (!wp_schedule_single_event(time()-1,'kiwi_retention_cleanup_worker',[$key])) { throw new RuntimeException('Local due event failed'); }
} elseif ($smsWpAction === 'expire-lease') {
    // Controlled local clock boundary: make the crashed test worker's existing lease genuinely expired for WordPress.
    update_option('_transient_timeout_kiwi_retention_cleanup_worker_lock_'.$key,time()-1);
    delete_transient('doing_cron');
} elseif ($smsWpAction === 'verify') {
    $checks=0;
    $check=static function(bool $ok,string $message)use(&$checks):void { if(!$ok){throw new RuntimeException($message);}++$checks; };
    $check($run['status']==='completed' && (int)$run['archived_rows']===2000 && (int)$run['deleted_rows']===2000,'Real WordPress run did not finish exact totals');
    $remaining=$wpdb->get_results('SELECT * FROM '.$source['source_table'].' ORDER BY id',ARRAY_A);
    $check($remaining===array_slice($fixture['originals'],2000),'Protected current originals changed');
    $check($wpdb->get_results('SELECT * FROM '.$wpdb->prefix.'kiwi_sms_body_variant_summary ORDER BY id',ARRAY_A)===$fixture['summary'],'Summary changed');
    $check($runs->find_run_by_id($fixture['closed_id'])===$fixture['closed_row'],'Historical failed run changed');
    $pdo=new PDO('sqlite:file:'.$run['archive_db_path'].'?mode=ro&immutable=1');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->exec('PRAGMA query_only=ON');
    $find=$pdo->prepare('SELECT * FROM "'.$source['source_table'].'" WHERE _source_pk=?');
    $receipt=$pdo->prepare('SELECT COUNT(*) FROM archive_batch_rows r JOIN archive_batches b ON b.archive_batch_id=r.archive_batch_id
        WHERE r.archive_batch_id=? AND r.source_pk=? AND b.source_key=? AND b.source_table=? AND b.archive_db_path=? AND b.status=\'success\' AND b.finished_at IS NOT NULL');
    foreach(array_slice($fixture['originals'],0,2000) as $original){
        $find->execute([$original['id']]);$copy=$find->fetch(PDO::FETCH_ASSOC);$check(is_array($copy),'Archived original missing');
        foreach($original as $column=>$value){$check(array_key_exists($column,$copy)&&($value===null?$copy[$column]===null:(string)$copy[$column]===(string)$value),'Archived column changed');}
        $receipt->execute([$copy['_archive_batch_id'],$original['id'],$key,$source['source_table'],$run['archive_db_path']]);
        $check((int)$receipt->fetchColumn()===1,'Exact receipt missing');
    }
    $check((int)$pdo->query('SELECT MAX(n) FROM (SELECT COUNT(*) n FROM archive_batch_rows GROUP BY archive_batch_id)')->fetchColumn()<=500,'Oversized package');
    $check($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','Local synthetic archive integrity failure');
    $events=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.$wpdb->prefix.'kiwi_operational_events WHERE correlation_key=%s ORDER BY id','retention_'.$key),ARRAY_A);
    $check(array_column($events,'lifecycle_action')===['raised','resolved'] && $events[1]['reference_id']===$run['run_id'],'Recovery lifecycle mismatch');
    $check($run['archive_integrity_check']==='receipt_verified_external_health_deferred','Common verified-receipt marker missing');
    $phases=$wpdb->get_col($wpdb->prepare('SELECT snapshot_phase FROM '.$wpdb->prefix.'kiwi_retention_table_growth_snapshots WHERE cleanup_run_id=%s ORDER BY id',$run['run_id']));
    $check($phases===['before_cleanup','after_cleanup'],'Common growth observations missing');
    $check(wp_next_scheduled('kiwi_retention_cleanup_worker',[$key])===false,'Closed run was rescheduled');
    echo json_encode(['verified'=>true,'checks'=>$checks,'audit_id'=>$run['id'],'status'=>$run['status'],'wordpress'=>$wp_version]),"\n";exit;
}
$state=json_decode($run['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
echo json_encode(['run'=>array_intersect_key($run,array_flip(['id','run_id','status','worker_phase','worker_runs','worker_last_started_at','worker_last_finished_at',
    'eligible_rows','archived_rows','deleted_rows','finished_at','error_code','error_message','cutoff_value','target_max_primary_key','archive_db_path'])),
    'group_schema'=>$state['group_schema']??null,'group_definition_schema'=>$state['group_definition_schema']??null,
    'initial_baselines_sha256'=>hash('sha256',json_encode(array_map(static fn($group)=>$group['initial_mysql_baseline']??null,$state['groups']??[]),JSON_THROW_ON_ERROR)),
    'pending_archive_sha256'=>isset($state['pending_archive'])?hash('sha256',json_encode($state['pending_archive'],JSON_THROW_ON_ERROR)):null,
    'deleted_batches_sha256'=>isset($state['deleted_batches'])?hash('sha256',json_encode($state['deleted_batches'],JSON_THROW_ON_ERROR)):null,
    'released_groups'=>count(array_filter($state['groups']??[],static fn($group)=>isset($group['after'])&&$group['after']['status']==='passed')),
    'measurement_phase'=>$state['measurement']['progress']['phase']??null,'worker_timestamp'=>wp_next_scheduled('kiwi_retention_cleanup_worker',[$key]),
    'engine_version'=>$wpdb->get_var('SELECT VERSION()'),'historical_unchanged'=>$runs->find_run_by_id($fixture['closed_id'])===$fixture['closed_row']]),"\n";

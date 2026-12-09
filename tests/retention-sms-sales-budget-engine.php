<?php

require_once __DIR__ . '/retention-sms-test-support.php';
require_once __DIR__ . '/retention-sms-sales-fixture.php';
$root = sys_get_temp_dir() . '/kiwi-sms192-scale-budget-' . bin2hex(random_bytes(8));
mkdir($root . '/sqlite', 0700, true);
$GLOBALS['engagement_test_now'] = '2026-11-28 17:57:54';
sms_test_create_tables();
$f = sms_test_components($root);
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$group = ['landing_key'=>'lp-sales', 'service_key'=>'nth_fr_one_off_jplay', 'variant_key'=>'sales',
    'seed'=>'Sales', 'allocation_version'=>'legacy'];
$old = [];
for ($i=1; $i<=8; ++$i) {
    $old[] = et_full_row($source, $group + ['id'=>$i, 'created_at'=>'2026-01-01 01:00:00',
        'updated_at'=>'2026-01-01 01:00:00', 'transaction_id'=>'txn_sales_original_' . $i,
        'visible_token'=>'SalesOriginal' . $i, 'sms_body'=>'PLAY SalesOriginal' . $i]);
}
$path = $f['archive']->resolve_archive_db_path();
$GLOBALS['engagement_test_now'] = '2026-02-01 00:30:00';
$held = $f['lock']->acquire_for_archive($path);
$copy = $f['archive']->archive_snapshot_batch($source, $old, '2026-02-01 00:00:00', 'sales-history', $path);
$f['lock']->release($held['handle']);
$GLOBALS['engagement_test_now'] = '2026-11-28 17:57:54';
et_check(!empty($copy['success']), 'Historical originals have real SQLite snapshots and row receipts');
$historical = $f['runs']->create_run(['run_id'=>'sales-history-run', 'source_key'=>$source['source_key'],
    'source_table'=>$source['source_table'], 'status'=>'completed', 'dry_run'=>0, 'enabled'=>1,
    'started_at'=>'2026-02-01 00:00:00', 'finished_at'=>'2026-02-01 01:00:00', 'deleted_rows'=>8,
    'archive_db_path'=>$path, 'gate_results_json'=>['deleted_batches'=>[['batch_id'=>'sales-history', 'group'=>$group, 'ids'=>range(1,8)]]]]);
$wpdb->query('DELETE FROM ' . $source['source_table']);
foreach ($old as $i=>$row) { sms_sales_fixture_sale($row, $i+1, '2026-03-01 01:00:00'); }
for ($i=9; $i<=11; ++$i) {
    et_full_row($source, $group + ['id'=>$i, 'created_at'=>$i===11?'2026-10-01 00:00:00':'2026-01-02 00:00:00',
        'updated_at'=>'2026-10-01 00:00:00', 'transaction_id'=>'txn_sales_current_' . $i, 'visible_token'=>'CurrentSales' . $i]);
}
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$counts = array_fill_keys(array_keys(Kiwi_Retention_Sms_Statistics::MARKERS),0);$counts['assignments']=11;$counts['conv']=8;
$wpdb->insert($summary, $group + sms_test_summary_values($counts) + ['created_at'=>'2026-01-01', 'updated_at'=>'2026-11-28']);
if (($argv[2] ?? '') === 'proof') {
    require __DIR__ . '/retention-sms-sales-proof-engine.php';
    return;
}
$started = $f['plugin']->run_retention_cleanup_scheduler_daily()['source_results'][$f['key']];
et_check(!empty($started['run_id']), 'The public source scheduler admits the frozen cleanup');
if (in_array($argv[2] ?? '', ['old-to-new','new-to-old'],true)) {
    $otherCode=getenv('KIWI_SMS_OTHER_CODE_ROOT');
    if(!is_string($otherCode)||!is_dir($otherCode.'/includes'))throw new RuntimeException('An explicit reviewed compatibility snapshot is required');
    $initial=($argv[2]==='old-to-new')?$otherCode:ABSPATH;
    $final=($argv[2]==='old-to-new')?ABSPATH:$otherCode;
    $context=['database'=>$database,'root'=>$root,'now'=>$GLOBALS['engagement_test_now'],'cron'=>[],'action'=>'worker','row_budget'=>1];
    for($i=0;$i<40;$i++){
        $record=sms_test_child($context,$root.'/context.json',$initial);
        $run=$f['runs']->find_open_run_for_source($f['key']);$state=json_decode($run['gate_results_json'],true);
        if(($state['progress']['phase']??null)==='sales')break;
    }
    et_check(($state['progress']['phase']??null)==='sales','The initial version reaches its durable Sales cursor');
    $context['row_budget']=3;sms_test_child($context,$root.'/context.json',$initial);
    $run=$f['runs']->find_open_run_for_source($f['key']);$state=json_decode($run['gate_results_json'],true);
    et_check((int)$state['progress']['cursor']===3,'The initial version stores exactly three Sales in the existing format');
    $identity=$run['run_id'];$context['row_budget']=50000;
    for($i=0;$i<30&&$run['finished_at']===null;$i++){
        sms_test_child($context,$root.'/context.json',$final);$run=$f['runs']->find_run_by_id((int)$run['id']);
    }
    et_check($run['run_id']===$identity&&$run['status']==='completed'&&(int)$run['deleted_rows']===2,
        'The other version resumes the same saved Sales cursor through full cleanup');
    et_check((int)$wpdb->get_var('SELECT conv FROM '.$summary)===8,'Cross-version Sales continuation does not double-count conversions');
    return;
}
$f['config']->seconds=1;
$wpdb->sms_sale_delay_us=220000;
$first = $f['plugin']->run_retention_cleanup_worker($f['key']);
$run = $f['runs']->find_open_run_for_source($f['key']);
$state = json_decode($run['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
$cursor=(int)$state['progress']['cursor'];
et_check($state['progress']['phase']==='sales' && $cursor>0 && $cursor<8,
    'Time budget persists a partial real historical-sales cursor instead of eagerly resolving the whole page');
et_check($wpdb->sms_sale_reads<8 && (int)$run['worker_runs']===1,
    'A confirmed callback stops starting new sale lookups after its budget');
$f['config']->seconds=60;$wpdb->sms_sale_delay_us=0;
for($i=0;$i<30&&$run['finished_at']===null;$i++){
    $f['plugin']->run_retention_cleanup_worker($f['key']);$run=$f['runs']->find_run_by_id((int)$run['id']);
}
et_check($run['status']==='completed' && (int)$run['deleted_rows']===2, 'The same run completes after its saved Sales cursor resumes');
et_check((int)$wpdb->get_var('SELECT conv FROM '.$summary)===8, 'Historical conversions are counted exactly once across callbacks');
et_check((int)$wpdb->get_var('SELECT COUNT(*) FROM '.$source['source_table'])===1,
    'The protected recent original survives the complete cleanup');
echo 'SALES_BUDGET_RESULT ',json_encode(['cursor'=>$cursor,'history_reads'=>$wpdb->sms_history_reads,
    'sale_reads'=>$wpdb->sms_sale_reads,'run_id'=>$run['run_id'],'archive'=>$path]),"\n";

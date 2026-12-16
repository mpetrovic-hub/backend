<?php

require_once __DIR__ . '/retention-sms-test-support.php';
require_once __DIR__ . '/retention-sms-sales-fixture.php';
if (($argv[2] ?? '') !== 'proof') {
    throw new InvalidArgumentException('Use --sms-sales-budget proof for the standalone historical evidence test.');
}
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
require __DIR__ . '/retention-sms-sales-proof-engine.php';

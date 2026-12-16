<?php
// Synthetic real-engine checks through source admission and the public SMS worker.
require_once __DIR__ . '/retention-sms-test-support.php';
class Sms_Throughput_Test_Archive extends Kiwi_Retention_Sqlite_Archive_Service {
    public $delay = 0;
    public $after_write = null;
    public function archive_snapshot_batch(array $source, array $rows, string $cutoff, string $batch, string $path): array {
        $result = parent::archive_snapshot_batch($source, $rows, $cutoff, $batch, $path);
        if ($this->after_write !== null) { $callback=$this->after_write; $this->after_write=null; $callback(); }
        if ($this->delay) { usleep($this->delay); }
        return $result;
    }
}
$mode = $argv[2] ?? 'normal';
if (!in_array($mode, ['normal','budget','deadline','interrupted-loop'], true)) {
    throw new InvalidArgumentException('Use --sms-throughput normal|budget|deadline|interrupted-loop.');
}
$n = 2000;
$groupCount = 4;
$key = 'sms_body_variant_assignments';
$root = sys_get_temp_dir() . '/fixture192-sms-throughput-' . bin2hex(random_bytes(6));
mkdir($root . '/sqlite', 0700, true);
define('KIWI_RETENTION_ARCHIVE_ROOT', $root);
$GLOBALS['retention_test_options']['kiwi_retention_settings'] = [$key => ['enabled'=>true,'dry_run'=>false,'retention_days'=>90]];
$config = new Sms_Retention_Test_Config();
$archive = new Sms_Throughput_Test_Archive($config);
$service = new Kiwi_Retention_Cleanup_Service($config, null, null, null, $archive);
$runs = new Kiwi_Retention_Cleanup_Run_Repository();
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$counters = ['assignments','cta1','handoff_attempted','handoff_hidden','handoff_no_hide','handoff_returned','conv'];
$points = [];
$step = static function (array $run) use (&$points, $service, $runs, $key): array {
    $start = hrtime(true);
    $result = $service->run_worker($key);
    $after = $runs->find_run_by_id((int) $run['id']);
    if (!$after || $after['status'] === 'failed' || ($result['error_code'] ?? '') !== '') {
        throw new RuntimeException('fixture192_worker_failed:' . json_encode($result));
    }
    $points[] = ['seconds'=>(hrtime(true)-$start)/1e9,'phase_before'=>$run['worker_phase'],
        'phase_after'=>$after['worker_phase'],'archived_delta'=>(int)$after['archived_rows']-(int)$run['archived_rows'],
        'deleted_delta'=>(int)$after['deleted_rows']-(int)$run['deleted_rows'],'result'=>$result];
    return $after;
};
$complete = static function (array $run) use ($step): array {
    for ($i=0; $i<1000; $i++) {
        if ($run['finished_at'] !== null) { return $run; }
        $run = $step($run);
    }
    throw new RuntimeException('fixture192_worker_did_not_finish');
};
et_create_health_options();
foreach ([new Kiwi_Sms_Body_Variant_Repository(), $runs, new Kiwi_Retention_Table_Growth_Snapshot_Repository(),
    new Kiwi_Nth_Event_Repository(), new Kiwi_Nth_Flow_Transaction_Repository(), new Kiwi_Sales_Repository(),
    new Kiwi_Operational_Event_Repository()] as $repo) { $repo->create_table(); }
$expected = [];
$groupValues = [];
for ($g=0; $g<$groupCount; $g++) { $groupValues[$g] = array_fill_keys($counters, 0); }
$insert = static function (int $id, string $created, bool $markers) use ($source, &$expected, &$groupValues, $groupCount): void {
    $g = $id % $groupCount;
    $row = ['id'=>$id,'created_at'=>$created,'updated_at'=>$created,'landing_key'=>'fixture192-throughput',
        'service_key'=>'fixture192-service','variant_key'=>'v'.$g,'seed'=>'fixture','allocation_version'=>'experiment',
        'transaction_id'=>'fixture192-txn-'.$id,'visible_token'=>'fixture192-code-'.$id,'raw_context'=>'{"synthetic":true}'];
    $fields=['cta1'=>2,'handoff_attempted'=>3,'handoff_hidden'=>6,'handoff_no_hide'=>9,'handoff_returned'=>12,'conv'=>20];
    $columns=['cta1'=>'cta1_recorded_at','handoff_attempted'=>'handoff_attempted_at','handoff_hidden'=>'handoff_hidden_at',
        'handoff_no_hide'=>'handoff_no_hide_at','handoff_returned'=>'handoff_returned_at','conv'=>'conv_recorded_at'];
    $groupValues[$g]['assignments']++;
    foreach ($fields as $counter=>$divisor) {
        if ($markers && $id % $divisor === 0) { $row[$columns[$counter]]=$created; $groupValues[$g][$counter]++; }
    }
    $stored=et_full_row($source,$row);
    if ($markers) { $expected[$id]=Kiwi_Retention_Archive_Reader::snapshot($source,$stored); }
};
$wpdb->query('START TRANSACTION');
for ($id=1; $id<=$n; $id++) { $insert($id,'2026-07-01 01:00:00',true); }
$insert($n+1,'2026-07-14 00:00:00',false);
$insert($n+2,'2026-10-01 00:00:00',false);
$wpdb->query('COMMIT');
$saveSummaries = static function (bool $initial) use (&$groupValues, $groupCount, $summary, $wpdb): void {
    foreach ($groupValues as $g=>$values) {
        $values = sms_test_summary_values($values);
        if ($initial) { $wpdb->insert($summary, $values+['created_at'=>'2026-07-01','updated_at'=>'2026-10-12',
            'landing_key'=>'fixture192-throughput','service_key'=>'fixture192-service','variant_key'=>'v'.$g,
            'seed'=>'fixture','allocation_version'=>'experiment']); }
        else { $wpdb->update($summary,$values,['variant_key'=>'v'.$g]); }
    }
};
$saveSummaries(true);
$created=$service->run_source($key,'manual');
$run=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.$runs->get_table_name().' WHERE run_id=%s',$created['run_id']),ARRAY_A);
et_check(is_array($run) && (int)$run['eligible_rows']===$n, 'Synthetic benchmark freezes exactly the expected original candidates');
$insert($n+3,'2026-07-01 02:00:00',false);
$saveSummaries(false);
et_check($run['worker_phase']==='sms_archive' && $run['gate_status']==='not_required' && (int)$run['deleted_rows']===0,
    'The public source and worker entry points reach the archive stage before any deletion');
$summaryBefore=$wpdb->get_results('SELECT * FROM '.$summary.' ORDER BY id',ARRAY_A);
$points=[];
$first=null;
if ($mode === 'interrupted-loop') {
    $writes=0;$inject=null;
    $inject=static function () use (&$writes,&$inject,$archive,$wpdb): void {
        $writes++;
        if ($writes===1) { $archive->after_write=$inject; }
        elseif ($writes===2) { $wpdb->fail_audit_once=true; }
    };
    $archive->after_write=$inject;$interrupted=false;
    for($i=0;$i<30;$i++){
        $result=$service->run_worker($key);$observed=$runs->find_run_by_id((int)$run['id']);
        if(!empty($result['error_code'])){$interrupted=true;break;}
    }
    et_check($interrupted && $writes===2 && (int)$observed['archived_rows']===500 && (int)$observed['deleted_rows']===500,
        'An unacknowledged second copy stops further work while retaining the first committed deletion and audit');
    et_check((int)$wpdb->get_var('SELECT COUNT(*) FROM '.$source['source_table'])===$n+3-500,
        'An unacknowledged later package never authorizes additional original deletion');
    $run=$observed;$archive->after_write=null;
} elseif ($mode === 'budget') {
    $config->rows=750;
    $first=$step($run);
    $p=end($points);
    et_check($p['archived_delta']===500 && $p['deleted_delta']===250,'A 750 row-action budget confirms 500 copies and 250 deletes in the same public call');
    $run=$first;
} elseif ($mode === 'deadline') {
    $config->seconds=1; $archive->delay=1100000;
    $first=$step($run);
    et_check((int)$first['archived_rows']===500 && (int)$first['deleted_rows']===0,
        'A slow committed copy may finish, but no next delete starts after the one-second deadline');
    $config->seconds=60; $archive->delay=0; $run=$first;
}
if ($run['finished_at']===null) { $run=$complete($run); }
et_check($run['status']==='completed' && (int)$run['archived_rows']===$n && (int)$run['deleted_rows']===$n,
    'All synthetic eligible originals are archived and deleted exactly once');
et_check(array_map('intval',$wpdb->get_col('SELECT id FROM '.$source['source_table'].' ORDER BY id'))===[$n+1,$n+2,$n+3],
    'Cutoff-equal, recent and later old imports beyond the frozen upper ID remain untouched');
et_check($wpdb->get_results('SELECT * FROM '.$summary.' ORDER BY id',ARRAY_A)===$summaryBefore,
    'All summary counters and five rates remain unchanged by the archive optimization');
$reader=new Kiwi_Retention_Archive_Reader();$verified=0;
try {
    foreach(array_chunk(array_keys($expected),500) as $page){
        $copies=$reader->receipted_rows($source,$run['archive_db_path'],$page);
        foreach($page as $id){if(empty($copies[$id]['verified'])||Kiwi_Retention_Archive_Reader::snapshot($source,$copies[$id]['row'])!==$expected[$id]){throw new RuntimeException('fixture192_payload_or_receipt_mismatch');}$verified++;}
    }
} finally {$reader->close();}
et_check($verified===$n,'Every synthetic deleted ID has its full unchanged payload and exact confirmed SQLite receipt');
$sql=new PDO('sqlite:'.$run['archive_db_path']);
$maxBatch=(int)$sql->query('SELECT MAX(n) FROM (SELECT COUNT(*) n FROM archive_batch_rows GROUP BY archive_batch_id)')->fetchColumn();
et_check($maxBatch<=500,'Every committed archive package retains the original maximum of 500 IDs');
if($mode==='budget'){et_check(max(array_map(static fn($p)=>$p['archived_delta']+$p['deleted_delta'],$points))<=750,'All repeated public calls obey the small budget, including resumed partial receipts');}
$report=['mode'=>$mode,'rows'=>$n,'worker_archive_calls'=>count($points),'active_worker_seconds'=>array_sum(array_column($points,'seconds')),
    'max_worker_seconds'=>max(array_column($points,'seconds')),'peak_php_memory_bytes'=>memory_get_peak_usage(true),'verified_payloads'=>$verified,
    'max_rows_per_sqlite_batch'=>$maxBatch,'final_status'=>$run['status'],'points'=>$points,'first_call'=>$first?['archived'=>$first['archived_rows'],'deleted'=>$first['deleted_rows']]:null];
echo 'BENCH_RESULT ',json_encode($report,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";

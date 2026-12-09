<?php

require_once __DIR__ . '/retention-sms-test-support.php';
require_once __DIR__ . '/retention-sms-sales-fixture.php';
$full = ($argv[2] ?? '') === 'full';
$historyCount = $full ? 660902 : 5000;
$historySplit = $full ? 249000 : 2500;
$candidateCount = $full ? 4242 : 40;
$protectedCount = $full ? 26176 : 100;
$saleCount = 300;
$root = sys_get_temp_dir() . '/kiwi-sms192-scale-sales201-' . bin2hex(random_bytes(8));
mkdir($root . '/sqlite',0700,true);
echo 'SALES_SCALE_FIXTURE ',json_encode(['root'=>$root,'database'=>$database,'historical_ids'=>$historyCount,'sales'=>$saleCount]),"\n";flush();
$GLOBALS['engagement_test_now']='2026-11-30 00:30:00';
sms_test_create_tables();$f=sms_test_components($root);$source=Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$table=$source['source_table'];$summary=$wpdb->prefix.'kiwi_sms_body_variant_summary';
$template=et_full_row($source,['id'=>1,'created_at'=>'2026-01-01 01:00:00','updated_at'=>'2026-01-01 01:00:00']);
$wpdb->query('DELETE FROM '.$table);$columns=array_keys($template);$groups=[];
$canonical=static function(array $row)use($columns):string{$out=[];foreach($columns as $c){$out[$c]=$row[$c]===null?null:(string)$row[$c];}return json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";};
$rowFor=static function(int $id,int $ordinal,string $date)use($template,&$groups):array{
    $g=$ordinal%100===0?87+(intdiv($ordinal,100)%39):$ordinal%87;
    $key=['landing_key'=>'fixture201_landing_'.intdiv($g,32),'service_key'=>'nth_fr_one_off_jplay',
        'variant_key'=>'fixture201_variant_'.$g,'seed'=>'Fixture201SeedValue_'.($g%2),'allocation_version'=>'sales_retention_history_201'];
    $row=array_replace($template,$key,['id'=>$id,'created_at'=>$date,'updated_at'=>$date,'provider_key'=>'nth',
        'country'=>'FR','keyword'=>'PLAY','shortcode'=>'00000','transaction_id'=>'txn_fixture201_'.$id,
        'visible_token'=>'Fixture201_'.$id,'sms_body'=>'PLAY Fixture201_'.$id,
        'raw_context'=>json_encode(['fixture'=>'sales201','id'=>$id,'padding'=>str_repeat('x',1024)]),
        'cta1_recorded_at'=>$id%2===0?$date:null,'handoff_attempted_at'=>$id%3===0?$date:null,
        'handoff_hidden_at'=>$id%3===0&&$id%9!==0?$date:null,'handoff_no_hide_at'=>$id%9===0?$date:null,
        'handoff_returned_at'=>$id%12===0?$date:null,'conv_recorded_at'=>$id%20===0?$date:null]);
    $groups[$g]=$groups[$g]??['key'=>$key,'counts'=>array_fill_keys(array_keys(Kiwi_Retention_Sms_Statistics::MARKERS),0)];
    foreach(Kiwi_Retention_Sms_Statistics::MARKERS as $counter=>$field){if($row[$field]!==null)++$groups[$g]['counts'][$counter];}
    return $row;
};
$manifest=[];$packet=[];$packetNumber=0;$historicalDigest=hash_init('sha256');$saleOriginals=[];
$path=$f['archive']->resolve_archive_db_path();$lock=$f['lock']->acquire_for_archive($path);
$flush=static function()use(&$packet,&$packetNumber,&$manifest,$f,$source,$path):void{
    if(!$packet)return;$batch='sms_body_variant_assignments_20261130003000_'.sprintf('%08x',++$packetNumber);
    $result=$f['archive']->archive_snapshot_batch($source,$packet,'2026-09-01 00:00:00',$batch,$path);
    if(empty($result['success']))throw new RuntimeException('history_fixture_archive_failed');
    $members=[];foreach($packet as $row){$key=Kiwi_Retention_Sms_Statistics::group_key($row);$g=json_encode($key);$members[$g]['group']=$key;$members[$g]['ids'][]=(int)$row['id'];}
    foreach($members as $entry){$manifest[]=['batch_id'=>$batch]+$entry;}$packet=[];
};
for($i=1;$i<=$historyCount;$i++){
    $id=$i+intdiv($i*24,$historyCount);$date=(new DateTimeImmutable('2026-01-01'))->modify('+'.intdiv($i-1,2747).' days')->format('Y-m-d').' 01:00:00';
    $row=$rowFor($id,$i,$date);hash_update($historicalDigest,$canonical($row));if($i>$historySplit&&$i<=$historySplit+$saleCount)$saleOriginals[]=$row;
    $packet[]=$row;if(count($packet)===500)$flush();
}
$flush();$f['lock']->release($lock['handle']);$historyMax=$id;$historicalFingerprint=hash_final($historicalDigest);
$historicalAudits=[];$manifestCounts=[];$historyBytes=0;
foreach([['older',0,$historySplit,'failed'],['newer',$historySplit,$historyCount,'completed']] as [$name,$from,$to,$status]){
    $entries=array_values(array_filter($manifest,static fn($e)=>($n=hexdec(substr($e['batch_id'],-8)))>$from/500&&$n<=ceil($to/500)));
    $historyState=['deleted_batches'=>$entries];$historyBytes+=strlen(json_encode($historyState));
    $historical=$f['runs']->create_run(['run_id'=>'sales201-history-'.$name,'source_key'=>$source['source_key'],'source_table'=>$table,
        'status'=>$status,'worker_phase'=>$status,'enabled'=>1,'dry_run'=>0,'started_at'=>'2026-11-30 00:00:00',
        'finished_at'=>'2026-11-30 01:00:00','archived_rows'=>$to-$from,'deleted_rows'=>$to-$from,
        'archive_db_path'=>$path,'gate_results_json'=>$historyState]);
    $historicalAudits[]=$historical;$manifestCounts[$historical]=count($entries);
}
unset($manifest,$historyState,$entries,$packet,$row);
et_check(!$full||$historyBytes>=32000000,'Historical JSON reaches the selected profile size: '.$historyBytes.' bytes');
foreach($saleOriginals as $i=>$row){sms_sales_fixture_sale($row,$i+1,'2026-12-01 01:00:00');$g=Kiwi_Retention_Sms_Statistics::group_id($row);foreach($groups as &$group){if(Kiwi_Retention_Sms_Statistics::group_id($group['key'])===$g){++$group['counts']['conv'];break;}}unset($group);}
unset($saleOriginals,$row);
$GLOBALS['engagement_test_now']='2026-12-09 16:00:00';
$insert=static function(array $rows)use($wpdb,$table,$columns):void{
    if(!$rows)return;$marks='('.implode(',',array_fill(0,count($columns),'?')).')';$args=[];foreach($rows as $r)foreach($columns as $c)$args[]=$r[$c];
    $q=$wpdb->pdo->prepare('INSERT INTO '.$table.' (`'.implode('`,`',$columns).'`) VALUES '.implode(',',array_fill(0,count($rows),$marks)));$q->execute($args);
};
$rows=[];$candidateDigest=hash_init('sha256');$candidateIds=[];
for($i=1;$i<=$candidateCount+$protectedCount;$i++){
    $date=$i<=$candidateCount?'2026-09-'.sprintf('%02d',1+(($i-1)%9)).' 01:00:00':($i===$candidateCount+1?'2026-09-10 00:00:00':'2026-10-01 01:00:00');
    $row=$rowFor($historyMax+$i,$historyCount+$i,$date);$rows[]=$row;
    if($i<=$candidateCount){$candidateIds[]=(int)$row['id'];hash_update($candidateDigest,$canonical($row));}
    if(count($rows)===500){$insert($rows);$rows=[];}
}
$insert($rows);unset($rows,$row);$frozenMax=$historyMax+$candidateCount+$protectedCount;$candidateFingerprint=hash_final($candidateDigest);
$deficitGroup=null;foreach($groups as $g=>$group){$eligible=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$table.' WHERE variant_key=%s AND created_at<%s',$group['key']['variant_key'],'2026-09-10 00:00:00'));if((int)$eligible>0&&$group['counts']['conv']>2){$deficitGroup=$g;break;}}
foreach($groups as $g=>$group){$counts=$group['counts'];if($g===$deficitGroup)$counts['conv']-=min(50,$counts['conv']);$wpdb->insert($summary,$group['key']+sms_test_summary_values($counts)+['created_at'=>'2026-01-01','updated_at'=>'2026-12-09']);}
$protectedDigest=hash_init('sha256');foreach($wpdb->pdo->query('SELECT * FROM '.$table.' WHERE created_at>=\'2026-09-10 00:00:00\' ORDER BY id',PDO::FETCH_ASSOC) as $row)hash_update($protectedDigest,$canonical($row));$protectedFingerprint=hash_final($protectedDigest);
$oldHashes=[];foreach($historicalAudits as $audit)$oldHashes[$audit]=$wpdb->get_var('SELECT SHA2(gate_results_json,256) FROM '.$f['runs']->get_table_name().' WHERE id='.$audit);
(new Kiwi_Operational_Event_Service())->record_failure(['area'=>'retention','severity'=>'error','event_type'=>'retention_cleanup_timeout',
    'correlation_key'=>'retention_sms_body_variant_assignments','idempotency_key'=>'sales201-old-timeout',
    'reference_type'=>'retention_cleanup_run','reference_id'=>'sales201-earlier','message'=>'Controlled earlier timeout']);
$context=['database'=>$database,'root'=>$root,'now'=>$GLOBALS['engagement_test_now'],'cron'=>[],'action'=>'scheduler','row_budget'=>min(50000,$historyCount)];
$contextPath=$root.'/context.json';$records=[];$started=microtime(true);$salesCheckpoint=null;$killed=false;$firstRun=null;
for($step=0;$step<500;$step++){
    $record=sms_test_child($context,$contextPath);$records[]=$record;$run=$record['run'];
    $firstRun=$firstRun??$run['run_id'];et_check($run['run_id']===$firstRun,'The large history run retains its identity at callback '.$step);
    if($run['status']==='failed')throw new RuntimeException('Large sales flow failed: '.json_encode($record));
    $stored=$wpdb->get_row('SELECT * FROM '.$f['runs']->get_table_name().' WHERE id='.(int)$run['id']);$state=json_decode($stored['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
    echo 'SALES_SCALE_PROGRESS ',json_encode(['step'=>$step,'seconds'=>microtime(true)-$started,'phase'=>$run['worker_phase'],
        'progress_phase'=>$state['progress']['phase']??null,'cursor'=>$state['progress']['cursor']??null,'archived'=>$run['archived_rows'],'deleted'=>$run['deleted_rows'],
        'sale_reads'=>$record['sale_reads'],'history_reads'=>$record['history_reads'],'callback_seconds'=>$record['seconds']]),"\n";flush();
    if($run['finished_at']!==null)break;
    $context['action']='worker';$context['cron']=array_values(array_filter($record['cron'],static fn($e)=>$e['hook']!=='kiwi_retention_cleanup_worker'||$e['args']!==['sms_body_variant_assignments']));
    if(!$killed&&$run['worker_phase']==='sms_statistics'){
        if(($state['progress']['phase']??null)==='archive'&&$state['progress']['cursor']>=$historyMax)$context['row_budget']=1;
        if(($state['progress']['phase']??null)==='evidence'){
            $auditCursor=$state['progress']['audit_cursor']??[];
            $nextAudit=$auditCursor['active']['id']??null;
            if($nextAudit===null)foreach($historicalAudits as $audit){if($audit>(int)($auditCursor['last_id']??0)){$nextAudit=$audit;break;}}
            $context['row_budget']=$nextAudit===null?1:min(50000,max(1,$manifestCounts[$nextAudit]-(int)($auditCursor['active']['offset']??0)));
        }
    }
    if(($state['progress']['phase']??null)==='sales'){
        if($killed){$context['row_budget']=50000;}
        elseif((int)$state['progress']['cursor']===0){$context['row_budget']=5;}
        elseif(!$killed){
            $salesCheckpoint=['cursor'=>$state['progress']['cursor'],'gate_hash'=>$run['state_sha256'],'worker_runs'=>$stored['worker_runs']];
            et_check($salesCheckpoint['cursor']>0&&$salesCheckpoint['cursor']<$saleCount,'Large real Sales path persists a partial cursor');
            $killContext=$context;$killContext['row_budget']=50000;$killContext['kill_after_sales_reads']=2;
            file_put_contents($contextPath,json_encode($killContext));$environment=getenv();$environment['KIWI_RETENTION_TEST_DATABASE']=$database;
            $child=proc_open([PHP_BINARY,'-d','memory_limit='.ini_get('memory_limit'),__DIR__.'/retention-engagement-tests.php','--sms-scale-child',$contextPath],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$environment);fclose($pipes[0]);
            $limit=microtime(true)+120;while(!is_file($root.'/sales-kill-ready.json')&&microtime(true)<$limit)usleep(20000);
            if(!is_file($root.'/sales-kill-ready.json')){proc_terminate($child,9);throw new RuntimeException('Missing owned child kill boundary');}
            $ready=json_decode(file_get_contents($root.'/sales-kill-ready.json'),true);$process=proc_get_status($child);
            et_check($ready['pid']===$process['pid']&&$ready['reads']===2,'The abort targets only the owned child inside the real second Sales lookup');
            proc_terminate($child,9);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);proc_close($child);
            $after=$wpdb->get_row('SELECT * FROM '.$f['runs']->get_table_name().' WHERE id='.(int)$run['id']);
            et_check(hash('sha256',$after['gate_results_json'])===$salesCheckpoint['gate_hash']
                &&(int)$after['worker_runs']===(int)$salesCheckpoint['worker_runs'],'SIGKILL preserves the last committed Sales cursor and counts');
            $killed=true;$context['action']='scheduler';$context['row_budget']=50000;
        }
    }
    if(!$killed&&($state['progress']['phase']??null)==='orphans')$context['row_budget']=1;
}
et_check($killed&&$run['status']==='completed'&&(int)$run['archived_rows']===$candidateCount&&(int)$run['deleted_rows']===$candidateCount,
    'The entire large-history pipeline finishes after hard abort and public scheduler/worker continuation');
et_check((int)$wpdb->get_var('SELECT COUNT(*) FROM '.$table.' WHERE id<='.$frozenMax.' AND created_at<\'2026-09-10 00:00:00\'')===0,'All and only frozen eligible rows are removed');
$digest=hash_init('sha256');$remaining=0;foreach($wpdb->pdo->query('SELECT * FROM '.$table.' ORDER BY id',PDO::FETCH_ASSOC) as $row){hash_update($digest,$canonical($row));++$remaining;}
et_check($remaining===$protectedCount&&hash_final($digest)===$protectedFingerprint,'Every protected original is byte-identical after the full run');
foreach($groups as $group){$actual=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.$summary.' WHERE variant_key=%s',$group['key']['variant_key']));foreach(sms_test_summary_values($group['counts']) as $field=>$expected){if((float)$actual[$field]!== (float)$expected)throw new RuntimeException('Wrong final summary '.$field);}}
et_check(true,'All seven counters and rates, including the deliberate deficit, match independent expected groups');
$pdo=new PDO('sqlite:file:'.$path.'?mode=ro&immutable=1');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->exec('PRAGMA query_only=ON');
$digest=hash_init('sha256');foreach($pdo->query('SELECT * FROM "'.$table.'" WHERE _source_pk<='.$historyMax.' ORDER BY _source_pk',PDO::FETCH_ASSOC) as $row)hash_update($digest,$canonical($row));
et_check(hash_final($digest)===$historicalFingerprint,'All historical original payloads remain unchanged');
$digest=hash_init('sha256');$owners=[];foreach($state['deleted_batches']??[] as $batch){foreach($batch['ids'] as $id){if(isset($owners[$id]))throw new RuntimeException('Duplicate new deletion owner');$owners[$id]=$batch['batch_id'];}}
$receipt=$pdo->prepare("SELECT COUNT(*) FROM archive_batch_rows r JOIN archive_batches b ON b.archive_batch_id=r.archive_batch_id WHERE r.archive_batch_id=? AND r.source_pk=? AND b.source_key=? AND b.source_table=? AND b.archive_db_path=? AND b.status='success' AND b.finished_at IS NOT NULL");
$query=$pdo->query('SELECT * FROM "'.$table.'" WHERE _source_pk>'.$historyMax.' ORDER BY _source_pk');$verified=0;
while($row=$query->fetch(PDO::FETCH_ASSOC)){$id=(int)$row['_source_pk'];if(($owners[$id]??null)!==$row['_archive_batch_id'])throw new RuntimeException('Wrong deletion receipt owner');$receipt->execute([$row['_archive_batch_id'],$id,$source['source_key'],$table,$path]);if((int)$receipt->fetchColumn()!==1)throw new RuntimeException('Missing exact new receipt');hash_update($digest,$canonical($row));++$verified;}
$ownedIds=array_map('intval',array_keys($owners));sort($ownedIds);
et_check($verified===$candidateCount&&$ownedIds===$candidateIds&&hash_final($digest)===$candidateFingerprint,'Every new archived/deleted original has its full payload and exact current receipt');
foreach($oldHashes as $audit=>$hash)et_check($wpdb->get_var('SELECT SHA2(gate_results_json,256) FROM '.$f['runs']->get_table_name().' WHERE id='.$audit)===$hash,'The historical audit '.$audit.' is unchanged');
et_check($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','The complete resulting archive passes integrity_check');
$lifecycle=$wpdb->get_col("SELECT lifecycle_action FROM t72_kiwi_operational_events WHERE correlation_key='retention_sms_body_variant_assignments' ORDER BY id");
et_check($lifecycle===['raised','resolved'],'Durable success produces the ordinary idempotent timeout recovery');
$result=['profile'=>$full?'full':'smoke','historical_ids'=>$historyCount,'historical_json_bytes'=>$historyBytes,'historical_sales'=>$saleCount,
    'historical_audits'=>count($historicalAudits),'history_split'=>[$historySplit,$historyCount-$historySplit],
    'new_candidates'=>$candidateCount,'protected_rows'=>$protectedCount,'hard_abort'=>true,'saved_sales_cursor'=>$salesCheckpoint['cursor'],
    'callbacks'=>count($records),'callback_seconds'=>array_sum(array_column($records,'seconds')),'wall_seconds'=>microtime(true)-$started,
    'max_callback_seconds'=>max(array_column($records,'seconds')),'max_php_bytes'=>max(array_column($records,'peak_php_bytes')),
    'actual_sale_reads'=>array_sum(array_column($records,'sale_reads')),'history_reads'=>array_sum(array_column($records,'history_reads')),
    'run'=>$run,'fixture_root'=>$root,'verified'=>true];
if(getenv('KIWI_SMS_SALES_RESULT'))file_put_contents(getenv('KIWI_SMS_SALES_RESULT'),json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
echo 'SALES_SCALE_RESULT ',json_encode($result),"\n";

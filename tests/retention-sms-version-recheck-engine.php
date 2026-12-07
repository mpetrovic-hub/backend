<?php

$group=['landing_key'=>'version198','service_key'=>'sms198','variant_key'=>'bare_id','seed'=>'','allocation_version'=>'legacy'];
foreach ([1,2,3] as $id) {
    $created=$id===3?'2026-10-01 00:00:00':'2026-01-01 00:00:00';
    et_full_row($source,$group+['id'=>$id,'created_at'=>$created,'updated_at'=>$created,
        'visible_token'=>'VersionToken'.$id,'transaction_id'=>'version_txn_'.$id]);
}
$wpdb->insert($wpdb->prefix.'kiwi_sms_body_variant_summary',$group+['assignments'=>3,'created_at'=>'2026-01-01','updated_at'=>'2026-10-01']);
$run=$until($start(),static fn(array $row):bool=>$row['worker_phase']==='sms_archive');
$run=$step($run);
$before=json_decode($run['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
$groupId=Kiwi_Retention_Sms_Statistics::group_id($group);
et_check((int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
    'The version fixture has a genuine committed copy and a partial delete before the change');
if (($argv[2]??'')==='legacy-missing') {
    unset($before['group_definition_schema']);
    if(isset($before['measurement'])) {unset($before['measurement']['group_definition_schema']);}
    $wpdb->update($runs->get_table_name(),['gate_results_json'=>wp_json_encode($before)],['id'=>$run['id']]);
}
if (($argv[2]??'')==='unconfirmed') {
    $before['progress']['in_flight']=[$groupId];
    $wpdb->update($runs->get_table_name(),['worker_phase'=>'sms_correcting','gate_results_json'=>wp_json_encode($before)],['id'=>$run['id']]);
}
if (($argv[2]??'')==='unknown-phase') {
    $wpdb->update($runs->get_table_name(),['worker_phase'=>'unknown_phase'],['id'=>$run['id']]);
}
$wpdb->metadata_version='12.3.4-controlled-metadata';
if (($argv[2]??'')==='weights') {$wpdb->change_comparison_weights=true;}
$run=$step($run);
$changed=json_decode($run['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
if (($argv[2]??'')==='unknown-phase') {
    et_check($run['status']==='failed' && $run['error_code']==='sms_run_evidence_failed'
        && (int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
        'A version change cannot convert an unknown worker phase into a resumable review');
} elseif (($argv[2]??'')==='unconfirmed') {
    et_check($run['status']==='failed' && $run['error_code']==='sms_correction_interrupted'
        && ($changed['groups'][$groupId]['correction']['status']??'')==='unconfirmed'
        && (int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
        'A version change never discards or replays an unconfirmed correction intent');
} elseif (in_array($argv[2]??'', ['legacy-missing','weights'], true)) {
    et_check($run['status']==='failed' && $run['error_code']==='sms_group_schema_changed'
        && (int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
        'Unknown legacy definitions or changed actual group weights remain fail-closed without another deletion');
} else {
    et_check($run['status']==='running' && $run['worker_phase']==='sms_recheck',
        'A version-label-only change starts a full recheck instead of closing the same open run');
    et_check((int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1
        && $changed['group_schema']!==$before['group_schema']
        && $changed['group_definition_schema']===$before['group_definition_schema']
        && $changed['groups'][$groupId]['initial_mysql_baseline']===$before['groups'][$groupId]['initial_mysql_baseline']
        && $changed['pending_archive']===$before['pending_archive']
        && $changed['deleted_batches']===$before['deleted_batches']
        && !isset($changed['groups'][$groupId]['after']),
        'Revalidation preserves scope, first baseline, pending packet and receipts while withdrawing the old group release');
    $finished=$until($run,static fn(array $row):bool=>$row['finished_at']!==null);
    et_check($finished['status']==='completed' && (int)$finished['archived_rows']===2 && (int)$finished['deleted_rows']===2
        && $originals->find_assignment_by_id(3)!==null,
        'The same revalidated run finishes its pending packet once and retains the recent control');
}
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

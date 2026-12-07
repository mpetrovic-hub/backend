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
if (in_array($argv[2]??'', ['legacy-missing','legacy-same'], true)) {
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
if (($argv[2]??'')==='invalid-proof') {
    $before['group_definition_schema']=null;
    $wpdb->update($runs->get_table_name(),['gate_results_json'=>wp_json_encode($before)],['id'=>$run['id']]);
}
if (($argv[2]??'')==='definition-type') {
    $wpdb->pdo->exec("ALTER TABLE {$wpdb->prefix}kiwi_sms_body_variant_summary MODIFY seed CHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci NOT NULL DEFAULT ''");
} elseif (($argv[2]??'')==='definition-nullable') {
    $wpdb->pdo->exec("ALTER TABLE {$source['source_table']} MODIFY seed VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci NULL DEFAULT NULL");
} elseif (!in_array($argv[2]??'', ['legacy-same','invalid-proof'], true)) { $wpdb->metadata_version='12.3.4-controlled-metadata'; }
if (($argv[2]??'')==='weights') {$wpdb->change_comparison_weights=true;}
$run=$step($run);
$changed=json_decode($run['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
if (($argv[2]??'')==='invalid-proof') {
    et_check($run['status']==='failed' && $run['error_code']==='sms_group_schema_changed'
        && (int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
        'An explicitly null definition proof is rejected rather than downgraded to an absent legacy field');
} elseif (($argv[2]??'')==='legacy-same') {
    $finished=$until($run,static fn(array $row):bool=>$row['finished_at']!==null);
    $stored=json_decode($finished['gate_results_json'],true,512,JSON_THROW_ON_ERROR);
    et_check($finished['status']==='completed' && !array_key_exists('group_definition_schema',$stored)
        && (int)$finished['deleted_rows']===2,
        'An unchanged legacy checkpoint completes without inventing retrospective definition proof');
} elseif (in_array($argv[2]??'', ['definition-type','definition-nullable'], true)) {
    et_check($run['status']==='failed' && $run['error_code']==='sms_group_schema_changed'
        && (int)$run['archived_rows']===2 && (int)$run['deleted_rows']===1,
        'Real type/nullability DDL is detected without relying on a version-label change');
} elseif (($argv[2]??'')==='unknown-phase') {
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

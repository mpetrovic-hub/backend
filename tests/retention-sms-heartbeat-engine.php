<?php

et_full_row($source,['id'=>1,'created_at'=>'2026-01-01 00:00:00','updated_at'=>'2026-01-01 00:00:00',
    'landing_key'=>'heartbeat','service_key'=>'sms','variant_key'=>'v1','seed'=>'','allocation_version'=>'test',
    'transaction_id'=>'heartbeat_txn','visible_token'=>'HeartbeatToken']);
$wpdb->insert($wpdb->prefix.'kiwi_sms_body_variant_summary',['created_at'=>'2026-01-01','updated_at'=>'2026-01-01',
    'landing_key'=>'heartbeat','service_key'=>'sms','variant_key'=>'v1','seed'=>'','allocation_version'=>'test','assignments'=>1]);
$run=$start();$before=$runs->find_run_by_id((int)$run['id']);
$table=$runs->get_table_name();
$wpdb->pdo->exec("CREATE TRIGGER start_audit_fault BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN
    IF NEW.worker_last_started_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled start write failure'; END IF; END");
$blocked=$step($run);
et_check(($GLOBALS['sms_live_last_step']['error_code']??'')==='sms_start_audit_unconfirmed'
    && $blocked['worker_last_started_at']===null && (int)$blocked['worker_runs']===0
    && (int)$blocked['archived_rows']===0 && (int)$blocked['deleted_rows']===0,
    'An unpersisted start marker prevents all SMS work without advancing the worker counter');
$wpdb->pdo->exec('DROP TRIGGER start_audit_fault');
$wpdb->fail_run_audit_reads=1;
$blocked=$step($run);
et_check(($GLOBALS['sms_live_last_step']['error_code']??'')==='sms_start_audit_unconfirmed'
    && $blocked['worker_last_started_at']!==null && (int)$blocked['worker_runs']===0
    && $originals->find_assignment_by_id(1)!==null,
    'A committed but unreadable start marker also prevents data work');
$GLOBALS['engagement_test_now']='2026-10-12 12:00:01';
$finished=$until($blocked,static fn(array $row):bool=>$row['finished_at']!==null);
et_check($finished['status']==='completed' && (int)$finished['deleted_rows']===1
    && $finished['worker_last_started_at']!==null && $finished['worker_last_finished_at']!==null,
    'A regular retry confirms its start and finishes the same frozen run');
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

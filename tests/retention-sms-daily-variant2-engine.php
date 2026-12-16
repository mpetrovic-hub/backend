<?php

require_once __DIR__ . '/retention-sms-test-support.php';

sms_test_create_tables();
$root = sys_get_temp_dir() . '/kiwi-sms-daily-' . bin2hex(random_bytes(8));
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/sqlite/*') ?: [] as $file) {
        if (is_file($file)) { unlink($file); }
    }
    if (is_dir($root . '/sqlite')) { rmdir($root . '/sqlite'); }
    if (is_dir($root)) { rmdir($root); }
});
$case = $argv[2] ?? 'normal';
if (!in_array($case, ['normal','copy-missing','receipt-missing','incident-failure','protection','changed'], true)) {
    throw new InvalidArgumentException('Unknown Variant 2 scenario');
}
$fixture = sms_test_components($root, 223);
$key = $fixture['key'];
$config = $fixture['config'];
$runs = $fixture['runs'];
$plugin = $fixture['plugin'];
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$table = $source['source_table'];
$GLOBALS['engagement_test_now'] = '2026-12-13 03:00:00';
$group = ['landing_key'=>'sms-daily', 'service_key'=>'sms-daily', 'variant_key'=>'bare_id',
    'seed'=>'', 'allocation_version'=>'legacy'];
for ($id = 101; $id <= 273; ++$id) {
    et_full_row($source, $group + ['id'=>$id, 'created_at'=>'2026-09-13 23:59:59',
        'updated_at'=>'2026-09-13 23:59:59', 'visible_token'=>'V2Case' . $id, 'transaction_id'=>'variant_tx_' . $id]);
}
et_full_row($source, $group + ['id'=>501, 'created_at'=>'2026-09-14 00:00:00',
    'updated_at'=>'2026-09-14 00:00:00', 'visible_token'=>'V2Cutoff', 'transaction_id'=>'variant_tx_cutoff']);

$archive = $fixture['archive'];
$path = $archive->resolve_archive_db_path();
$expected = $other->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$old_copy = ['id'=>12, 'visible_token'=>'V2Older', 'transaction_id'=>'variant_tx_older'] + $expected[101];
$archive->archive_snapshot_batch($source, [$old_copy], '2026-09-14 00:00:00', 'older-sms', $path);
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$wpdb->insert($summary, $group + ['assignments'=>174, 'cta1'=>5, 'created_at'=>'2026-09-13',
    'updated_at'=>'2026-09-13']);
$baseline = $other->query("SELECT * FROM {$summary}")->fetchAll(PDO::FETCH_ASSOC);
$old_run = $runs->create_run(['run_id'=>'prior_sms_run', 'source_key'=>$key, 'source_table'=>$table,
    'status'=>'completed', 'worker_phase'=>'completed', 'enabled'=>1, 'dry_run'=>0, 'deleted_rows'=>1,
    'started_at'=>'2026-12-12 02:00:00', 'finished_at'=>'2026-12-12 02:08:00',
    'archive_db_path'=>$path, 'gate_status'=>'passed',
    'gate_results_json'=>['deleted_batches'=>[['batch_id'=>'older-sms', 'group'=>$group, 'ids'=>[12]]]]]);
$old_report = $runs->find_run_by_id($old_run);
$events = new Kiwi_Operational_Event_Service();
$event_table = (new Kiwi_Operational_Event_Repository())->get_table_name();
$events->record_failure(['area'=>'retention', 'severity'=>'error', 'event_type'=>'retention_cleanup_group_blocked',
    'correlation_key'=>'retention_sms_group_' . str_repeat('a',64), 'idempotency_key'=>'daily_prior_group',
    'reference_type'=>'retention_cleanup_run', 'reference_id'=>$old_report['run_id'], 'message'=>'Controlled old group finding']);
$group_incidents = static fn(): array => $other->query(
    "SELECT * FROM {$event_table} WHERE event_type='retention_cleanup_group_blocked' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$old_incidents = $group_incidents();
$options_before = $other->query('SELECT * FROM t72_options ORDER BY option_name')->fetchAll(PDO::FETCH_ASSOC);
$wpdb->queries = [];
$scheduled = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
$run = $runs->find_open_run_for_source($key);
et_check($run !== null && $run['run_id'] === $scheduled['run_id']
    && $run['gate_status'] === 'not_required' && $run['worker_phase'] === 'sms_archive'
    && (int) $run['eligible_rows'] === 173
    && $run['cutoff_value'] === '2026-09-14 00:00:00' && (int) $run['target_max_primary_key'] === 501
    && $run['source_key'] === $key && $run['source_table'] === $table && $run['archive_db_path'] === $path,
    'The daily hook admits the frozen 173-candidate live run directly into Variant 2');

$next = wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]);
et_check($next !== false && $next >= time() + $config->get_retention_worker_reschedule_delay_seconds() - 3,
    'The scheduler acknowledges the ordinary source-keyed continuation delay');
$GLOBALS['engagement_test_cron'] = [];
$worker = $plugin->run_retention_cleanup_worker($key);
$partial = $runs->find_run_by_id((int) $run['id']);
et_check($worker['success'] && !empty($worker['schedule_worker'])
    && (int) $partial['archived_rows'] === 173 && (int) $partial['deleted_rows'] === 50
    && (int) $other->query("SELECT COUNT(*) FROM {$table} WHERE id BETWEEN 101 AND 273")->fetchColumn() === 123,
    'A 223-action callback confirms 173 copies and exactly 50 deletions with 123 originals still live');
$packet = json_decode($partial['gate_results_json'], true, 512, JSON_THROW_ON_ERROR)['pending_archive'];
et_check(array_keys($packet['members']) === range(151,273) && array_keys($packet['hashes']) === range(151,273)
    && !isset($packet['counted']), 'The audit keeps exactly the open IDs and their verified payload digests');

$lookup = new Kiwi_Sms_Body_Variant_Service($config, new Kiwi_Sms_Body_Variant_Repository());
$older = $lookup->resolve_assignment_from_visible_token('V2Older');
$newer = $lookup->resolve_assignment_from_visible_token('V2Case101');
et_check(($older['status'] ?? '') === 'found' && ($older['source'] ?? '') === 'archive'
    && ($older['assignment']['transaction_id'] ?? '') === 'variant_tx_older'
    && ($newer['status'] ?? '') === 'found' && ($newer['source'] ?? '') === 'archive'
    && ($newer['assignment']['transaction_id'] ?? '') === 'variant_tx_101',
    'The ordinary lookup resolves both an earlier archived and a newly deleted original by SQLite receipt');

$sqlite = new PDO('sqlite:' . $path);
$copy_rows = $sqlite->query("SELECT * FROM \"{$table}\" WHERE _source_pk BETWEEN 101 AND 273 ORDER BY _source_pk")
    ->fetchAll(PDO::FETCH_ASSOC);
$match = $sqlite->prepare('SELECT COUNT(*) FROM archive_batch_rows r JOIN archive_batches b USING(archive_batch_id)
    WHERE r.source_pk=? AND r.archive_batch_id=? AND b.source_key=? AND b.source_table=?
    AND b.archive_db_path=? AND b.status=\'success\' AND b.finished_at IS NOT NULL AND b.cutoff_column=\'created_at\' AND b.cutoff_value=?');
$proofs = 0;
foreach ($copy_rows as $row) {
    $pk = (int) $row['_source_pk'];
    $original = ['id'=>$pk] + $expected[$pk];
    foreach ($original as $column=>$value) {
        if (!array_key_exists($column, $row)
            || ($value === null ? $row[$column] !== null : (string) $row[$column] !== (string) $value)) {
            throw new RuntimeException('An archived source value diverges from its independent original');
        }
    }
    $match->execute([$pk,$row['_archive_batch_id'],$key,$table,$path,$run['cutoff_value']]);
    $proofs += (int) $match->fetchColumn();
    $match->closeCursor();
}
et_check(count($copy_rows) === 173 && $proofs === 173,
    'Before any further deletes, all 173 full payloads have the exact successful SQLite file and batch receipt');

if (in_array($case, ['copy-missing', 'receipt-missing', 'incident-failure'], true)) {
    $statement = $case === 'copy-missing'
        ? $sqlite->prepare("DELETE FROM \"{$table}\" WHERE _source_pk=?")
        : $sqlite->prepare('DELETE FROM archive_batch_rows WHERE archive_batch_id=? AND source_pk=?');
    $statement->execute($case === 'copy-missing' ? [272] : [$packet['batch_id'],272]);
    unset($match,$statement,$sqlite);
    if ($case === 'incident-failure') {
        $other->exec("CREATE TRIGGER reject_sms_receipt_event BEFORE INSERT ON {$event_table} FOR EACH ROW
            BEGIN IF NEW.event_type='retention_archive_receipt_invalid' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Controlled receipt incident persistence failure';
            END IF; END");
    }
    $config->rows = 20;
    $GLOBALS['engagement_test_cron'] = [];
    $failed = $plugin->run_retention_cleanup_worker($key);
    $blocked = $runs->find_run_by_id((int) $run['id']);
    $private_count = static fn(): int => (int) $other->query("SELECT COUNT(*) FROM {$table} WHERE id BETWEEN 101 AND 273")->fetchColumn();
    $incidents = static fn(): array => $other->query("SELECT * FROM {$event_table} WHERE event_type='retention_archive_receipt_invalid'")
        ->fetchAll(PDO::FETCH_ASSOC);
    et_check(!$failed['success'] && empty($failed['schedule_worker']) && $blocked['status'] === 'blocked'
        && $blocked['worker_phase'] === 'receipt_blocked' && $blocked['archive_integrity_check'] === 'receipt_invalid'
        && $blocked['finished_at'] === null && $blocked['gate_status'] === 'not_required'
        && $blocked['gate_results_json'] === $partial['gate_results_json'] && $private_count() === 123,
        'The first corrupted proof stops the entire open packet, including IDs before the corrupted item and beyond the current budget');
    if ($case === 'incident-failure') {
        et_check($blocked['error_code'] === 'archive_receipt_incident_persist_failed' && $incidents() === [],
            'The audit is durably blocked even when a real MariaDB trigger rejects its critical incident');
        $other->exec('DROP TRIGGER reject_sms_receipt_event');
    }
    $repeated = $plugin->run_retention_cleanup_worker($key);
    $GLOBALS['engagement_test_now'] = '2026-12-14 03:00:00';
    $daily_again = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    $blocked_again = $runs->find_run_by_id((int) $run['id']);
    $event_rows = $incidents();
    et_check($blocked_again['error_code'] === 'archive_receipt_verification_failed'
        && $blocked_again['gate_results_json'] === $blocked['gate_results_json']
        && (int) $blocked_again['deleted_rows'] === 50 && (int) $blocked_again['archived_rows'] === 173
        && $daily_again['run_id'] === $blocked['run_id'] && $repeated['status'] === 'blocked'
        && empty($daily_again['schedule_worker']) && empty($repeated['schedule_worker'])
        && $private_count() === 123 && count($event_rows) === 1 && $event_rows[0]['severity'] === 'critical'
        && $event_rows[0]['reference_id'] === $blocked['run_id']
        && (int) $other->query("SELECT COUNT(*) FROM {$runs->get_table_name()} WHERE source_key='sms_body_variant_assignments'")->fetchColumn() === 2,
        'A further worker and daily entry retain 123 live originals, exactly one critical incident and the same unfinished run');
    return;
}
unset($match,$sqlite);

if ($case === 'protection') {
    $assertWait = static function (string $why) use ($runs,$run,$partial,$plugin,$key,$other,$table): void {
        $GLOBALS['engagement_test_cron'] = [];
        $worker = $plugin->run_retention_cleanup_worker($key);
        $held = $runs->find_run_by_id((int) $run['id']);
        et_check($worker['success'] && $worker['error_code'] === $why && !empty($worker['schedule_worker'])
            && $held['gate_results_json'] === $partial['gate_results_json'] && (int) $held['deleted_rows'] === 50
            && (int) $other->query("SELECT COUNT(*) FROM {$table} WHERE id BETWEEN 101 AND 273")->fetchColumn() === 123,
            'The regular worker retains the task and every remaining original while waiting: ' . $why);
    };
    $file_lock = $fixture['lock']->acquire_for_archive($path);
    et_check($file_lock['acquired'], 'A real separate generation handle can occupy the archive');
    try { $assertWait('archive_lock_active'); }
    finally { $fixture['lock']->release($file_lock['handle']); }
    $staged = $path . '.fixture-missing';
    et_check(rename($path,$staged), 'A controlled local fixture temporarily removes its frozen archive file');
    try { $assertWait('sms_archive_confirmed_file_missing'); }
    finally { rename($staged,$path); }
    $health = new Kiwi_Retention_Archive_Health_Service($config, $archive, $fixture['lock'], $events, run_repository: $runs);
    $attempt = bin2hex(random_bytes(16));
    clearstatcache(true,$path);
    et_check($health->with_new_attempt($attempt,'manual',basename($path),filesize($path))['_exit_code'] === 0,
        'The local archive health service publishes a real pending attempt');
    $assertWait('health_attempt_pending');
    et_check($health->abort($attempt,true)['_exit_code'] === 0, 'The fixture closes its own controlled health attempt');
    $option = Kiwi_Retention_Archive_Health_Store::STATE_OPTION;
    $write_option = $other->prepare('UPDATE t72_options SET option_value=? WHERE option_name=?');
    $read_option = $other->prepare('SELECT option_value FROM t72_options WHERE option_name=?');
    $read_option->execute([$option]);
    $valid = $read_option->fetchColumn();
    $read_option->closeCursor();
    $write_option->execute(['{}',$option]);
    try { $assertWait('health_state_unavailable'); }
    finally { $write_option->execute([$valid,$option]); }
}

if ($case === 'changed') {
    $config->rows = 20;
    $new_value = '{"after_copy":true}';
    $other->prepare("UPDATE {$table} SET raw_context=? WHERE id=151")->execute([$new_value]);
    $next_generation = dirname($path) . '/' . Kiwi_Retention_Archive_Name::build('2026', 2);
    $archive->archive_snapshot_batch($source, [$old_copy], $run['cutoff_value'], 'later-generation', $next_generation);
    $next_generation_digest = hash_file('sha256',$next_generation);
    et_check($archive->resolve_archive_db_path() === $next_generation,
        'The isolated archive directory now offers a higher generation to new runs');
    $GLOBALS['engagement_test_cron'] = [];
    $recopy = $plugin->run_retention_cleanup_worker($key);
    $replanned = $runs->find_run_by_id((int) $run['id']);
    $original = $other->query("SELECT raw_context FROM {$table} WHERE id=151")->fetchColumn();
    et_check($recopy['error_code'] === 'sms_archive_recopy_required' && $original === $new_value
        && (int) $replanned['archived_rows'] === 173 && (int) $replanned['deleted_rows'] === 50,
        'An original modified after its confirmed copy is kept in MySQL until a new package can be checked');
    $GLOBALS['engagement_test_cron'] = [];
    $plugin->run_retention_cleanup_worker($key);
    $rechecked = $runs->find_run_by_id((int) $run['id']);
    $rechecked_archive = new PDO('sqlite:' . $path);
    $new_copy = $rechecked_archive->query("SELECT raw_context,_archive_batch_id FROM \"{$table}\" WHERE _source_pk=151")
        ->fetch(PDO::FETCH_ASSOC);
    et_check($new_copy['raw_context'] === $new_value && $new_copy['_archive_batch_id'] !== $packet['batch_id']
        && (int) $rechecked['archived_rows'] === 173 && (int) $rechecked['deleted_rows'] === 50,
        'The smaller budget confirms the updated full copy with a new receipt before any deletion and without counting it again');
    $rechecked_archive = null;
    $config->rows = 50000;
}

$GLOBALS['engagement_test_cron'] = [];
$worker = $plugin->run_retention_cleanup_worker($key);
$done = $runs->find_run_by_id((int) $run['id']);
et_check($worker['success'] && $done['status'] === 'completed' && $done['worker_phase'] === 'completed'
    && $done['archive_integrity_check'] === 'receipt_verified_external_health_deferred'
    && (int) $done['deleted_rows'] === 173 && $done['archive_db_path'] === $path
    && $other->query("SELECT id FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === [501],
    'The same live run completes with every and only due original archived and deleted');
if ($case === 'changed') {
    et_check(hash_file('sha256',$next_generation) === $next_generation_digest,
        'The resumed live run leaves the later archive generation byte-identical');
}
$app_reads = $wpdb->queries;
$wpdb->queries = null;
et_check(count(array_filter($app_reads, static fn(string $sql): bool => str_contains($sql, 'kiwi_sms_body_variant_summary')
    || preg_match('/SHA2\s*\([^)]*gate_results_json|deleted_batches|AS manifest/i', $sql))) === 0
    && $other->query("SELECT * FROM {$summary}")->fetchAll(PDO::FETCH_ASSOC) === $baseline
    && $runs->find_run_by_id($old_run) === $old_report
    && $group_incidents() === $old_incidents
    && ($case === 'protection'
        || $other->query('SELECT * FROM t72_options ORDER BY option_name')->fetchAll(PDO::FETCH_ASSOC) === $options_before)
    && !str_contains($done['gate_results_json'], 'deleted_batches'),
    'The daily and worker paths never read Summary or historical manifests and preserve old reports and counters');

<?php

require_once __DIR__ . '/retention-sms-test-support.php';
$case = $argv[2] ?? 'after-snapshot';
class Sms_Parity_Test_Archive extends Kiwi_Retention_Sqlite_Archive_Service
{
    public $corrupt_receipt = false;
    public $corrupt_delete_receipt = false;
    public function resolve_existing_archive_db_path_read_only(string $path): string
    {
        $resolved=parent::resolve_existing_archive_db_path_read_only($path);
        $calls=array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,8),'function');
        if ($this->corrupt_delete_receipt && in_array('delete_page',$calls,true) && in_array('checked_copies',$calls,true)) {
            global $wpdb;
            $deleted=$wpdb->get_var("SELECT MAX(deleted_rows) FROM {$wpdb->prefix}kiwi_retention_cleanup_runs WHERE source_key='sms_body_variant_assignments'");
            if ((int)$deleted>0) {
                $this->corrupt_delete_receipt=false;
                $db=new PDO('sqlite:'.$resolved);
                $db->exec("DELETE FROM archive_batch_rows WHERE source_pk=2");
                $db=null;
            }
        }
        return $resolved;
    }
    public function verify_batch_receipt(array $source, string $path, string $batch, array $ids): array
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';
        if ($this->corrupt_receipt && $caller === 'archive_page') {
            $this->corrupt_receipt = false;
            $db = new PDO('sqlite:' . $path);
            $db->prepare('DELETE FROM archive_batch_rows WHERE archive_batch_id=? AND source_pk=?')->execute([$batch, $ids[0]]);
            $db = null;
        }
        return parent::verify_batch_receipt($source, $path, $batch, $ids);
    }
}
$config = new Sms_Retention_Test_Config(); $config->root = $root; $config->rows = 3;
$archive = new Sms_Parity_Test_Archive($config);
$events = new Kiwi_Operational_Event_Service();
$service = new Kiwi_Retention_Cleanup_Service($config, new Kiwi_Retention_Source_Registry(), $runs, $snapshots, $archive, null, $events);
$plugin = new Sms_Retention_Test_Plugin($service);
$last_start = [];
$start = static function () use ($plugin, $key, $runs, $wpdb, &$last_start): array {
    $last_start = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
    if (empty($last_start['run_id'])) { throw new RuntimeException('Parity start not confirmed: ' . json_encode($last_start)); }
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $last_start['run_id']), ARRAY_A);
};
$step = static function (array $run) use ($plugin, $key, $runs): array {
    $GLOBALS['sms_live_last_step'] = $plugin->run_retention_cleanup_worker($key);
    return $runs->find_run_by_id((int) $run['id']);
};
$until = static function (array $run, callable $condition) use ($step): array {
    for ($i=0; $i<100; ++$i) {
        if ($condition($run)) { return $run; }
        if ($run['finished_at'] !== null || $run['status'] === 'blocked') { break; }
        $run = $step($run);
    }
    throw new RuntimeException('Parity boundary not reached: ' . json_encode([$run['status'], $run['worker_phase'], $run['error_code']]));
};
$group = ['landing_key'=>'parity199','service_key'=>'sms199','variant_key'=>'bare_id','seed'=>'','allocation_version'=>'legacy'];
foreach ([1,2,3] as $id) { et_full_row($source, $group + ['id'=>$id,'created_at'=>$id===3?'2026-10-01':'2026-01-01',
    'updated_at'=>'2026-01-01','visible_token'=>'Parity'.$id,'transaction_id'=>'parity_txn_'.$id]); }
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$wpdb->insert($summary, $group + ['assignments'=>3,'created_at'=>'2026-01-01','updated_at'=>'2026-01-01']);
$summaryBefore = $wpdb->get_results('SELECT * FROM ' . $summary, ARRAY_A);
$originalBefore = $wpdb->get_results('SELECT * FROM ' . $source['source_table'] . ' ORDER BY id', ARRAY_A);
$snapshotTable = $snapshots->get_table_name();
$eventTable = (new Kiwi_Operational_Event_Repository())->get_table_name();
$snapshotPhases = static fn(array $r): array => array_column($wpdb->get_results($wpdb->prepare(
    'SELECT * FROM ' . $snapshotTable . ' WHERE source_key=%s AND cleanup_run_id=%s ORDER BY id', $key, $r['run_id']), ARRAY_A), 'snapshot_phase');
$receiptEvents = static fn(): array => $wpdb->get_results("SELECT * FROM {$eventTable} WHERE event_type='retention_archive_receipt_invalid' ORDER BY id", ARRAY_A);
$timeoutActions = static fn(): array => array_column($wpdb->get_results($wpdb->prepare(
    'SELECT * FROM ' . $eventTable . ' WHERE correlation_key=%s ORDER BY id', 'retention_' . $key), ARRAY_A), 'lifecycle_action');
$events->record_failure(['area'=>'retention','severity'=>'error','event_type'=>'retention_cleanup_timeout',
    'correlation_key'=>'retention_' . $key,'idempotency_key'=>'parity_old_timeout','reference_type'=>'retention_cleanup_run',
    'reference_id'=>'parity_old_run','message'=>'Controlled old timeout']);
if (in_array($case, ['disabled','preview','no-op','disabled-before-failure','disabled-after-failure','disabled-commit-ack','disabled-begin-ack','disabled-reconnect','disabled-commit-reconnect','disabled-nested'], true)) {
    $enabled = in_array($case, ['preview','no-op'], true);
    $GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['enabled'] = $enabled;
    $GLOBALS['retention_test_options']['kiwi_retention_settings'][$key]['dry_run'] = $case === 'preview';
    if ($case === 'no-op') { $GLOBALS['engagement_test_now'] = '2026-04-01 12:00:00'; }
    $archive_path = $archive->resolve_archive_db_path();
    $archive->archive_snapshot_batch($source, [$originalBefore[0]], '2026-02-01 00:00:00', 'parity-old', $archive_path);
    $archive_digest = hash_file('sha256', $archive_path);
    $events->record_failure(['area'=>'retention','severity'=>'error','event_type'=>'retention_cleanup_group_blocked',
        'correlation_key'=>'retention_sms_group_' . str_repeat('a', 64),'idempotency_key'=>'parity_old_group',
        'reference_type'=>'retention_cleanup_run','reference_id'=>'parity_old_run','message'=>'Controlled old group finding']);
    $group_events = static fn(): array => $wpdb->get_results(
        "SELECT * FROM {$eventTable} WHERE event_type='retention_cleanup_group_blocked' ORDER BY id", ARRAY_A);
    $group_before = $group_events();
    if (in_array($case, ['disabled-commit-ack','disabled-begin-ack','disabled-reconnect','disabled-commit-reconnect'], true)) {
        $wpdb = new class($wpdb, $case, $database) {
            private $inner;
            private $mode;
            private $database;
            private $observations = 0;
            public $old_connection;
            public $lost = false;
            public function __construct($inner, string $mode, string $database) { $this->inner = $inner; $this->mode=$mode; $this->database=$database; }
            public function __get($name) { return $this->inner->$name; }
            public function __set($name, $value): void { $this->inner->$name = $value; }
            public function __call($name, $args) {
                $switch = $name === 'query' && !$this->lost && (($this->mode === 'disabled-commit-reconnect' && strtoupper(trim($args[0])) === 'COMMIT')
                    || ($this->mode === 'disabled-reconnect' && str_starts_with($args[0], 'INSERT INTO ' . $this->inner->prefix . 'kiwi_retention_table_growth_snapshots') && ++$this->observations === 2));
                if ($switch) {
                    $credentials=json_decode(file_get_contents(getenv('KIWI_RETENTION_TEST_CREDENTIALS_FILE')),true,512,JSON_THROW_ON_ERROR);
                    $this->old_connection=$this->inner->pdo;
                    $this->inner->pdo=new PDO($credentials['dsn'].';dbname='.$this->database,$credentials['username'],$credentials['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                    $this->lost=true;
                }
                $result = $this->inner->$name(...$args);
                $boundary=$this->mode==='disabled-begin-ack'?'START TRANSACTION':'COMMIT';
                if ($name === 'query' && strtoupper(trim($args[0])) === $boundary && !$this->lost) { $this->lost = true; return false; }
                return $result;
            }
        };
    }
    if (in_array($case, ['disabled-begin-ack','disabled-reconnect','disabled-commit-reconnect'], true)) {
        $result=$plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
        if ($wpdb->old_connection instanceof PDO) { $wpdb->old_connection->rollBack(); $wpdb->old_connection=null; }
        et_check($wpdb->lost && !empty($result['retry_source']) && (string)$wpdb->get_var('SELECT @@session.in_transaction')==='0'
            && (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$snapshotTable.' WHERE source_key=%s',$key))===0
            && (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$runs->get_table_name().' WHERE source_key=%s',$key))===0,
            'Lost transaction start or connection cannot leave autocommitted orphan observations: '.$case);
    }
    if ($case === 'disabled-nested') {
        $wpdb->query('START TRANSACTION');
        $wpdb->query("UPDATE {$source['source_table']} SET raw_context='caller-transaction' WHERE id=3");
        $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
        et_check(!empty($result['retry_source']) && (string)$wpdb->get_var('SELECT @@session.in_transaction') === '1'
            && $wpdb->get_var('SELECT raw_context FROM ' . $source['source_table'] . ' WHERE id=3') === 'caller-transaction',
            'Disabled admission neither commits nor rolls back a caller-owned transaction');
        $wpdb->query('ROLLBACK');
    }
    if (str_ends_with($case, 'failure')) {
        $phase = $case === 'disabled-before-failure' ? 'before_cleanup' : 'after_cleanup';
        $wpdb->pdo->exec("CREATE TRIGGER parity_snapshot_failure BEFORE INSERT ON {$snapshotTable} FOR EACH ROW
            BEGIN IF NEW.source_key='sms_body_variant_assignments' AND NEW.snapshot_phase='{$phase}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled parity snapshot refusal'; END IF; END");
        $result = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
        et_check(!empty($result['retry_source']) && $runs->find_open_run_for_source($key) === null
            && (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $runs->get_table_name() . ' WHERE source_key=%s', $key)) === 0
            && (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $snapshotTable . ' WHERE source_key=%s', $key)) === 0,
            'A failed disabled observation leaves neither an open audit nor orphan snapshot rows: ' . $case);
        $wpdb->pdo->exec('DROP TRIGGER parity_snapshot_failure');
    }
    if ($enabled) { $wpdb->queries = []; }
    $run = $start();
    $observation_queries = $enabled ? $wpdb->queries : [];
    if ($enabled) { $wpdb->queries = null; }
    if ($case === 'disabled-commit-ack') { et_check($wpdb->lost, 'The fixture lost a real COMMIT acknowledgement and confirmed the terminal admission by readback'); }
    $candidate_count = $case === 'no-op' ? 0 : 2;
    if ($enabled) {
        $phase = $case === 'preview' ? 'completed' : 'completed_noop';
        et_check($run['status'] === 'completed' && $run['worker_phase'] === $phase
            && (int) $run['dry_run'] === (int) ($case === 'preview') && $run['gate_status'] === 'not_required'
            && $run['archive_integrity_check'] === '' && empty($run['archive_db_path'])
            && (int) $run['eligible_rows'] === $candidate_count
            && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
            'The scheduler records an unchecked SMS gate and zero data work: ' . $case);
        $historical_reads = preg_grep('/kiwi_sms_body_variant_summary|deleted_batches|SHA2\s*\([^)]*gate_results_json|\bAS manifest\b/i', $observation_queries);
        et_check($historical_reads === [], 'Observation reads skip SMS statistics and historical deletion evidence: ' . $case);
    } else {
        et_check($run['worker_phase'] === 'cleanup_disabled' && $last_start['error_code'] === 'cleanup_disabled',
            'The paused source reports cleanup_disabled');
    }
    et_check($run['status'] === ($enabled ? 'completed' : 'skipped') && $run['finished_at'] !== null
        && (int) $run['target_max_primary_key'] === 3 && (int) $run['retention_days_effective'] === 90
        && $snapshotPhases($run) === ['before_cleanup','after_cleanup'], 'The terminal audit keeps its scope and both observations: ' . $case);
    et_check(wp_next_scheduled('kiwi_retention_cleanup_worker', [$key]) === false,
        'The observation does not schedule an SMS data worker: ' . $case);
    et_check(count($group_before) === 1 && $group_events() === $group_before,
        'The earlier SMS group finding retains its lifecycle: ' . $case);
    et_check($wpdb->get_results('SELECT * FROM ' . $source['source_table'] . ' ORDER BY id', ARRAY_A) === $originalBefore
        && $wpdb->get_results('SELECT * FROM ' . $summary, ARRAY_A) === $summaryBefore
        && $archive_digest !== false && hash_file('sha256', $archive_path) === $archive_digest,
        'The observation preserves originals, summary counters and the existing archive');
    et_check($timeoutActions() === ($case === 'no-op' ? ['raised','resolved'] : ['raised']),
        'Only the confirmed real no-op resolves the earlier SMS timeout: ' . $case);
    $measurements = $wpdb->get_results($wpdb->prepare('SELECT eligible_rows_at_cutoff FROM ' . $snapshotTable . ' WHERE cleanup_run_id=%s ORDER BY id', $run['run_id']), ARRAY_A);
    et_check(array_map('intval',array_column($measurements,'eligible_rows_at_cutoff')) === [$candidate_count,$candidate_count],
        'Both observations retain the actual age-candidate count');
} elseif (str_starts_with($case, 'receipt')) {
    $archive->corrupt_receipt = $case !== 'receipt-delete';
    $archive->corrupt_delete_receipt = $case === 'receipt-delete';
    if ($case === 'receipt-event-failure') {
        $wpdb->pdo->exec("CREATE TRIGGER parity_event_failure BEFORE INSERT ON {$eventTable} FOR EACH ROW BEGIN
            IF NEW.event_type='retention_archive_receipt_invalid' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled parity event refusal'; END IF; END");
    }
    if ($case === 'receipt-audit-failure') {
        $wpdb->pdo->exec("CREATE TRIGGER parity_block_failure BEFORE UPDATE ON {$runs->get_table_name()} FOR EACH ROW BEGIN
            IF NEW.source_key='sms_body_variant_assignments' AND NEW.status='blocked' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled parity block refusal'; END IF; END");
        $run = $until($start(), static fn(array $r): bool => ($GLOBALS['sms_live_last_step']['error_code'] ?? '') === 'sms_archive_receipt_invalid'
            || count($receiptEvents()) === 1);
        et_check($run['status'] !== 'blocked' && (int)$run['deleted_rows'] === 0 && count($receiptEvents()) === 1,
            'An unconfirmed audit block still retains its durable critical receipt incident');
        $wpdb->pdo->exec('DROP TRIGGER parity_block_failure');
        $run = $step($run);
    } else { $run = $start(); }
    $run = $until($run, static fn(array $r): bool => $r['status'] === 'blocked');
    $frozen = $run;
    $expectedDeleted=$case==='receipt-delete'?1:0;
    $expectedOriginals=$case==='receipt-delete'?array_values(array_filter($originalBefore,static fn(array $row):bool=>(int)$row['id']!==1)):$originalBefore;
    et_check($run['worker_phase'] === 'receipt_blocked' && $run['finished_at'] === null && $run['archive_integrity_check'] === 'receipt_invalid'
        && (int)$run['deleted_rows'] === $expectedDeleted && $wpdb->get_results('SELECT * FROM ' . $source['source_table'] . ' ORDER BY id', ARRAY_A) === $expectedOriginals,
        'A genuinely removed SQLite receipt blocks the stored run before deleting any further original');
    if ($case === 'receipt-event-failure') {
        et_check($run['error_code'] === 'archive_receipt_incident_persist_failed' && $receiptEvents() === [], 'Missing incident persistence is recorded on the blocked audit');
        $wpdb->pdo->exec('DROP TRIGGER parity_event_failure');
    }
    for ($i=0; $i<3; ++$i) { $run=$step($run); $result=$plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key]; }
    $receiptHistory=$receiptEvents();
    et_check($run['status'] === 'blocked' && $run['error_code'] === 'archive_receipt_verification_failed'
        && $run['gate_results_json'] === $frozen['gate_results_json'] && $run['worker_runs'] === $frozen['worker_runs']
        && $run['archive_last_primary_key'] === $frozen['archive_last_primary_key'] && $run['delete_last_primary_key'] === $frozen['delete_last_primary_key']
        && empty($result['schedule_worker']) && count($receiptHistory) === 1 && $timeoutActions() === ['raised']
        && $receiptHistory[0]['severity'] === 'critical' && $receiptHistory[0]['reference_id'] === $run['run_id'],
        'Repeated normal workers and daily starts retain the exact block/checkpoint and one critical incident without more work');
} else {
    if (str_starts_with($case, 'after-snapshot')) {
        $wpdb->pdo->exec("CREATE TRIGGER parity_after_failure BEFORE INSERT ON {$snapshotTable} FOR EACH ROW BEGIN
            IF NEW.source_key='sms_body_variant_assignments' AND NEW.snapshot_phase='after_cleanup' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled parity after refusal'; END IF; END");
    }
    if ($case === 'after-snapshot-unconfirmed') {
        $wpdb->pdo->exec("CREATE TRIGGER parity_completion_failure BEFORE UPDATE ON {$runs->get_table_name()} FOR EACH ROW BEGIN
            IF NEW.source_key='sms_body_variant_assignments' AND NEW.status='completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='controlled parity completion refusal'; END IF; END");
        $run = $until($start(), static fn(array $r): bool => (int)$r['deleted_rows'] === 2);
        et_check($run['finished_at'] === null && $run['archive_integrity_check'] === '' && $timeoutActions() === ['raised'], 'A refused final audit never permits timeout recovery or a success marker after completed data work');
        $wpdb->pdo->exec('DROP TRIGGER parity_completion_failure');
    } else { $run = $start(); }
    $run = $until($run, static fn(array $r): bool => $r['finished_at'] !== null);
    $expected = 2;
    et_check($run['status'] === 'completed' && (int)$run['archived_rows'] === $expected && (int)$run['deleted_rows'] === $expected
        && $run['archive_integrity_check'] === ($expected ? 'receipt_verified_external_health_deferred' : '')
        && $run['error_code'] === (str_starts_with($case, 'after-snapshot') ? 'snapshot_after_failed' : '')
        && $timeoutActions() === ['raised','resolved'], 'Confirmed data completion retains the common marker and timeout recovery despite an after-observation failure');
    $step($run);
    et_check($timeoutActions() === ['raised','resolved'] && $originals->find_assignment_by_id(3) !== null
        && $wpdb->get_results('SELECT * FROM ' . $summary, ARRAY_A) === $summaryBefore, 'Completion recovery is idempotent and preserves the recent control and summary');
}
echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

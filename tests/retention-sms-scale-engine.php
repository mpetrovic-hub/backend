<?php

require_once __DIR__ . '/retention-sms-test-support.php';
$size = $argv[2] ?? 'full';
$scenario = $argv[3] ?? 'interrupted';
if (!in_array($size, ['full', 'smoke'], true) || !in_array($scenario, ['steady', 'interrupted'], true)) {
    throw new RuntimeException('Use --sms-scale full|smoke steady|interrupted');
}
$eligible = $size === 'full' ? 659321 : 5000;
$protected = $size === 'full' ? 26175 : 250;
$otherCode = getenv('KIWI_SMS_OTHER_CODE_ROOT');
if ($scenario === 'interrupted' && (!is_string($otherCode) || !is_dir($otherCode . '/includes'))) {
    throw new RuntimeException('The interrupted scale case requires an explicit baseline code snapshot');
}
$root = sys_get_temp_dir() . '/kiwi-sms192-scale-' . bin2hex(random_bytes(8));
mkdir($root . '/sqlite', 0700, true);
echo 'SCALE_FIXTURE ', json_encode(['root'=>$root, 'database'=>$database]), "\n";
flush();
$GLOBALS['engagement_test_now'] = '2026-11-28 17:57:54';
sms_test_create_tables();
$f = sms_test_components($root);
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$columns = $wpdb->pdo->query('SHOW COLUMNS FROM ' . $source['source_table'])->fetchAll(PDO::FETCH_COLUMN);
sort($columns);
$archiveColumns = array_keys($source['archive_columns']); sort($archiveColumns);
et_check($columns === $archiveColumns, 'The scale fingerprint covers every original SMS column');
$groupValues = [];
$counterFields = ['assignments'=>'id', 'cta1'=>'cta1_recorded_at', 'handoff_attempted'=>'handoff_attempted_at',
    'handoff_hidden'=>'handoff_hidden_at', 'handoff_no_hide'=>'handoff_no_hide_at',
    'handoff_returned'=>'handoff_returned_at', 'conv'=>'conv_recorded_at'];
$rowBytes = 0;
$rowFor = static function (int $id, int $ordinal, string $created) use (&$groupValues, &$rowBytes, $counterFields): array {
    // About 92 groups in each 500-ID packet, with all 126 groups represented.
    $g = $ordinal % 100 === 0 ? 87 + (intdiv($ordinal, 100) % 39) : $ordinal % 87;
    $group = ['landing_key'=>'fixture192_lp_' . intdiv($g, 32), 'service_key'=>'fixture192_service_' . ($g % 3),
        'variant_key'=>'variant_' . $g, 'seed'=>'fixture_' . ($g % 2), 'allocation_version'=>'fixture192'];
    $row = $group + ['id'=>$id, 'created_at'=>$created, 'updated_at'=>$created,
        'provider_key'=>'fixture192', 'flow_key'=>'fixture_flow', 'country'=>'ZZ', 'keyword'=>'TEST192',
        'shortcode'=>'00000', 'pid'=>'fixture_pid_' . ($id % 5), 'click_id'=>'fixture_click_' . $id,
        'session_token'=>'fixture_session_' . $id, 'transaction_id'=>'fixture_transaction_' . $id,
        'visible_token'=>'fixture_token_' . $id, 'sms_body'=>"TEST192 {$id} ' \" \\ \n",
        'cta1_recorded_at'=>$id % 2 === 0 ? $created : null,
        'handoff_attempted_at'=>$id % 3 === 0 ? $created : null,
        'handoff_hidden_at'=>$id % 3 === 0 && $id % 9 !== 0 ? $created : null,
        'handoff_no_hide_at'=>$id % 9 === 0 ? $created : null,
        'handoff_returned_at'=>$id % 12 === 0 ? $created : null,
        'conv_recorded_at'=>$id % 20 === 0 ? $created : null,
        'raw_context'=>json_encode(['fixture'=>'issue192', 'original_id'=>$id, 'text'=>'UTF-8 Prüfung',
            'padding'=>str_repeat('x', 1024)], JSON_THROW_ON_ERROR)];
    if (!isset($groupValues[$g])) { $groupValues[$g] = ['key'=>$group, 'counts'=>array_fill_keys(array_keys($counterFields), 0)]; }
    foreach ($counterFields as $counter=>$field) { if ($row[$field] !== null) { ++$groupValues[$g]['counts'][$counter]; } }
    foreach ($row as $value) { if ($value !== null) { $rowBytes += strlen((string) $value); } }
    return $row;
};
$insertRows = static function (array $rows) use ($wpdb, $source): void {
    if (!$rows) { return; }
    $fields = array_keys($rows[0]);
    $sql = 'INSERT INTO ' . $source['source_table'] . ' (`' . implode('`,`', $fields) . '`) VALUES '
        . implode(',', array_fill(0, count($rows), '(' . implode(',', array_fill(0, count($fields), '?')) . ')'));
    $values = [];
    foreach ($rows as $row) { foreach ($fields as $field) { $values[] = $row[$field]; } }
    $wpdb->pdo->prepare($sql)->execute($values);
};
$seedStarted = hrtime(true);
$rows = []; $lastEligible = 0;
for ($ordinal = 1; $ordinal <= $eligible; ++$ordinal) {
    $id = $ordinal + intdiv($ordinal - 1, 26999);
    $lastEligible = $id;
    $date = (new DateTimeImmutable('2026-01-01'))->modify('+' . intdiv($ordinal - 1, 2747) . ' days')->format('Y-m-d');
    $rows[] = $rowFor($id, $ordinal, $date . ' 01:00:00');
    if (count($rows) === 500) { $insertRows($rows); $rows = []; }
}
for ($i = 1; $i <= $protected; ++$i) {
    $date = $i === 1 ? '2026-08-30 00:00:00'
        : (new DateTimeImmutable('2026-09-01'))->modify('+' . (($i - 2) % 88) . ' days')->format('Y-m-d') . ' 01:00:00';
    $rows[] = $rowFor($lastEligible + $i, $eligible + $i, $date);
    if (count($rows) === 500) { $insertRows($rows); $rows = []; }
}
$insertRows($rows); unset($rows);
$frozenMax = $lastEligible + $protected;
$saveSummaries = static function (bool $initial) use (&$groupValues, $wpdb, $summary): void {
    foreach ($groupValues as $group) {
        $values = sms_test_summary_values($group['counts']);
        if ($initial) {
            if (!$wpdb->insert($summary, $group['key'] + $values + ['created_at'=>'2026-11-28', 'updated_at'=>'2026-11-28'])) {
                throw new RuntimeException('Cannot create scale summary');
            }
        } elseif ($wpdb->update($summary, $values, $group['key']) === false) { throw new RuntimeException('Cannot update scale summary'); }
    }
};
$saveSummaries(true);
if (getenv('KIWI_SMS_SCALE_PARITY') === '1') {
    (new Kiwi_Operational_Event_Service())->record_failure(['area'=>'retention','severity'=>'error',
        'event_type'=>'retention_cleanup_timeout','correlation_key'=>'retention_sms_body_variant_assignments',
        'idempotency_key'=>'scale_old_timeout','reference_type'=>'retention_cleanup_run','reference_id'=>'scale_old_run',
        'message'=>'Controlled earlier full-volume timeout']);
}
$engagementSource = (new Kiwi_Retention_Source_Registry())->get('landing_session_engagements');
et_full_row($engagementSource, et_engagement(900001, '2026-01-01 01:00:00', ['updated_at'=>'2026-01-01 01:00:00']));
$context = ['database'=>$database, 'root'=>$root, 'now'=>'2026-11-28 17:57:54', 'cron'=>[], 'action'=>'scheduler',
    'row_budget'=>50000, 'other_writer_after'=>$scenario === 'interrupted' ? min(249000, (int) floor($eligible / 1000) * 500) : 0];
$contextPath = $root . '/context.json';
$started = sms_test_child($context, $contextPath);
$initial = $started['run'];
et_check((int) $initial['eligible_rows'] === $eligible && (int) $initial['target_max_primary_key'] === $frozenMax
    && $initial['cutoff_value'] === '2026-08-30 00:00:00', 'The public daily scheduler freezes the complete scale candidate set');
$insertRows([$rowFor($frozenMax + 1, $eligible + $protected + 1, '2026-07-01 02:00:00')]);
$saveSummaries(false);
$summaryBefore = $wpdb->get_results('SELECT * FROM ' . $summary . ' ORDER BY id');
et_check(count($summaryBefore) === 126, 'The scale case includes all 126 original variant groups');
$predicate = 'id<=' . $frozenMax . " AND created_at<'2026-08-30 00:00:00'";
$fingerprint = static function (PDOStatement $query, array $fields): string {
    $hash = hash_init('sha256');
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $values = [];
        foreach ($fields as $field) { $values[$field] = $row[$field] === null ? null : (string) $row[$field]; }
        hash_update($hash, json_encode($values, JSON_THROW_ON_ERROR) . "\n");
    }
    return hash_final($hash);
};
$sourceFingerprint = static function (string $where) use ($wpdb, $source, $columns, $fingerprint): string {
    $wpdb->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        $query = $wpdb->pdo->query('SELECT * FROM ' . $source['source_table'] . ' ' . $where . ' ORDER BY id');
        $hash = $fingerprint($query, $columns);
        $query->closeCursor();
        return $hash;
    } finally { $wpdb->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); }
};
$expected = $sourceFingerprint('WHERE ' . $predicate);
$protectedBefore = $sourceFingerprint('WHERE NOT (' . $predicate . ')');
$context['cron'] = $started['cron']; $context['action'] = 'worker';
$history = []; $busyEntry = false; $busyPage = false; $scheduleFault = false; $recovered = false;
$busyCorrection = false; $busyPackage = false;
$otherWrite = false; $partial = false; $rollback = false; $run = $initial;
$activeStarted = hrtime(true);
for ($step = 0; $step < 10000 && $run['finished_at'] === null; ++$step) {
    $context['cron'] = array_values(array_filter($context['cron'], static fn(array $event): bool =>
        !($event['hook'] === 'kiwi_retention_cleanup_worker' && ($event['args'][0] ?? '') === 'sms_body_variant_assignments')));
    $context['busy_on_acquisition'] = 0; $context['fail_schedule'] = false; $context['row_budget'] = 50000;
    $action = 'normal'; $codeRoot = '';
    if ($otherWrite && $run['worker_phase'] === 'sms_correction' && !$busyCorrection) {
        $context['busy_on_acquisition'] = 2; $action = 'correction-wait';
    } elseif ($otherWrite && $run['worker_phase'] === 'sms_recheck') {
        if (!$busyEntry) { $context['busy_on_acquisition'] = 1; $action = 'entry-wait'; $busyEntry = true; }
        elseif (!$busyPage) { $context['busy_on_acquisition'] = 2; $action = 'page-wait'; $busyPage = true; }
        elseif (!$scheduleFault) { $context['fail_schedule'] = true; $action = 'schedule-failure'; $scheduleFault = true; }
    } elseif ($otherWrite && $recovered && $run['worker_phase'] === 'sms_archive') {
        if (!$busyPackage) { $context['busy_on_acquisition'] = 2; $action = 'package-wait'; }
        elseif (!$partial) { $context['row_budget'] = 750; $action = 'partial'; }
        elseif (!$rollback) { $codeRoot = $otherCode; $action = 'rollback-worker'; }
    }
    $before = $run;
    $record = sms_test_child($context, $contextPath, $codeRoot);
    $record['action'] = $action;
    $run = $record['run']; $context['cron'] = $record['cron'];
    if ($record['other_write_applied']) { $otherWrite = true; $context['other_writer_after'] = 0; }
    if ($run['run_id'] !== $initial['run_id'] || $run['status'] === 'failed') { throw new RuntimeException('The scale run was replaced or failed: ' . json_encode($record)); }
    $work = (int) $run['archived_rows'] - (int) $before['archived_rows'] + (int) $run['deleted_rows'] - (int) $before['deleted_rows'];
    if ($work < 0 || $work > $context['row_budget']) { throw new RuntimeException('The scale worker exceeded its row-action budget'); }
    if (in_array($action, ['entry-wait', 'page-wait'], true)) {
        et_check($record['lock_wait_injected'] && $work === 0 && $run['state_sha256'] === $before['state_sha256'],
            'A large saved review survives ' . $action);
    } elseif ($action === 'correction-wait') {
        et_check($record['lock_wait_injected'] && $work === 0 && $run['state_sha256'] === $before['state_sha256'],
            'The large correction finding survives contention after its outer inventory check');
        $busyCorrection = true;
    } elseif ($action === 'package-wait' && $record['lock_wait_injected']) {
        et_check($work === 0 && $run['groups_sha256'] === $before['groups_sha256']
            && empty($run['inventory_interrupted']), 'The large package finding survives contention after its outer inventory check');
        $busyPackage = true;
    } elseif ($action === 'partial' && $work > 0) {
        et_check($work <= 750 && in_array($run['pending_stage'], ['copy', 'delete'], true)
            && (int) $run['pending_members'] > 0, 'The large run leaves a real unconsumed receipt within its small work budget');
        $partial = true;
    } elseif ($action === 'rollback-worker') {
        et_check($work > 0 && $record['pid'] !== getmypid()
            && $record['worker_sha256'] === sms_test_worker_digest($otherCode)
            && $record['worker_sha256'] !== sms_test_worker_digest(ABSPATH),
            'A fresh baseline worker advances the new large partial checkpoint');
        $rollback = true;
    } elseif ($action === 'schedule-failure') {
        et_check($record['result']['success'] === false && ($record['result']['scheduling_error_code'] ?? '') === 'retention_worker_schedule_failed'
            && $context['cron'] === [], 'A missing large-run continuation is reported after committed progress');
        $context['now'] = '2026-11-29 17:53:04'; $context['action'] = 'scheduler'; $context['fail_schedule'] = false;
        $daily = sms_test_child($context, $contextPath);
        et_check($daily['run']['run_id'] === $initial['run_id'] && $daily['result']['success'] === true
            && $daily['run']['cutoff_value'] === $initial['cutoff_value']
            && $daily['run']['target_max_primary_key'] === $initial['target_max_primary_key'],
            'The next daily start preserves the large run and its frozen scope after a missing callback');
        $context['cron'] = $daily['cron']; $context['action'] = 'worker'; $context['fail_schedule'] = false; $recovered = true;
    }
    $history[] = $record;
    file_put_contents($root . '/progress.ndjson', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
    echo 'SCALE_PROGRESS ', json_encode(['step'=>$step + 1, 'phase'=>$run['worker_phase'], 'archived'=>(int) $run['archived_rows'],
        'deleted'=>(int) $run['deleted_rows'], 'state_bytes'=>(int) $run['state_bytes'], 'seconds'=>$record['seconds'], 'action'=>$action]), "\n";
    flush();
}
$finishedAt = hrtime(true);
et_check($run['status'] === 'completed' && (int) $run['archived_rows'] === $eligible && (int) $run['deleted_rows'] === $eligible,
    'The complete scale backlog finishes in the original run with exact committed archive and delete totals');
et_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table'] . ' WHERE ' . $predicate) === 0
    && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === $protected + 1,
    'Only frozen eligible originals disappear; cutoff-equal, recent and later old imports remain');
et_check($sourceFingerprint('') === $protectedBefore,
    'Every protected original retains all of its original bytes');
et_check($wpdb->get_results('SELECT * FROM ' . $summary . ' ORDER BY id') === $summaryBefore,
    'All seven summary counters and five rates survive the complete large retention run unchanged');
$sqlite = new PDO('sqlite:file:' . $run['archive_db_path'] . '?mode=ro', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$sqlite->exec('PRAGMA query_only=ON');
et_check($fingerprint($sqlite->query('SELECT * FROM "' . $source['source_table'] . '" ORDER BY id'), $columns) === $expected,
    'Every archived original matches the independent full-column fingerprint taken before deletion');
$manifest = json_decode($wpdb->get_var('SELECT JSON_EXTRACT(gate_results_json,\'$.deleted_batches\') FROM '
    . $f['runs']->get_table_name() . ' WHERE id=' . (int) $run['id']), true, 512, JSON_THROW_ON_ERROR);
$membership = [];
foreach ($manifest as $entryNumber=>$entry) {
    foreach ($entry['ids'] as $id) {
        if (isset($membership[$id])) { throw new RuntimeException('A scale original was acknowledged twice'); }
        $membership[$id] = $entryNumber;
    }
}
$verified = 0;
$query = $sqlite->query('SELECT s.*,EXISTS(SELECT 1 FROM archive_batch_rows r WHERE r.archive_batch_id=s._archive_batch_id
    AND r.source_pk=s._source_pk) AS exact_receipt FROM "' . $source['source_table'] . '" s ORDER BY s._source_pk');
while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
    $entry = isset($membership[$row['_source_pk']]) ? $manifest[$membership[$row['_source_pk']]] : null;
    if ($entry === null || (int) $row['exact_receipt'] !== 1 || (int) $row['id'] !== (int) $row['_source_pk']
        || $entry['batch_id'] !== $row['_archive_batch_id']) { throw new RuntimeException('Missing exact scale deletion receipt'); }
    foreach ($entry['group'] as $field=>$value) { if ($row[$field] !== $value) { throw new RuntimeException('Wrong scale receipt group'); } }
    ++$verified;
}
et_check($verified === $eligible && count($membership) === $eligible, 'All deleted IDs have one exact manifest owner and their current SQLite batch receipt');
$maxBatch = (int) $sqlite->query("SELECT MAX(n) FROM (SELECT COUNT(*) n FROM archive_batch_rows r JOIN archive_batches b
    ON b.archive_batch_id=r.archive_batch_id WHERE b.source_key='sms_body_variant_assignments' GROUP BY r.archive_batch_id)")->fetchColumn();
et_check($maxBatch <= 500 && $sqlite->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'],
    'The completed SQLite archive is intact and every real SMS package remains bounded to 500 IDs');
if ($scenario === 'interrupted') { et_check($otherWrite && $busyEntry && $busyPage && $busyCorrection && $busyPackage
    && $scheduleFault && $recovered && $partial && $rollback,
    'The full run includes other-source writes, both waits, daily recovery, a partial packet and a baseline rollback worker'); }
$groups = json_decode($wpdb->get_var('SELECT JSON_EXTRACT(gate_results_json,\'$.groups\') FROM '
    . $f['runs']->get_table_name() . ' WHERE id=' . (int) $run['id']), true, 512, JSON_THROW_ON_ERROR);
et_check(count($groups) === 126 && count(array_filter($groups, static fn(array $group): bool =>
    isset($group['initial_mysql_baseline']) && ($group['after']['status'] ?? '') === 'passed')) === 126,
    'All original groups retain their initial MySQL baseline and a final passed finding');
$parity = null;
if (getenv('KIWI_SMS_SCALE_PARITY') === '1') {
    $finalAudit = $f['runs']->find_run_by_id((int)$run['id']);
    $observations = $wpdb->get_results($wpdb->prepare('SELECT snapshot_phase FROM ' . (new Kiwi_Retention_Table_Growth_Snapshot_Repository())->get_table_name()
        . ' WHERE source_key=%s AND cleanup_run_id=%s ORDER BY id', $source['source_key'], $run['run_id']), ARRAY_A);
    $lifecycle = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . (new Kiwi_Operational_Event_Repository())->get_table_name()
        . ' WHERE correlation_key=%s ORDER BY id','retention_sms_body_variant_assignments'), ARRAY_A);
    et_check($finalAudit['archive_integrity_check'] === 'receipt_verified_external_health_deferred'
        && array_column($observations,'snapshot_phase') === ['before_cleanup','after_cleanup']
        && array_column($lifecycle,'lifecycle_action') === ['raised','resolved'] && $lifecycle[1]['reference_id'] === $run['run_id'],
        'The complete scale run also retains common growth observations, receipt marker and one run-bound timeout recovery');
    $parity = ['archive_integrity_check'=>$finalAudit['archive_integrity_check'],'snapshot_phases'=>array_column($observations,'snapshot_phase'),
        'timeout_actions'=>array_column($lifecycle,'lifecycle_action')];
}
$result = ['size'=>$size, 'scenario'=>$scenario, 'candidate_rows'=>$eligible, 'protected_rows'=>$protected + 1, 'parity'=>$parity,
    'groups'=>126, 'mean_original_column_bytes'=>$rowBytes / ($eligible + $protected + 1),
    'fixture_setup_seconds'=>($activeStarted - $seedStarted) / 1e9, 'pipeline_wall_seconds'=>($finishedAt - $activeStarted) / 1e9,
    'verification_seconds'=>(hrtime(true) - $finishedAt) / 1e9,
    'active_callback_seconds'=>array_sum(array_column($history, 'seconds')), 'worker_callbacks'=>count($history),
    'worker_cpu_seconds'=>array_sum(array_column($history, 'cpu_seconds')),
    'max_callback_seconds'=>max(array_column($history, 'seconds')), 'max_php_bytes'=>max(array_column($history, 'peak_php_bytes')),
    'max_rss_bytes'=>max(array_column($history, 'peak_rss_bytes')), 'max_state_bytes'=>max(array_column(array_column($history, 'run'), 'state_bytes')),
    'verified_payloads'=>$verified, 'max_package_ids'=>$maxBatch, 'archive_bytes'=>filesize($run['archive_db_path']),
    'source_fingerprint'=>$expected, 'protected_fingerprint'=>$protectedBefore, 'run'=>$run,
    'fixture_root'=>$root, 'database'=>$database, 'callbacks'=>$history];
file_put_contents($root . '/result.json', json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
if (getenv('KIWI_SMS_SCALE_RESULT')) { file_put_contents(getenv('KIWI_SMS_SCALE_RESULT'), json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); }
unset($result['callbacks']);
echo 'SCALE_RESULT ', json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

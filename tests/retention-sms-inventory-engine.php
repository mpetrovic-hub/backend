<?php

// Public worker with real database/archive services. Direct mutation cases intentionally inject out-of-contract faults.
// Supported concurrent restorations use the guarded publisher and separate processes in the publication cases.
final class Sms_Inventory_Test_Lock extends Kiwi_Retention_Archive_Lock
{
    public $before_acquire;
    public function acquire_for_archive(string $path): array
    {
        if ($this->before_acquire !== null) {
            $callback = $this->before_acquire;
            $callback($path);
        }
        return parent::acquire_for_archive($path);
    }
}

final class Sms_Inventory_After_List_Archive extends Kiwi_Retention_Sqlite_Archive_Service
{
    public $after_inventory;
    public function list_archive_files(): array
    {
        $files = parent::list_archive_files();
        if ($this->after_inventory !== null) { ($this->after_inventory)(); }
        return $files;
    }
}

$config = new Kiwi_Config();
$archive = new Sms_Inventory_After_List_Archive($config);
$archive->resolve_archive_db_path();
$generationLock = new Sms_Inventory_Test_Lock();
$events = new Kiwi_Operational_Event_Service();
$gateService = new Kiwi_Retention_Corruption_Safety_Gate_Coordinator($generationLock, $events, $runs);
$reader = new Kiwi_Retention_Archive_Reader($archive, $generationLock, $gateService);
$assignments = new Kiwi_Sms_Body_Variant_Service($config, $originals, $reader);
$worker = new Kiwi_Retention_Sms_Worker(new Kiwi_Retention_Sms_Statistics($reader, $runs,
    Kiwi_Nth_Sms_Sale_Evidence::for_assignments($assignments)), $config, new Kiwi_Retention_Source_Registry(),
    $runs, $archive, $events, $generationLock, $gateService, new Kiwi_Retention_Archive_Health_Store(), $snapshots);
$start = static function () use ($worker, $key, $runs): array {
    $result = $worker->run_source($key);
    $run = $runs->find_open_run_for_source($key);
    if (!$run || $run['run_id'] !== ($result['run_id'] ?? '')) { throw new RuntimeException('Inventory fixture start failed'); }
    return $run;
};
$step = static function (array $run) use ($worker, $key, $runs): array {
    $result = $worker->run_worker($key);
    $stored = $runs->find_run_by_id((int) $run['id']);
    if ($stored['status'] === 'failed') { throw new RuntimeException('Inventory worker failed: ' . json_encode($result)); }
    return $stored;
};
$until = static function (array $run, string $phase) use ($step): array {
    for ($i = 0; $i < 200; ++$i) {
        if ($run['worker_phase'] === $phase) { return $run; }
        if ($run['finished_at'] !== null) { break; }
        $run = $step($run);
    }
    throw new RuntimeException('Inventory fixture did not reach ' . $phase . ': ' . json_encode([$run['worker_phase'], $run['error_code']]));
};
$groupKey = ['landing_key'=>'inventory190', 'service_key'=>'sms190', 'variant_key'=>'bare_id', 'seed'=>'', 'allocation_version'=>'legacy'];
$groupId = Kiwi_Retention_Sms_Statistics::group_id($groupKey);
$case = $argv[2] ?? 'discovery';
$history = [];
foreach (str_starts_with($case, 'targeted') ? [1, 2, 3, 4, 6, 7, 8, 9, 10, 20] : [1, 2, 3, 4, 10] as $id) {
    $rowGroup = $id > 5 && $id !== 10 ? array_replace($groupKey, ['allocation_version'=>'second']) : $groupKey;
    $row = et_full_row($source, $rowGroup + ['id'=>$id, 'created_at'=>'2025-01-01 00:00:00',
        'updated_at'=>'2025-01-01 00:00:00', 'visible_token'=>'inventory'.$id, 'transaction_id'=>'txn_inventory_'.$id]);
    if ($id < 10) { $history[] = $row; }
}
$oldPath = $archive->get_archive_directory() . DIRECTORY_SEPARATOR . 'kiwi_retention_archive_2025.sqlite';
$newPath = $archive->get_archive_directory() . DIRECTORY_SEPARATOR . 'kiwi_retention_archive_2025_part_2.sqlite';
$archive->archive_snapshot_batch($source, $history, '2026-07-14 00:00:00', 'inventory-original', $oldPath);
$wpdb->query('DELETE FROM ' . $source['source_table'] . ' WHERE id<10');
$summary = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
$deleting = str_starts_with($case, 'delete') || $case === 'publication-delete';
$busyCase = in_array($case, ['busy', 'busy-changed', 'page-busy', 'correction-busy', 'package-busy'], true);
$initialActual = $deleting || str_starts_with($case, 'targeted') || $busyCase ? 5 : 0;
$wpdb->insert($summary, $groupKey + ['created_at'=>'2025-01-01', 'updated_at'=>'2025-01-01', 'assignments'=>$initialActual]);
if ($busyCase) {
    $phase = $case === 'correction-busy' ? 'sms_correction' : ($case === 'page-busy' ? 'sms_remeasure' : 'sms_archive');
    $run = $until($start(), $phase);
    $before = $runs->find_run_by_id((int) $run['id']);
    $beforeSummary = $wpdb->get_results('SELECT * FROM ' . $summary . ' ORDER BY id');
    $held = null;
    if (in_array($case, ['page-busy', 'correction-busy', 'package-busy'], true)) {
        $acquisitions = 0;
        $generationLock->before_acquire = static function (string $path) use (&$held, &$acquisitions, $generationLock, $oldPath): void {
            if ($path !== $oldPath || ++$acquisitions !== 2) { return; }
            $generationLock->before_acquire = null;
            $held = fopen($oldPath . '.lock', 'rb');
            if (!flock($held, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Fixture lock unavailable'); }
        };
    } else {
        $held = fopen($oldPath . '.lock', 'rb');
        if (!flock($held, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Fixture lock unavailable'); }
    }
    try { $waiting = $step($run); $wasHeld = is_resource($held); }
    finally {
        if (is_resource($held)) { flock($held, LOCK_UN); fclose($held); }
        $generationLock->before_acquire = null;
    }
    $beforeFinding = json_decode($before['gate_results_json'], true);
    $waitingFinding = json_decode($waiting['gate_results_json'], true);
    // Completing a pending incident report is legitimate even if the following package must wait.
    unset($beforeFinding['pending_group_events'], $waitingFinding['pending_group_events']);
    et_check($wasHeld && $waitingFinding === $beforeFinding
        && (int) $waiting['archived_rows'] === (int) $before['archived_rows']
        && (int) $waiting['deleted_rows'] === (int) $before['deleted_rows']
        && $wpdb->get_results('SELECT * FROM ' . $summary . ' ORDER BY id') === $beforeSummary,
        'An occupied archive preserves the confirmed SMS finding and all counters: ' . $case);
    if ($case === 'busy-changed') {
        $sqlite = new PDO('sqlite:' . $oldPath);
        $sqlite->exec("UPDATE {$source['source_table']} SET seed='changed-after-wait' WHERE id=1");
        $sqlite = null;
    }
    $after = $step($waiting);
    et_check(($case === 'busy-changed') === ($after['worker_phase'] === 'sms_recheck')
        && strpos($after['gate_results_json'], 'archive_history_unavailable') === false,
        'A released lock restarts the SMS review only when its archive basis really changed: ' . $case);
    return;
}
if (str_starts_with($case, 'targeted')) {
    $secondGroup = array_replace($groupKey, ['allocation_version'=>'second']);
    $wpdb->insert($summary, $secondGroup + ['created_at'=>'2025-01-01', 'updated_at'=>'2025-01-01', 'assignments'=>5]);
    $run = $until($start(), 'sms_archive');
    $sourceLock = $runs->acquire_source_creation_lock($key);
    try {
        $wpdb->query('START TRANSACTION');
        et_check(Kiwi_Retention_Sms_Worker::invalidate_group($runs, $groupKey, $sourceLock),
            'A targeted review is requested through the public manual-repair contract');
        $wpdb->query('COMMIT');
    } finally { $runs->release_source_creation_lock($sourceLock); }
    $run = $step($run);
    et_check($run['worker_phase'] === 'sms_recheck', 'The worker begins its originally single-group review');
    $changeSecond = static function () use ($source, $oldPath): void {
        $sqlite = new PDO('sqlite:' . $oldPath);
        $sqlite->exec("UPDATE {$source['source_table']} SET allocation_version='moved1' WHERE id BETWEEN 6 AND 9");
    };
    if ($case === 'targeted-fast') {
        $acquisitions = 0;
        $generationLock->before_acquire = static function (string $path) use (&$acquisitions, $generationLock, $oldPath, $changeSecond): void {
            if ($path !== $oldPath || ++$acquisitions < 2) { return; }
            $generationLock->before_acquire = null;
            $changeSecond();
        };
    } else { $changeSecond(); }
    $run = $until($run, 'completed');
    $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
    $secondId = Kiwi_Retention_Sms_Statistics::group_id($secondGroup);
    et_check($state['groups'][$secondId]['after']['counters']['assignments']['expected'] === 1
        && $state['groups'][$secondId]['after']['status'] === 'outside_tolerance'
        && $originals->find_assignment_by_id(20) !== null && $originals->find_assignment_by_id(10) === null,
        'An archive change during a targeted review also remeasures the other released group before deleting its original');
    return;
}
$run = $start();
if (in_array($case, ['version-initial-publication', 'version-partial-publication'], true)) {
    if ($case === 'version-partial-publication') { $run = $step($run); }
    $initial = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
    et_check($run['worker_phase'] === 'sms_statistics' && !isset($initial['required_archive_paths']),
        'The version transition starts before initial inventory and baseline admission: ' . $case);
    $wpdb->metadata_version = '12.3.4-controlled-metadata';
    $run = $step($run);
    $restarted = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
    et_check($run['worker_phase'] === 'sms_statistics' && $restarted['progress']['files'] === null
        && $restarted['group_schema'] !== $initial['group_schema']
        && $restarted['group_definition_schema'] === $initial['group_definition_schema']
        && $run['cutoff_value'] === '2026-07-14 00:00:00' && (int) $run['target_max_primary_key'] === 10
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
        'An early version change restarts initial measurement with frozen scope before any correction');
}
$run = $until($run, 'sms_correction');
$state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
et_check($state['groups'][$groupId]['before']['counters']['assignments']['expected'] === 5,
    'The initial public worker measurement includes four historical originals and one live original');
if (in_array($case, ['version-initial-publication', 'version-partial-publication'], true)) {
    et_check(in_array($oldPath, $state['required_archive_paths'] ?? [], true)
        && isset($state['archive_basis'], $state['archive_target_existed'], $state['groups'][$groupId]['initial_mysql_baseline']),
        'Restarted initial measurement admits its full archive inventory and baseline before correction');
    $case = 'publication-held';
}
if ($case === 'legacy') {
    unset($state['archive_basis']);
    $runs->update_run((int) $run['id'], ['gate_results_json'=>$state]);
    $run = $step($run);
    et_check($run['worker_phase'] === 'sms_recheck' && (int) $wpdb->get_var('SELECT assignments FROM ' . $summary) === 0,
        'An older saved finding without archive-basis evidence is remeasured before correction');
    $run = $until($run, 'completed');
    $state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
    et_check($state['groups'][$groupId]['after']['counters']['assignments']['expected'] === 5
        && (int) $run['deleted_rows'] === 1 && (int) $wpdb->get_var('SELECT assignments FROM ' . $summary) === 5,
        'A legacy checkpoint completes only after a current five-original measurement and exact receipt');
    return;
}
if ($deleting) {
    $run = $until($run, 'sms_archive');
    $run = $step($run);
    et_check((int) $run['archived_rows'] === 1 && (int) $run['deleted_rows'] === 0,
        'The public worker confirms the candidate receipt before the delete-race fixture');
}
if (str_starts_with($case, 'publication')) {
    require __DIR__ . '/retention-sms-publication-engine.php';
    return;
}
$published = false;
$acquisitions = 0;
$generationLock->before_acquire = static function (string $path) use (&$published, &$acquisitions, $case, $generationLock, $archive, $source, $history, $oldPath, $newPath): void {
    if ($path !== $oldPath) { return; }
    if (++$acquisitions < ($case === 'discovery' ? 1 : 2)) { return; }
    $generationLock->before_acquire = null;
    if (str_contains($case, 'change') || str_contains($case, 'replace')) {
        $modified = str_contains($case, 'replace') ? $oldPath . '.replacement' : $oldPath;
        if ($modified !== $oldPath) { copy($oldPath, $modified); }
        $mtime = filemtime($oldPath);
        $size = filesize($oldPath);
        $sqlite = new PDO('sqlite:' . $modified);
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sqlite->exec("UPDATE {$source['source_table']} SET allocation_version='moved1'");
        $sqlite = null;
        touch($modified, $mtime);
        if ($modified !== $oldPath) {
            rename($oldPath, $oldPath . '.previous');
            rename($modified, $oldPath);
        }
        clearstatcache(true, $oldPath);
        et_check(filesize($oldPath) === $size && filemtime($oldPath) === $mtime,
            'The changed archive deliberately retains its length and modification timestamp');
    } else {
        $moved = array_map(static fn(array $row): array => array_replace($row, ['allocation_version'=>'reassigned']), $history);
        $archive->archive_snapshot_batch($source, $moved, '2026-07-14 00:00:00', 'inventory-newer', $newPath);
    }
    $published = true;
};
$run = $step($run);
et_check($published && $run['worker_phase'] === 'sms_recheck'
    && (int) $wpdb->get_var('SELECT assignments FROM ' . $summary) === $initialActual
    && (int) $run['deleted_rows'] === 0 && $originals->find_assignment_by_id(10) !== null,
    'Changed archive evidence at the ' . $case . ' lock boundary forces remeasurement before stale correction or deletion');
$run = $until($run, 'sms_archive');
$state = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
et_check($state['groups'][$groupId]['after']['counters']['assignments']['expected'] === 1
    && (int) $wpdb->get_var('SELECT assignments FROM ' . $summary) === ($deleting ? 5 : 1),
    'The resumed worker uses the newly evidenced one-original total and never lowers a counter');
$releasedFinding = $state['groups'][$groupId];
$run = $until($run, 'completed');
et_check((int) $run['deleted_rows'] === ($deleting ? 0 : 1)
    && ($originals->find_assignment_by_id(10) === null) === !$deleting,
    'An unchanged continuation respects the fresh group result through verified copy and delete');
$completedState = json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR);
et_check($completedState['groups'][$groupId] === $releasedFinding,
    'Confirmed writes by this package retain the measured release without an unnecessary new review');

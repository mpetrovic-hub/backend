<?php

require_once __DIR__ . '/retention-sms-test-support.php';
require_once ABSPATH . 'tools/database/class-retention-sms-archive-publication-service.php';

sms_test_create_tables();
$root = sys_get_temp_dir() . '/kiwi-sms-publication-' . bin2hex(random_bytes(8));
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/sqlite/*') ?: [] as $file) {
        if (is_file($file)) { unlink($file); }
    }
    if (is_dir($root . '/sqlite')) { rmdir($root . '/sqlite'); }
    if (is_dir($root)) { rmdir($root); }
});
$fixture = sms_test_components($root, 1);
$config = $fixture['config'];
$key = $fixture['key'];
$runs = $fixture['runs'];
$events = new Kiwi_Operational_Event_Service();
$generationLock = new class extends Kiwi_Retention_Archive_Lock {
    public $before_acquire = null;
    public function acquire_for_archive(string $path): array
    {
        if ($this->before_acquire !== null) { ($this->before_acquire)($path); }
        return parent::acquire_for_archive($path);
    }
};
$archive = new class($config) extends Kiwi_Retention_Sqlite_Archive_Service {
    public $after_copy = null;
    public function archive_snapshot_batch(array $source, array $rows, string $cutoff, string $batch, string $path): array
    {
        $result = parent::archive_snapshot_batch($source, $rows, $cutoff, $batch, $path);
        if ($this->after_copy !== null) { ($this->after_copy)(); }
        return $result;
    }
};
$gateService = new Kiwi_Retention_Corruption_Safety_Gate_Coordinator($generationLock, $events, $runs);
$service = new Kiwi_Retention_Cleanup_Service($config, null, $runs, null, $archive, null, $events, $generationLock, $gateService);
$plugin = new Sms_Retention_Test_Plugin($service);
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$table = $source['source_table'];
$group = ['landing_key'=>'publication-test','service_key'=>'sms-test','variant_key'=>'bare_id','seed'=>'',
    'allocation_version'=>'legacy','created_at'=>'2026-01-01 00:00:00','updated_at'=>'2026-01-01 00:00:00'];
$history = et_full_row($source, $group + ['id'=>1,'visible_token'=>'PublicationOld','transaction_id'=>'publication_old']);
et_full_row($source, $group + ['id'=>10,'visible_token'=>'PublicationCurrent','transaction_id'=>'publication_current']);
$oldPath = $archive->resolve_archive_db_path();
$newPath = dirname($oldPath) . '/' . Kiwi_Retention_Archive_Name::build('2026',2);
$archive->archive_snapshot_batch($source, [$history], '2026-07-14 00:00:00', 'prior-package', $oldPath);
$wpdb->query('DELETE FROM ' . $table . ' WHERE id=1');
$prepared = $oldPath . '.restore-ready';
copy($oldPath,$prepared);
$sqlite = new PDO('sqlite:' . $prepared);
$sqlite->prepare('UPDATE archive_batches SET archive_db_path=?')->execute([$newPath]);
$sqlite = null;
et_check(!in_array($prepared, array_column($archive->list_archive_files(),'path'), true),
    'Prepared restoration is outside canonical archive discovery');
$admitted = $plugin->run_retention_cleanup_scheduler_daily()['source_results'][$key];
$run = $runs->find_open_run_for_source($key);
et_check($run['run_id'] === $admitted['run_id'] && $run['archive_db_path'] === $oldPath
    && $run['gate_status'] === 'not_required', 'The regular SMS start freezes the active generation before any publication');
$step = static function (array $run) use ($plugin,$key,$runs): array {
    $GLOBALS['engagement_test_cron'] = [];
    $plugin->run_retention_cleanup_worker($key);
    return $runs->find_run_by_id((int) $run['id']);
};
$case = $argv[2] ?? 'guards';
if ($case === 'guards') {
    require __DIR__ . '/retention-sms-publication-guards.php';
    return;
}

$spawn = static function (bool $pause = false) use ($database,$root,$prepared,$newPath): array {
    $environment = getenv();
    $environment['KIWI_RETENTION_TEST_DATABASE'] = $database;
    $process = proc_open([PHP_BINARY, __DIR__ . '/retention-engagement-tests.php', '--sms-publication-peer'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, $environment);
    if (!is_resource($process)) { throw new RuntimeException('Publication peer spawn failed'); }
    fwrite($pipes[0],json_encode(['root'=>$root,'prepared'=>$prepared,'destination'=>$newPath,'pause'=>$pause],
        JSON_THROW_ON_ERROR) . "\n");
    return [$process,$pipes];
};
$join = static function (array $peer) use ($wpdb): array {
    [$process,$pipes] = $peer;
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $error !== '') { throw new RuntimeException('Publication peer failed'); }
    $result = json_decode(trim($output),true,512,JSON_THROW_ON_ERROR);
    et_check($result['pid'] !== getmypid() && $result['connection'] !== (int)$wpdb->pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
        'Publication uses a separate PHP process and MariaDB connection');
    return $result;
};
if ($case === 'publisher-held') {
    $peer = $spawn(true);
    et_check(trim(fgets($peer[1][1])) === 'source_locked', 'Publisher holds the shared SMS source lock');
    try {
        $result = $plugin->run_retention_cleanup_worker($key);
        et_check(($result['error_code'] ?? '') === 'worker_lock_active'
            && $runs->find_run_by_id((int)$run['id']) === $run && !file_exists($newPath),
            'An active publisher prevents a regular SMS worker from advancing its audit');
    } finally { fwrite($peer[1][0],"continue\n"); }
    $publication = $join($peer);
} elseif ($case === 'worker-held') {
    $attempt = null;
    $archive->after_copy = static function () use (&$attempt,$spawn,$join): void { $attempt = $join($spawn()); };
    $run = $step($run);
    $archive->after_copy = null;
    et_check($attempt !== null && !$attempt['published'] && $attempt['reason_code'] === 'sms_source_lock_active'
        && !file_exists($newPath) && (int)$run['archived_rows'] === 1 && (int)$run['deleted_rows'] === 0,
        'A regular copy retains the source lock and excludes the competing archive publication');
    $publication = $join($spawn());
} else {
    throw new InvalidArgumentException('Use --sms-publication guards|publisher-held|worker-held');
}

et_check($publication['success'] && $publication['published'] && is_file($oldPath) && is_file($newPath),
    'The staged generation publishes after its peer releases the lock, preserving the original archive');
$published_digest = hash_file('sha256',$newPath);
for ($i=0; $i<5 && $run['finished_at']===null; ++$i) { $run = $step($run); }
et_check($run['status'] === 'completed' && $run['archive_db_path'] === $oldPath && (int)$run['deleted_rows'] === 1
    && hash_file('sha256',$newPath) === $published_digest,
    'The same Variant 2 run resumes against its frozen generation and leaves the published generation intact');

<?php

require_once __DIR__ . '/retention-sms-test-support.php';
$context = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$root = realpath($context['root']);
if ($root === false || strpos($root, sys_get_temp_dir() . '/kiwi-sms192-scale-') !== 0) {
    throw new RuntimeException('Invalid private scale archive root');
}
if (is_file($root . '/stop-requested')) {
    throw new RuntimeException('Scale test intentionally stopped before the next callback');
}
$GLOBALS['engagement_test_now'] = $context['now'];
$GLOBALS['engagement_test_cron'] = $context['cron'] ?? [];
$GLOBALS['retention_test_schedule_failures'] = !empty($context['fail_schedule']) ? 1 : 0;
$f = sms_test_components($root, (int) ($context['row_budget'] ?? 50000));
if (isset($context['seconds'])) { $f['config']->seconds = (int)$context['seconds']; }
if (!empty($context['kill_after_sales_reads'])) {
    $wpdb->sms_sales_hook = static function (int $reads) use ($context, $root): void {
        if ($reads === (int)$context['kill_after_sales_reads']) {
            file_put_contents($root . '/sales-kill-ready.json', json_encode(['pid'=>getmypid(), 'reads'=>$reads]));
            usleep(30000000);
        }
    };
}
$f['lock']->busy_on_acquisition = (int) ($context['busy_on_acquisition'] ?? 0);
$interference = false;
if (!empty($context['other_writer_after'])) {
    $f['runs']->after_read = static function (array $run) use (&$interference, $context, $f): void {
        global $wpdb;
        if ($interference || (int) $run['archived_rows'] < (int) $context['other_writer_after']
            || $run['worker_phase'] !== 'sms_archive' || !is_file($run['archive_db_path'] . '.lock')) { return; }
        $handle = fopen($run['archive_db_path'] . '.lock', 'rb');
        if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return; }
        $otherKey = Kiwi_Retention_Source_Registry::SOURCE_LANDING_SESSION_ENGAGEMENTS;
        $otherLock = $f['runs']->acquire_source_creation_lock($otherKey);
        if ($otherLock === null) { flock($handle, LOCK_UN); fclose($handle); return; }
        try {
            $otherSource = (new Kiwi_Retention_Source_Registry())->get($otherKey);
            $row = $wpdb->get_row('SELECT * FROM ' . $otherSource['source_table'] . ' WHERE id=900001');
            $result = $f['archive']->archive_snapshot_batch($otherSource, [$row], $run['cutoff_value'],
                'scale-other-source-' . bin2hex(random_bytes(5)), $run['archive_db_path']);
            if (empty($result['success'])) { throw new RuntimeException('Concurrent-source fixture did not commit'); }
            $interference = true;
        } finally {
            $f['runs']->release_source_creation_lock($otherLock);
            flock($handle, LOCK_UN); fclose($handle);
        }
    };
}
$wpdb->read_result_bytes = 0;
$cpuBefore = getrusage();
$ioBefore = is_readable('/proc/self/io') ? file_get_contents('/proc/self/io') : '';
$started = hrtime(true);
try {
    $result = $context['action'] === 'scheduler'
        ? $f['plugin']->run_retention_cleanup_scheduler_daily()['source_results'][$f['key']]
        : $f['plugin']->run_retention_cleanup_worker($f['key']);
} finally { $f['lock']->release_injected(); }
$elapsed = (hrtime(true) - $started) / 1e9;
$cpuAfter = getrusage();
$cpuSeconds = static fn(array $usage): float => (float) ($usage['ru_utime.tv_sec'] ?? 0)
    + (float) ($usage['ru_stime.tv_sec'] ?? 0)
    + ((float) ($usage['ru_utime.tv_usec'] ?? 0) + (float) ($usage['ru_stime.tv_usec'] ?? 0)) / 1000000;
$ioAfter = is_readable('/proc/self/io') ? file_get_contents('/proc/self/io') : '';
$io = [];
foreach (['read_bytes', 'write_bytes', 'rchar', 'wchar'] as $name) {
    if (preg_match('/^' . $name . ':\s+(\d+)/m', $ioBefore, $a)
        && preg_match('/^' . $name . ':\s+(\d+)/m', $ioAfter, $b)) { $io[$name] = (int) $b[1] - (int) $a[1]; }
}
$bytes = $wpdb->read_result_bytes;
$usage = is_readable('/proc/self/status') ? file_get_contents('/proc/self/status') : '';
preg_match('/^VmHWM:\s+(\d+) kB/m', $usage, $peak);
echo json_encode([
    'pid'=>getmypid(), 'connection'=>(int) $wpdb->get_var('SELECT CONNECTION_ID()'), 'seconds'=>$elapsed,
    'memory_limit'=>ini_get('memory_limit'),
    'code_root'=>ABSPATH, 'worker_sha256'=>sms_test_worker_digest(ABSPATH),
    'cpu_seconds'=>$cpuSeconds($cpuAfter) - $cpuSeconds($cpuBefore), 'io'=>$io,
    'peak_php_bytes'=>memory_get_peak_usage(true), 'peak_rss_bytes'=>isset($peak[1]) ? (int) $peak[1] * 1024 : null,
    'read_result_bytes'=>$bytes, 'other_write_applied'=>$interference, 'result'=>$result,
    'sale_reads'=>$wpdb->sms_sale_reads, 'history_reads'=>$wpdb->sms_history_reads,
    'lock_wait_injected'=>$f['lock']->injected,
    'run'=>sms_test_run_metadata(), 'cron'=>$GLOBALS['engagement_test_cron'] ?? [],
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

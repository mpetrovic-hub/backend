<?php

// php tests/handoff-compaction-wp-engine.php PRIVATE_TEST_ROOT
// Requires a disposable, installed WordPress with this checkout as its active plugin.
// Test wp-config: static DB_NAME=codex_test_134, DB_HOST=127.0.0.1:33134,
// WP_ENVIRONMENT_TYPE=local, DISABLE_WP_CRON=true, KIWI_RETENTION_WORKER_ROW_LIMIT=2,
// KIWI_RETENTION_ARCHIVE_ROOT=PRIVATE_TEST_ROOT . '/archive-' . getenv('KIWI_HANDOFF_TEST_RUN_ID').
// PHP must load mysqli, PDO MySQL and PDO SQLite. No production config or credentials are used.
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root . '/wordpress/wp-load.php') || !is_file($root . '/wp-cli.phar')) {
    throw new RuntimeException('An explicit private WordPress test root is required.');
}
$config_source = file_get_contents($root . '/wordpress/wp-config.php');
foreach (['DB_NAME' => 'codex_test_134', 'DB_HOST' => '127.0.0.1:33134', 'WP_ENVIRONMENT_TYPE' => 'local'] as $name => $value) {
    $pattern = '/define\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*[\'"]' . preg_quote($value, '/') . '[\'"]\s*\)/';
    if (!preg_match($pattern, $config_source)) { throw new RuntimeException('Static disposable configuration required before WordPress bootstrap.'); }
}
$run_tag = bin2hex(random_bytes(6));
putenv('KIWI_HANDOFF_TEST_RUN_ID=' . $run_tag);
require $root . '/wordpress/wp-load.php';
if (DB_NAME !== 'codex_test_134' || DB_HOST !== '127.0.0.1:33134' || wp_get_environment_type() !== 'local'
    || $wpdb->prefix !== 'hc134_' || !DISABLE_WP_CRON) { throw new RuntimeException('Disposable local test target required.'); }
require_once dirname(__DIR__) . '/tools/database/class-handoff-raw-context-compactor.php';
require_once dirname(__DIR__) . '/tools/database/class-handoff-raw-context-compaction-service.php';
$checks = 0;
function hc_check(bool $ok, string $message): void
{
    global $checks; if (!$ok) { throw new RuntimeException($message); } $checks++;
}
function hc_sql(string $sql): void
{
    global $wpdb; if ($wpdb->query($sql) === false) { throw new RuntimeException('Fixture SQL failed.'); }
}
$artifact = dirname(__DIR__) . '/tools/database/kiwi-handoff-raw-context-compaction.php';
$counter = 0;
$cli = static function (string $mode, array $options, int $expected_exit = 0) use ($root, $artifact): array {
    $args = [PHP_BINARY, $root . '/wp-cli.phar', '--path=' . $root . '/wordpress', '--require=' . $artifact,
        'kiwi', 'retention', 'handoff-compaction', $mode];
    foreach ($options as $key => $value) { $args[] = '--' . $key . '=' . $value; }
    $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('WP-CLI process failed.'); }
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]); $exit = proc_close($process);
    file_put_contents($root . '/last-command.log', $out . $err);
    hc_check($exit === $expected_exit, 'Actual WP-CLI exit code; inspect private last-command.log');
    hc_check(trim($err) === '', 'Actual WP-CLI emits no bootstrap warnings');
    $result = json_decode(trim($out), true, 32, JSON_THROW_ON_ERROR);
    hc_check(is_array($result), 'Actual command emits exactly one JSON result');
    return $result;
};
$preview = static function (array $options = []) use ($cli, $root, $run_tag, &$counter): array {
    $packet = $root . '/packet-' . $run_tag . '-' . (++$counter) . '.json';
    return [$packet, $cli('preview', ['packet' => $packet] + $options)];
};
$apply = static function (array $packet, int $exit = 0) use ($cli): array {
    return $cli('apply', ['packet' => $packet[0], 'packet-id' => $packet[1]['packet_id']], $exit);
};
$table = $wpdb->prefix . 'kiwi_landing_handoff_events';
$runs = new Kiwi_Retention_Cleanup_Run_Repository();
foreach ([new Kiwi_Landing_Handoff_Event_Repository(), $runs, new Kiwi_Retention_Table_Growth_Snapshot_Repository(),
    new Kiwi_Landing_Page_Session_Repository(), new Kiwi_Landing_Session_Engagement_Repository(),
    new Kiwi_Landing_Funnel_Daily_Summary_Repository(), new Kiwi_Landing_Funnel_Daily_Tkzone_Summary_Repository(),
    new Kiwi_Sales_Repository(), new Kiwi_Operational_Event_Repository(), new Kiwi_Click_Attribution_Repository()] as $repo) { $repo->create_table(); }
if ($wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name=%s", Kiwi_Retention_Archive_Health_Store::STATE_OPTION)) === null) {
    $wpdb->insert($wpdb->options, ['option_name' => Kiwi_Retention_Archive_Health_Store::STATE_OPTION,
        'option_value' => json_encode(['format_version' => 1, 'revision' => 0, 'activated_at' => null,
            'active_attempt_id' => null, 'last_confirmed_attempt_id' => null,
            'last_freshness_completed_at' => null, 'last_attempt_sequence' => 0]), 'autoload' => 'no']);
}
hc_check(!empty((new Kiwi_Retention_Archive_Health_Store())->pending_gate()['allowed']), 'Explicit local health-state preparation has no Pending attempt');
foreach ([$table, $runs->get_table_name(), $wpdb->prefix . 'kiwi_landing_page_sessions',
    $wpdb->prefix . 'kiwi_landing_session_engagements', $wpdb->prefix . 'kiwi_sales'] as $name) { hc_sql('DELETE FROM ' . $name); }
$today = new DateTimeImmutable(current_time('Y-m-d') . ' 00:00:00', wp_timezone());
$date = static function (string $relative) use ($today): string { return $today->modify($relative)->format('Y-m-d H:i:s'); };
$settings = static function (int $days, bool $live = false): void {
    update_option('kiwi_retention_settings', ['landing_handoff_events' => ['retention_days' => $days, 'enabled' => $live, 'dry_run' => !$live]]);
};
$settings(21);
$hints = ['ua_ch_supported' => 1, 'ua_ch_mobile' => 1, 'ua_ch_platform' => 'Android',
    'ua_ch_platform_version' => '15', 'ua_ch_model' => 'Pixel 9', 'ua_ch_brands' => 'Chrome', 'ua_ch_full_version_list' => 'Chrome 140'];
$insert = static function (int $id, string $created, ?string $raw = null, array $fields = []) use ($table, $hints): void {
    global $wpdb;
    $row = ['id' => $id, 'created_at' => $created, 'landing_key' => 'hc134', 'service_key' => 'test', 'pid' => '106',
        'session_token' => 'fixture-' . $id, 'handoff_id' => 'handoff-' . $id, 'event_type' => 'sms_handoff_hidden',
        'tksource' => 'fixture', 'tkzone' => 'zone', 'user_agent' => 'Android Chrome/140', 'elapsed_ms' => 123,
        'raw_context' => $raw ?? json_encode(['event_value' => 'Ä 😀', 'ua_client_hints' => $hints,
            'outer' => ['empty_object' => (object) [], 'empty_array' => [], 'number' => 1.0, 'flag' => true]], JSON_PRESERVE_ZERO_FRACTION)] + $hints;
    if ($wpdb->insert($table, array_replace($row, $fields)) !== 1) { throw new RuntimeException('Synthetic Handoff insert failed.'); }
    if ($wpdb->insert($wpdb->prefix . 'kiwi_landing_page_sessions', ['id' => $id, 'created_at' => $created,
        'landing_key' => 'hc134', 'service_key' => 'test', 'pid' => '106', 'session_token' => 'fixture-' . $id,
        'tksource' => 'fixture', 'tkzone' => 'zone', 'device_brand' => 'Google', 'os' => 'Android', 'os_version' => '15', 'browser' => 'Chrome']) !== 1) {
        throw new RuntimeException('Synthetic analytics Session insert failed.');
    }
    if ($wpdb->insert($wpdb->prefix . 'kiwi_landing_session_engagements', ['id' => $id, 'created_at' => $created, 'updated_at' => $created,
        'landing_key' => 'hc134', 'service_key' => 'test', 'pid' => '106', 'session_token' => 'fixture-' . $id,
        'tksource' => 'fixture', 'tkzone' => 'zone', 'page_loaded_at' => $created, 'first_cta_click_at' => $created,
        'first_cta1_click_at' => $created, 'cta_click_count' => 1, 'cta1_click_count' => 1] + $hints) !== 1) {
        throw new RuntimeException('Synthetic analytics Engagement insert failed.');
    }
};
$snapshot = static function () use ($table): array {
    global $wpdb; $rows = $wpdb->get_results('SELECT * FROM ' . $table . ' ORDER BY id', ARRAY_A);
    hc_check($wpdb->last_error === '', 'Complete Handoff snapshot succeeds'); return array_column($rows, null, 'id');
};
$insert(1, $date('-21 days -1 second')); $insert(2, $date('-21 days'));
$insert(3, $date('-7 days -1 second')); $insert(4, $date('-7 days')); $insert(5, $date('-1 day'));
$insert(6, $date('-10 days'), null, ['ua_ch_platform' => 'android']);
$insert(7, $date('-10 days'), '{invalid');
$insert(8, $date('-10 days'), '{"ua_client_hints":{},"ua_client_hints":{}}');
$insert(9, $date('-10 days'), '{"event_value":true}');
$empty = array_fill_keys(Kiwi_Handoff_Raw_Context_Compactor::COLUMNS, ''); $empty['ua_ch_supported'] = 0; $empty['ua_ch_mobile'] = 0;
$insert(10, $date('-10 days'), '{"event_value":0,"ua_client_hints":[]}', $empty);
$before = $snapshot();

$stats = static function () use ($date, $wpdb): array {
    $from = substr($date('-30 days'), 0, 10); $to = substr($date('today'), 0, 10);
    foreach ([new Kiwi_Landing_Funnel_Daily_Summary_Aggregation_Service(),
        new Kiwi_Landing_Funnel_Daily_Tkzone_Summary_Aggregation_Service()] as $service) {
        hc_check(!empty($service->refresh_range($from, $to)['success']), 'Real Main/TK aggregation succeeds');
    }
    $traffic = new Kiwi_Traffic_Source_Funnel_Statistics_Repository();
    hc_check($traffic->create_view(), 'Real traffic/device view creation succeeds');
    $output = [];
    foreach (['kiwi_landing_funnel_daily_summary', 'kiwi_landing_funnel_daily_tkzone_summary',
        substr($traffic->get_view_name(), strlen($wpdb->prefix)), substr($traffic->get_one_for_all_view_name(), strlen($wpdb->prefix))] as $suffix) {
        $rows = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . $suffix, ARRAY_A);
        hc_check($wpdb->last_error === '', 'Real statistics query succeeds');
        foreach ($rows as &$row) { foreach (['id', 'created_at', 'updated_at', 'refreshed_at'] as $key) { unset($row[$key]); } } unset($row);
        usort($rows, static function ($a, $b) { return strcmp(json_encode($a), json_encode($b)); }); $output[$suffix] = $rows;
        hc_check(count($rows) > 0, 'Statistics comparison exercises nonempty results: ' . $suffix);
    }
    return $output;
};
$stats_before = $stats();
foreach (['kiwi_landing_funnel_daily_summary', 'kiwi_landing_funnel_daily_tkzone_summary'] as $summary_name) {
    hc_check(array_sum(array_column($stats_before[$summary_name], 'handoff_successes')) > 0, 'Main/TK comparison includes actual Handoff successes');
}
hc_check($cli('preview', ['packet' => ABSPATH . 'public-packet.json'], 2)['error_code'] === 'packet_must_be_private', 'Public packet location is rejected');
hc_check($cli('preview', ['packet' => $root . '/invalid-limit.json', 'limit' => 501], 2)['error_code'] === 'limit_invalid', 'Unbounded packet is rejected');
hc_check($cli('preview', ['packet' => $root . '/invalid-cursor.json', 'after-created' => '2026-02-31 00:00:00', 'after-id' => 1], 2)['error_code'] === 'cursor_invalid', 'Invalid cursor date is rejected');
$packet = $preview(['limit' => 500]); $p = $packet[1];
hc_check($p['inspected_rows'] === 7 && $p['eligible_rows'] === 3 && $p['changed_rows'] === 0, 'Actual WP-CLI date window and preview counts');
hc_check($before === $snapshot(), 'Preview writes zero Handoffs, including boundaries');
hc_check($p['window']['archive_cutoff'] === $date('-21 days') && $p['window']['compaction_cutoff'] === $date('-7 days'), 'WordPress calendar boundaries');
hc_check(strpos(file_get_contents($packet[0]), 'Chrome') === false && strpos(file_get_contents($packet[0]), 'raw_context') === false, 'Packet contains no raw/device values');
$first_page = $preview(['limit' => 2]);
$next = $preview(['limit' => 500, 'after-created' => $first_page[1]['next_cursor']['created_at'], 'after-id' => $first_page[1]['next_cursor']['id']]);
hc_check($first_page[1]['has_more'] && $first_page[1]['inspected_rows'] + $next[1]['inspected_rows'] === 7, 'Cursor progresses past skipped rows without omission');
$written = $apply($packet);
hc_check($written['changed_rows'] === 3 && $written['actual_saving_bytes'] === $p['estimated_saving_bytes'], 'Actual writes exactly match preview bytes');
$after = $snapshot();
foreach ($before as $id => $row) {
    $actual = $after[$id];
    if (in_array((int) $id, [2, 3, 10], true)) {
        $old = json_decode($row['raw_context']); unset($old->ua_client_hints);
        hc_check($old == json_decode($actual['raw_context']), 'Retained JSON for each changed ID');
        $actual['raw_context'] = $row['raw_context'];
    }
    hc_check($actual === $row, 'Every other stored column and all young/ineligible rows are byte-identical');
}
hc_check($stats_before === $stats(), 'Real Main, TK-zone, Traffic Source and device results remain equal');
hc_check($apply($packet)['changed_rows'] === 0, 'Actual WP-CLI repeat is idempotent');
$generation = (new Kiwi_Retention_Sqlite_Archive_Service())->resolve_archive_db_path();
$held = (new Kiwi_Retention_Archive_Lock())->acquire_for_archive($generation);
hc_check(!empty($held['acquired']), 'Test peer holds the actual generation lock');
$locked_apply = $apply($packet, 2);
hc_check($locked_apply['error_code'] === 'archive_lock_active' && $locked_apply['changed_rows'] === 0, 'Concurrent real generation lock defers apply without changes');
$held['handle']->release();
$bad = $root . '/tampered.json'; $envelope = json_decode(file_get_contents($packet[0]), true);
$envelope['payload'] .= ' '; file_put_contents($bad, json_encode($envelope));
hc_check($cli('apply', ['packet' => $bad, 'packet-id' => $p['packet_id']], 2)['error_code'] === 'packet_signature_invalid', 'Tampered packet rejected');

$insert(20, $date('-10 days')); $changed = $preview(['limit' => 500]);
$insert(21, $date('-10 days'));
hc_sql("UPDATE {$table} SET ua_ch_platform='ANDROID' WHERE id=20");
$r = $apply($changed);
hc_check($r['changed_rows'] === 0 && ($r['skip_reasons']['changed_since_preview'] ?? 0) === 1, 'Changed column skipped; newly inserted ID is never substituted');
$wpdb->delete($table, ['id' => 20]);
$period = $preview(['limit' => 500]); $settings(7);
hc_check($preview(['limit' => 500])[1]['inspected_rows'] === 0, 'Seven-day retention has an empty compaction window');
hc_check($apply($period)['changed_rows'] === 0, 'Current retention period wins over the approved older window');
$settings(21);
$missing = $preview(['limit' => 500]); $wpdb->delete($table, ['id' => 21]);
hc_check(($apply($missing)['skip_reasons']['missing_or_connection_changed'] ?? 0) === 1, 'Deleted row skipped without replacement');

// An actual frozen and partially archived run owns its original rows after the period changes.
$settings(30); $insert(39, $date('-25 days')); $insert(40, $date('-25 days')); $frozen_packet = $preview(['limit' => 500]);
$settings(21, true);
$cleanup = new Kiwi_Retention_Cleanup_Service(); $start = $cleanup->run_source('landing_handoff_events', 'manual');
hc_check(!empty($start['run_id']), 'Real Handoff cleanup freezes an audit scope');
$child = proc_open([PHP_BINARY, $root . '/wp-cli.phar', '--path=' . $root . '/wordpress', 'eval-file',
    __DIR__ . '/fixtures/handoff-compaction-archive-interruption.php'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $child_pipes);
hc_check(is_resource($child), 'Actual interruption child starts');
fclose($child_pipes[0]); $child_out = stream_get_contents($child_pipes[1]); fclose($child_pipes[1]);
$child_error = stream_get_contents($child_pipes[2]); fclose($child_pipes[2]);
hc_check(proc_close($child) === 23 && trim($child_out) === 'fixture_archive_page_committed' && trim($child_error) === '',
    'Actual worker process terminates immediately after the SQLite page commit');
$partial_audit = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $start['run_id']), ARRAY_A);
hc_check($partial_audit['finished_at'] === null && (int) $partial_audit['deleted_rows'] === 0,
    'Actual worker interruption precedes audit progress and deletion');
// Simulate expiry of only the interrupted child's advisory worker lease; keep its audit and receipts intact.
delete_transient('kiwi_retention_cleanup_worker_lock_landing_handoff_events');
$settings(30);
$r = $apply($frozen_packet);
hc_check($r['changed_rows'] === 0 && ($r['skip_reasons']['archive_owned'] ?? 0) >= 1, 'Prepared/partial archive scope protects its rows after a retention change');
for ($i = 0; $i < 30; $i++) {
    $cleanup = new Kiwi_Retention_Cleanup_Service(); $cleanup->run_worker('landing_handoff_events');
    $audit = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $start['run_id']), ARRAY_A);
    if ($audit['finished_at'] !== null) { break; }
}
hc_check($audit['status'] === 'completed' && (int) $audit['archived_rows'] === (int) $audit['deleted_rows'], 'Interrupted real worker resumes with valid receipts and deletions');
$archive_db = new PDO('sqlite:' . $audit['archive_db_path']);
hc_check($archive_db->query('SELECT raw_context FROM ' . $table . ' WHERE _source_pk=40')->fetchColumn() !== false, 'Whole Handoff reaches the real archive');
$whole_context = $archive_db->query('SELECT raw_context FROM ' . $table . ' WHERE _source_pk=40')->fetchColumn();
hc_check(property_exists(json_decode($whole_context), 'ua_client_hints'), 'Archive-first representation retains its hints');
$archive_db = null;

// First compact, then make the same unchanged timestamp archive-due through a shorter period.
$settings(30); $insert(50, $date('-25 days'));
$compact_first = $preview(['limit' => 500]); hc_check($apply($compact_first)['changed_rows'] === 1, 'Compaction can precede archival');
$compact_source = $wpdb->get_var("SELECT raw_context FROM {$table} WHERE id=50");
$settings(21, true); $start = (new Kiwi_Retention_Cleanup_Service())->run_source('landing_handoff_events', 'manual');
for ($i = 0; $i < 30; $i++) {
    (new Kiwi_Retention_Cleanup_Service())->run_worker('landing_handoff_events');
    $audit = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $runs->get_table_name() . ' WHERE run_id=%s', $start['run_id']), ARRAY_A);
    if ($audit['finished_at'] !== null) { break; }
}
hc_check($audit['status'] === 'completed', 'Compacted Handoff archives and deletes normally');
$archive_db = new PDO('sqlite:' . $audit['archive_db_path']);
hc_check($archive_db->query('SELECT raw_context FROM ' . $table . ' WHERE _source_pk=50')->fetchColumn() === $compact_source, 'Exact compacted bytes survive the real receipt/archival path');
hc_check($archive_db->query('PRAGMA quick_check')->fetchColumn() === 'ok', 'Actual future archive passes SQLite quick_check'); $archive_db = null;

// A real SQL failure after one committed row preserves progress and rolls back only the failing row.
$settings(21);
foreach ([70, 71, 72] as $id) { $insert($id, $date('-10 days')); }
$failure_packet = $preview(['limit' => 500]); $update_count = 0;
$inject_failure = static function (string $sql) use ($table, &$update_count): string {
    if (str_starts_with($sql, 'UPDATE ' . $table . ' h SET h.raw_context=') && ++$update_count === 2) {
        return 'UPDATE hc134_deliberately_missing_table SET x=1';
    }
    return $sql;
};
$old_suppression = $wpdb->suppress_errors(true); add_filter('query', $inject_failure);
try { $failure_result = (new Kiwi_Handoff_Raw_Context_Compaction_Service())->apply($failure_packet[0], $failure_packet[1]['packet_id']); }
finally { remove_filter('query', $inject_failure); $wpdb->suppress_errors($old_suppression); }
hc_check(!empty($failure_result['stopped']) && $failure_result['changed_rows'] === 1 && $failure_result['failed_rows'] === 1
    && $failure_result['actual_saving_bytes'] > 0, 'SQL failure reports committed progress and stops the packet');
hc_check($apply($failure_packet)['changed_rows'] === 2, 'Same approved packet safely resumes after the SQL error');

// wpdb may reconnect and retry COMMIT on a new connection, after the old transaction was rolled back.
$insert(80, $date('-10 days')); $reconnect_packet = $preview(['limit' => 500]);
$local_credentials = json_decode(file_get_contents($root . '/credentials.json'), true, 16, JSON_THROW_ON_ERROR);
hc_check($local_credentials['dsn'] === 'mysql:host=127.0.0.1;port=33134;charset=utf8mb4', 'Fault injection uses only the explicit local test server');
$peer = new PDO($local_credentials['dsn'], $local_credentials['username'], $local_credentials['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
unset($local_credentials); $kill_once = true;
$disconnect_at_commit = static function (string $sql) use ($peer, &$kill_once): string {
    global $wpdb;
    if ($sql === 'COMMIT' && $kill_once) {
        $kill_once = false; $connection_id = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        $peer->exec('KILL ' . $connection_id);
    }
    return $sql;
};
$old_suppression = $wpdb->suppress_errors(true); add_filter('query', $disconnect_at_commit);
try { $reconnect_result = (new Kiwi_Handoff_Raw_Context_Compaction_Service())->apply($reconnect_packet[0], $reconnect_packet[1]['packet_id']); }
finally { remove_filter('query', $disconnect_at_commit); $wpdb->suppress_errors($old_suppression); $peer = null; }
hc_check(!empty($reconnect_result['stopped']) && $reconnect_result['changed_rows'] === 0
    && $reconnect_result['uncertain_ids'] === [80], 'A reconnected empty COMMIT cannot report a confirmed change');
hc_check(property_exists(json_decode($wpdb->get_var("SELECT raw_context FROM {$table} WHERE id=80")), 'ua_client_hints'), 'Lost original transaction did not compact its row');
hc_check($apply($reconnect_packet)['changed_rows'] === 1, 'Same packet retries the unconfirmed row safely');

// Calendar arithmetic remains seven complete local dates across a DST transition.
$dst_file = $root . '/dst-calendar-' . $run_tag . '.json';
$dst = (new Kiwi_Handoff_Raw_Context_Compaction_Service(static function (): DateTimeImmutable {
    return new DateTimeImmutable('2026-03-30 12:00:00', wp_timezone());
}))->preview($dst_file);
hc_check($dst['window']['compaction_cutoff'] === '2026-03-23 00:00:00', 'WordPress DST calendar boundary');

// Same-state logical and physical comparison in expendable archives through the real archive writer.
$settings(30); $large = $hints; $large['ua_ch_brands'] = str_repeat('Google Chrome 140;', 45);
$large['ua_ch_full_version_list'] = str_repeat('Chromium 140.0.7339.0;', 40);
for ($id = 100; $id < 228; $id++) {
    $insert($id, $date('-25 days'), json_encode(['event_value' => 'fixture', 'ua_client_hints' => $large]), $large);
}
$source = (new Kiwi_Retention_Source_Registry())->get('landing_handoff_events');
$make_archive = static function (string $name) use ($root, $run_tag, $source, $date): array {
    $config = new class($root . '/measure-' . $run_tag . '-' . $name) extends Kiwi_Config {
        private $root; public function __construct(string $root) { $this->root = $root; }
        public function get_retention_archive_root(): string { return $this->root; }
    };
    $service = new Kiwi_Retention_Sqlite_Archive_Service($config); $path = $service->resolve_archive_db_path();
    $r = $service->archive_primary_key_chunk($source, $date('-21 days'), 'hc134-measure', 99, 227, 500, 60, $path);
    hc_check(!empty($r['success']) && $r['archived_rows'] === 128, 'Actual archive writer copies the same bounded 128 IDs');
    $db = new PDO('sqlite:' . $path); $db->exec('PRAGMA wal_checkpoint(TRUNCATE)'); $db->exec('VACUUM');
    hc_check($db->query('PRAGMA quick_check')->fetchColumn() === 'ok', 'Measurement archive passes quick_check');
    $bytes = (int) $db->query('SELECT SUM(length(CAST(raw_context AS BLOB))) FROM ' . $source['source_table'])->fetchColumn();
    $rows = $db->query('SELECT * FROM ' . $source['source_table'] . ' ORDER BY _source_pk')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) { unset($row['_archived_at'], $row['raw_context']); } unset($row);
    $db = null; clearstatcache(true, $path);
    return ['raw_bytes' => $bytes, 'file_bytes' => filesize($path), 'rows' => $rows];
};
$measurement_before = $make_archive('before');
$size_packet = $preview(['limit' => 500]); $size_result = $apply($size_packet);
hc_check($size_result['changed_rows'] === 128, 'Actual packet compacts exactly the measured 128 IDs');
$measurement_after = $make_archive('after');
hc_check($measurement_before['rows'] === $measurement_after['rows'], 'Physical comparison has identical IDs and all other archive columns');
hc_check($measurement_before['raw_bytes'] - $measurement_after['raw_bytes'] === $size_result['actual_saving_bytes'], 'Archived raw bytes match confirmed source savings');
hc_check($measurement_after['file_bytes'] < $measurement_before['file_bytes'], 'Identically packed future archive is physically smaller');
unset($measurement_before['rows'], $measurement_after['rows']);
echo json_encode(['status' => 'passed', 'checks' => $checks, 'engine' => $wpdb->get_var('SELECT VERSION()'),
    'wordpress' => get_bloginfo('version'), 'wp_cli' => 'actual --require preview/apply',
    'archive_before' => $measurement_before, 'archive_after' => $measurement_after,
    'actual_saving_bytes' => $size_result['actual_saving_bytes']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";

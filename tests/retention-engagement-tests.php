<?php

// Standalone real-engine checks. Credentials stay in a private local file.
// PHPRC must enable PDO mysql/sqlite and be inherited by the child processes.
$test_code_root = getenv('KIWI_RETENTION_TEST_CODE_ROOT');
if (is_string($test_code_root) && $test_code_root !== '') {
    $test_code_root = realpath($test_code_root);
    if ($test_code_root === false || !is_dir($test_code_root . '/includes')) {
        throw new RuntimeException('Invalid explicit test code snapshot');
    }
} else { $test_code_root = dirname(__DIR__); }
define('ABSPATH', $test_code_root . '/');
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
$GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
$GLOBALS['engagement_test_transients'] = [];
function current_time($type, $gmt = false) { return $GLOBALS['engagement_test_now']; }
function get_option($key, $default = false) { return $GLOBALS['retention_test_options'][$key] ?? $default; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function get_transient($key) { return $GLOBALS['engagement_test_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl = 0) { $GLOBALS['engagement_test_transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['engagement_test_transients'][$key]); return true; }
function dbDelta($sql) { global $wpdb; if ($wpdb->query($sql) === false) { throw new RuntimeException('fixture_schema_failed'); } }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1): void
{
    $GLOBALS['engagement_test_actions'][$hook] = ['callback' => $callback, 'accepted_args' => $accepted_args];
}
function wp_next_scheduled($hook, $args = [])
{
    foreach ($GLOBALS['engagement_test_cron'] ?? [] as $event) {
        if ($event['hook'] === $hook && $event['args'] === $args) { return $event['time']; }
    }
    return false;
}
function wp_schedule_single_event($timestamp, $hook, $args = []): bool
{
    if (($GLOBALS['retention_test_schedule_failures'] ?? 0) > 0) {
        --$GLOBALS['retention_test_schedule_failures'];
        return false;
    }
    $GLOBALS['engagement_test_cron'][] = ['time' => $timestamp, 'hook' => $hook, 'args' => $args];
    return true;
}

foreach (['core/class-config.php', 'core/class-database-table-names.php',
    'core/class-mysql-text-comparison.php',
    'repositories/class-retention-archive-health-store.php', 'repositories/class-operational-event-repository.php',
    'repositories/interface-statistics-read-repository.php',
    'repositories/class-landing-session-engagement-repository.php', 'repositories/class-landing-page-session-repository.php',
    'repositories/class-landing-funnel-daily-summary-repository.php', 'repositories/class-landing-funnel-daily-tkzone-summary-repository.php',
    'repositories/class-retention-cleanup-run-repository.php', 'repositories/class-retention-table-growth-snapshot-repository.php',
    'services/class-landing-session-engagement-evaluator-interface.php', 'services/class-retention-source-registry.php',
    'services/class-retention-archive-name.php', 'services/class-retention-archive-write-block.php',
    'services/class-retention-archive-lock.php', 'services/class-retention-sqlite-archive-service.php',
    'services/class-retention-coverage-gate.php', 'services/class-operational-event-service.php',
    'services/class-retention-corruption-safety-gate-coordinator.php', 'services/class-retention-worker-support.php',
    'services/class-retention-archive-check-supervisor.php', 'services/class-retention-archive-health-controller.php',
    'services/class-retention-archive-health-service.php',
    'services/class-retention-cleanup-service.php',
    'services/class-retention-sms-statistics.php', 'services/class-retention-sms-worker.php',
    'services/class-retention-sms-deletion-evidence.php', 'services/class-retention-sms-archive-batches.php',
    'services/class-retention-archive-reader.php', 'services/class-retention-engagement-worker.php'] as $file) {
    require_once ABSPATH . 'includes/' . $file;
}
require_once ABSPATH . 'tools/database/migrations/class-retention-archive-read-indexes-migration-service.php';
require_once ABSPATH . 'includes/core/class-plugin.php';

final class Engagement_Test_Cleanup_Dispatcher extends Kiwi_Retention_Cleanup_Service
{
    private $worker;
    public function __construct(Kiwi_Retention_Engagement_Worker $worker) { $this->worker = $worker; }
    protected function engagement_worker(): Kiwi_Retention_Engagement_Worker { return $this->worker; }
}

final class Engagement_Test_Plugin extends Kiwi_Plugin
{
    private $cleanup;
    public function __construct(Kiwi_Retention_Engagement_Worker $worker) { $this->cleanup = new Engagement_Test_Cleanup_Dispatcher($worker); }
    protected function build_retention_cleanup_service(): Kiwi_Retention_Cleanup_Service { return $this->cleanup; }
    protected function log_retention_cleanup(string $message): void {}
    public function start_source(): array
    {
        return (new ReflectionMethod(Kiwi_Plugin::class, 'run_retention_cleanup_source'))
            ->invoke($this, 'landing_session_engagements', 'manual');
    }
}

final class Engagement_Test_Wpdb
{
    public $prefix = 't72_';
    public $last_error = '';
    public $insert_id = 0;
    public $pdo;
    public $fail_audit_once = false;
    public $queries = null;
    public $read_result_bytes = 0;
    public $maximum_limit = 0;
    public $source_page_delay_us = 0;
    public $sms_sale_delay_us = 0;
    public $sms_sale_reads = 0;
    public $sms_history_reads = 0;
    public $retention_run_audit_reads = 0;
    public $sms_sales_hook;
    public $last_failure_code = 0;
    public $fail_summary_reads = false;
    public $fail_after_reads = false;
    public $fail_open_audit_reads = 0;
    public $fail_run_audit_reads = 0;
    public $fail_target_reads = 0;
    public $fail_audit_inserts = 0;
    public $fail_creation_locks = 0;
    public $fail_zero_query_table = '';
    public $metadata_version = null;
    public $change_comparison_weights = false;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }
    public function get_charset_collate() { return 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci'; }
    public function prepare(string $sql, ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
        $i = 0;
        return preg_replace_callback('/%([sd])/', function ($match) use (&$i, $args) {
            $value = $args[$i++];
            return $match[1] === 'd' ? (string) (int) $value : $this->pdo->quote((string) $value);
        }, $sql);
    }
    public function query(string $sql)
    {
        $this->last_error = '';
        try {
            if ($this->fail_audit_inserts > 0 && preg_match('/^INSERT INTO t72_kiwi_retention_cleanup_runs/', $sql)) {
                $this->fail_audit_inserts--; throw new RuntimeException('fixture_audit_insert_failure');
            }
            if ($this->fail_audit_once && preg_match('/^UPDATE t72_kiwi_retention_cleanup_runs/', $sql)) {
                $this->fail_audit_once = false; throw new RuntimeException('fixture_audit_failure');
            }
            $result = $this->pdo->exec($sql);
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return $result;
        } catch (Throwable $error) { $this->last_failure_code = (int) ($error instanceof PDOException ? ($error->errorInfo[1] ?? 0) : 0); $this->last_error = 'controlled_fixture_query_failure'; return false; }
    }
    public function get_results(string $sql, $output = ARRAY_A): array
    {
        if ($this->queries !== null) { $this->queries[] = $sql; }
        if (stripos($sql, $this->prefix . 'kiwi_retention_cleanup_runs') !== false) {
            ++$this->retention_run_audit_reads;
        }
        if (strpos($sql, 'FROM t72_kiwi_nth_flow_transactions WHERE sale_reference') !== false) {
            ++$this->sms_sale_reads;
            if ($this->sms_sales_hook !== null) { ($this->sms_sales_hook)($this->sms_sale_reads); }
            if ($this->sms_sale_delay_us > 0) { usleep($this->sms_sale_delay_us); }
        }
        if (strpos($sql, 'AS manifest') !== false && strpos($sql, 'deleted_rows>0') !== false
            && strpos($sql, 'ORDER BY id DESC LIMIT') !== false) { ++$this->sms_history_reads; }
        if (preg_match('/LIMIT (\d+)\s*$/i', $sql, $match)) { $this->maximum_limit = max($this->maximum_limit, (int) $match[1]); }
        if ($this->source_page_delay_us > 0 && strpos($sql, 'SELECT e.*') === 0) { usleep($this->source_page_delay_us); }
        $this->last_error = '';
        if ($this->fail_zero_query_table !== '' && strpos($sql, 'SELECT EXISTS(') === 0
            && strpos($sql, 'FROM ' . $this->fail_zero_query_table . ' WHERE') !== false) {
            $this->last_error = 'controlled_zero_day_read_failure'; return [];
        }
        if ($this->fail_target_reads > 0 && strpos($sql, 'SELECT id FROM t72_kiwi_landing_session_engagements ORDER BY id DESC') === 0) {
            $this->fail_target_reads--; $this->last_error = 'controlled_target_read_failure'; return [];
        }
        if ($this->fail_creation_locks > 0 && strpos($sql, 'SELECT GET_LOCK(') === 0) {
            $this->fail_creation_locks--; $this->last_error = 'controlled_creation_lock_failure'; return [];
        }
        if (preg_match('/^SELECT\s+\*\s+FROM\s+t72_kiwi_retention_cleanup_runs\s+WHERE/i', $sql)) {
            $failure = strpos($sql, 'source_key =') !== false ? 'fail_open_audit_reads' : 'fail_run_audit_reads';
            if ($this->$failure > 0) { $this->$failure--; $this->last_error = 'controlled_audit_read_failure'; return []; }
        }
        if ($this->fail_after_reads && strpos($sql, 'SELECT id FROM t72_kiwi_landing_session_engagements WHERE id>') === 0) {
            $this->last_error = 'controlled_after_read_failure'; return [];
        }
        if ($this->fail_summary_reads && strpos($sql, 'SELECT id,page_loaded_sessions') === 0) {
            $this->last_error = 'controlled_fixture_read_failure'; return [];
        }
        try {
            if ($this->metadata_version !== null) {
                $sql = str_replace('VERSION() AS engine_version', $this->pdo->quote($this->metadata_version) . ' AS engine_version', $sql);
            }
            $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            if ($this->change_comparison_weights && strpos($sql, 'SHA2(WEIGHT_STRING(') !== false) {
                foreach ($rows as &$row) { foreach ($row as &$value) { $value = hash('sha256', 'changed:' . $value); } unset($value); } unset($row);
            }
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    if (is_string($value)) { $this->read_result_bytes += strlen($value); }
                }
            }
            return $rows;
        }
        catch (Throwable $error) { $this->last_error = 'controlled_fixture_read_failure'; return []; }
    }
    public function get_row(string $sql, $output = ARRAY_A): ?array { $rows = $this->get_results($sql); return $rows[0] ?? null; }
    public function get_var(string $sql) { $row = $this->get_row($sql); return $row === null ? null : reset($row); }
    public function get_col(string $sql): array { return array_map(static function ($row) { return reset($row); }, $this->get_results($sql)); }
    public function insert(string $table, array $row, array $formats = []): bool
    {
        $values = array_map(fn($v) => $v === null ? 'NULL' : $this->pdo->quote((string) $v), array_values($row));
        return $this->query('INSERT INTO ' . $table . ' (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', $values) . ')') !== false;
    }
    public function update(string $table, array $row, array $where, ?array $formats = null, ?array $where_formats = null)
    {
        $set = []; $clauses = [];
        foreach ($row as $name => $value) { $set[] = '`' . $name . '`=' . ($value === null ? 'NULL' : $this->pdo->quote((string) $value)); }
        foreach ($where as $name => $value) { $clauses[] = '`' . $name . '`' . ($value === null ? ' IS NULL' : '=' . $this->pdo->quote((string) $value)); }
        return $this->query('UPDATE ' . $table . ' SET ' . implode(',', $set) . ' WHERE ' . implode(' AND ', $clauses));
    }
}

final class Engagement_Test_Config extends Kiwi_Config
{
    public $root;
    public $enabled = true;
    public $dry_run = true;
    public $row_limit = 50000;
    public $time_limit = 60;
    public $pids = null;
    public function get_retention_archive_root(): string { return $this->root; }
    public function get_retention_source_settings(string $key): array { return ['enabled' => $this->enabled, 'dry_run' => $this->dry_run, 'retention_days' => 14]; }
    public function get_retention_worker_row_limit(): int { return $this->row_limit; }
    public function get_retention_worker_time_limit_seconds(): int { return $this->time_limit; }
    public function get_landing_funnel_tkzone_summary_pids(): array { return $this->pids ?? parent::get_landing_funnel_tkzone_summary_pids(); }
}
final class Engagement_Test_Events extends Kiwi_Operational_Event_Service
{
    public $incidents = [];
    public function __construct() {}
    public function get_open_incidents(array $filters = [], int $limit = 100): ?array { return $this->incidents; }
}
final class Engagement_Test_Evaluator implements Kiwi_Landing_Session_Engagement_Evaluator_Interface
{
    private $result;
    public function __construct(array $result = ['is_soft_flag' => 0]) { $this->result = $result; }
    public function evaluate(array $row): array { return $this->result; }
}
class Engagement_Test_Archive extends Kiwi_Retention_Sqlite_Archive_Service
{
    public $before_commit;
    public $after_commit;
    public $after_receipt_readback;
    public function archive_snapshot_batch(array $source, array $rows, string $cutoff, string $batch, string $path): array
    {
        if ($this->before_commit !== null) { ($this->before_commit)(); }
        $result = parent::archive_snapshot_batch($source, $rows, $cutoff, $batch, $path);
        if ($this->after_commit !== null) { ($this->after_commit)($result); }
        return $result;
    }
    public function fetch_verified_snapshots(array $source, string $path, string $batch, array $ids): array
    {
        $snapshots = parent::fetch_verified_snapshots($source, $path, $batch, $ids);
        if ($this->after_receipt_readback !== null) {
            $callback = $this->after_receipt_readback; $this->after_receipt_readback = null;
            $callback($path);
        }
        return $snapshots;
    }
}
final class Engagement_Test_Worker extends Kiwi_Retention_Engagement_Worker
{
    public function cutoff(int $days): string { return $this->build_cutoff_value($days); }
    public function source_transient(bool $active): void
    {
        if ($active) { $this->set_lock('landing_session_engagements'); }
        else { $this->clear_lock('landing_session_engagements'); }
    }
}
final class Engagement_Test_Run_Repository extends Kiwi_Retention_Cleanup_Run_Repository
{
    public $fail_stale_checks = 0;
    public $after_checkpoint_write;
    public $before_delete_audit;
    public $before_open_return;
    public $before_create;
    private function before_creation(string $lock = ''): void
    {
        if ($this->before_create !== null) {
            $callback = $this->before_create; $this->before_create = null; $callback($lock);
        }
    }
    public function create_run(array $data): int
    {
        $this->before_creation();
        return parent::create_run($data);
    }
    public function create_run_with_source_lock(array $data, string $lock): int
    {
        $this->before_creation($lock);
        return parent::create_run_with_source_lock($data, $lock);
    }
    public function mark_stale_unfinished_runs(string $key, int $minutes = 30): ?array
    {
        if ($this->fail_stale_checks > 0) { $this->fail_stale_checks--; return null; }
        return parent::mark_stale_unfinished_runs($key, $minutes);
    }
    public function find_open_run_for_source(string $key): ?array
    {
        $run = parent::find_open_run_for_source($key);
        if ($this->before_open_return !== null) {
            $callback = $this->before_open_return; $this->before_open_return = null; $callback();
        }
        return $run;
    }
    public function update_run_checkpoint(int $id, array $data, array $expected): bool
    {
        if ($this->before_delete_audit !== null && (int) ($data['delete_last_primary_key'] ?? 0) > 0) {
            $callback = $this->before_delete_audit; $this->before_delete_audit = null; $callback();
        }
        $result = parent::update_run_checkpoint($id, $data, $expected);
        if ($result && $this->after_checkpoint_write !== null) {
            $callback = $this->after_checkpoint_write; $this->after_checkpoint_write = null;
            $callback($id, $data);
        }
        return $result;
    }
}

function et_check($condition, string $label): void
{
    if (!$condition) { throw new RuntimeException('FAILED: ' . $label); }
    $GLOBALS['et_checks'] = ($GLOBALS['et_checks'] ?? 0) + 1;
    echo '[PASS] ', $label, "\n";
}
function et_connection(array $settings, string $database = ''): PDO
{
    $pdo = new PDO($settings['dsn'] . ($database === '' ? '' : ';dbname=' . $database), $settings['username'], $settings['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
    return $pdo;
}
function et_engagement(int $id, string $created = '2026-07-06 12:00:00', array $changes = []): array
{
    return array_merge(['id' => $id, 'created_at' => $created, 'updated_at' => '2026-09-01 12:00:00',
        'last_event_at' => $created, 'landing_key' => 'fixture-landing', 'session_token' => 'fixture-' . $id,
        'page_loaded_at' => $created, 'first_cta1_click_at' => $created, 'cta1_click_count' => 2], $changes);
}
function et_session(int $id, int $engagement_id, string $date = '2026-07-06 12:00:00', array $changes = []): array
{
    return array_merge(['id' => $id, 'created_at' => $date, 'landing_key' => 'fixture-landing',
        'session_token' => 'fixture-' . $engagement_id, 'pid' => '106'], $changes);
}
function et_create_health_options(): void
{
    global $wpdb;
    $wpdb->pdo->exec('CREATE TABLE t72_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB');
    $wpdb->insert('t72_options', ['option_name' => Kiwi_Retention_Archive_Health_Store::STATE_OPTION,
        'option_value' => json_encode(['format_version' => 1, 'revision' => 0, 'activated_at' => null,
            'active_attempt_id' => null, 'last_confirmed_attempt_id' => null,
            'last_freshness_completed_at' => null, 'last_attempt_sequence' => 0]), 'autoload' => 'no']);
}

function et_fixture(Engagement_Test_Config $config): array
{
    global $wpdb;
    $GLOBALS['engagement_test_transients'] = [];
    $GLOBALS['engagement_test_cron'] = []; $GLOBALS['engagement_test_actions'] = [];
    foreach (['kiwi_landing_session_engagements', 'kiwi_landing_page_sessions', 'kiwi_retention_cleanup_runs',
        'kiwi_landing_funnel_daily_summary', 'kiwi_landing_funnel_daily_tkzone_summary', 'kiwi_sales', 'options'] as $name) { $wpdb->pdo->exec('DROP TABLE IF EXISTS t72_' . $name); }
    et_create_health_options();
    (new Kiwi_Landing_Session_Engagement_Repository())->create_table();
    (new Kiwi_Landing_Page_Session_Repository())->create_table();
    (new Kiwi_Retention_Cleanup_Run_Repository())->create_table();
    (new Kiwi_Landing_Funnel_Daily_Summary_Repository())->create_table();
    (new Kiwi_Landing_Funnel_Daily_Tkzone_Summary_Repository($config))->create_table();
    $wpdb->pdo->exec('CREATE TABLE t72_kiwi_sales (id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
        status VARCHAR(50) NOT NULL, attribution_metric_date DATE NULL, pid VARCHAR(191) NOT NULL,
        KEY metric_date (attribution_metric_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci');
    $wpdb->fail_zero_query_table = '';
    $config->root = sys_get_temp_dir() . '/codex-retention-72-' . bin2hex(random_bytes(8));
    mkdir($config->root . '/sqlite', 0700, true);
    return et_components($config);
}
function et_components(Engagement_Test_Config $config): array
{
    $events = new Engagement_Test_Events();
    $lock = new Kiwi_Retention_Archive_Lock();
    $repo = new Engagement_Test_Run_Repository();
    $gate = new Kiwi_Retention_Corruption_Safety_Gate_Coordinator($lock, $events, $repo);
    $archive = new Engagement_Test_Archive($config);
    $registry = new Kiwi_Retention_Source_Registry();
    $worker = new Engagement_Test_Worker($config, $registry, $repo, $archive, $events, $lock, $gate);
    return compact('events', 'lock', 'repo', 'gate', 'archive', 'registry', 'worker', 'config');
}

function et_health_pending_scenario(): void
{
    global $wpdb;
    foreach (['write', 'receipt'] as $boundary) {
        $config = new Engagement_Test_Config(); $config->dry_run = false;
        $f = et_fixture($config);
        $source = $f['registry']->get('landing_session_engagements');
        et_full_row($source, et_engagement(1, '2026-05-01 12:00:00'));
        $path = et_archive_sessions($f, [et_session(99, 99, '2026-05-01 12:00:00')]);
        $wpdb->pdo->exec('DROP TABLE IF EXISTS t72_kiwi_operational_events');
        (new Kiwi_Operational_Event_Repository())->create_table();
        $events = new Kiwi_Operational_Event_Service();
        $health = new Kiwi_Retention_Archive_Health_Service($config, $f['archive'], $f['lock'], $events,
            run_repository: $f['repo']);
        $f['worker']->run_source('landing_session_engagements', 'manual');
        if ($boundary === 'receipt') {
            $f['archive']->after_receipt_readback = static function (): void { throw new RuntimeException('fixture_pause_after_receipt'); };
            $f['worker']->run_worker('landing_session_engagements');
            $sqlite = new PDO('sqlite:' . $path);
            et_check((int) $sqlite->query("SELECT COUNT(*) FROM archive_batch_rows WHERE source_pk = 1")->fetchColumn() === 1,
                'Health Pending fixture holds a committed Source-ID receipt before MySQL deletion');
            $sqlite = null;
        }
        $id = bin2hex(random_bytes(16));
        clearstatcache(true, $path);
        $started = $health->with_new_attempt($id, 'manual', basename($path), filesize($path));
        et_check($started['_exit_code'] === 0, 'Health start commits state and attempt in real InnoDB: ' . $boundary);
        $restarted = et_components($config);
        $blocked = $restarted['worker']->run_worker('landing_session_engagements');
        et_check(($blocked['error_code'] ?? '') === 'health_attempt_pending', 'Restarted Engagement worker observes Pending: ' . $boundary);
        et_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
            'Pending preserves real MySQL engagement row: ' . $boundary);
        if ($boundary === 'write') {
            $sqlite = new PDO('sqlite:' . $path);
            et_check((int) $sqlite->query("SELECT COUNT(*) FROM archive_batch_rows WHERE source_pk = 1")->fetchColumn() === 0,
                'Pending prevents actual SQLite archive writes');
            $sqlite = null;
        }
        $aborted = $health->abort($id, true);
        et_check($aborted['_exit_code'] === 0, 'Safe abort persists real availability before Pending release: ' . $boundary);
        $again = $health->abort($id, true);
        et_check($again['_exit_code'] === 0 && $again['attempt']['closed_at'] === $aborted['attempt']['closed_at'],
            'Real InnoDB abort acknowledgement is idempotent');
        $run = et_finish($restarted);
        et_check($run['status'] === 'completed' && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 0,
            'Safe abort permits receipt-proven real Engagement deletion: ' . $boundary);
    }
}
function et_initial_archive_scenario(string $step): void
{
    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    $row = et_full_row($source, et_engagement(1));
    $path = $fixture['archive']->resolve_archive_db_path();
    if ($step === 'existing') {
        et_archive_sessions($fixture, [et_session(11, 1)]);
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec("CREATE TRIGGER reject_initial_identity BEFORE INSERT ON archive_batches
            WHEN NEW.source_key='landing_session_engagements'
            BEGIN SELECT RAISE(ABORT, 'controlled_identity_failure'); END");
        $pdo = null;
    }
    $failed_row = $row;
    if ($step === 'new') { $failed_row['updated_at'] = '2026-10-01 00:00:00'; }
    $failed = false;
    try {
        $fixture['archive']->archive_snapshot_batch($source, [$failed_row], '2026-09-28 00:00:00', 'initial-identity', $path);
    } catch (RuntimeException $error) { $failed = $error->getMessage() === 'archive_snapshot_batch_failed'; }
    et_check($failed, 'Controlled first-batch failure occurs for ' . $step . ' generation');
    if ($step === 'existing') {
        $pdo = new PDO('sqlite:' . $path);
        $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
        $safe_absence = false;
        try { $safe_absence = !$reader->has_source($pdo, $source); } catch (RuntimeException $error) {}
        et_check($safe_absence, 'Failed initial identity leaves no unidentifiable source table in an existing generation');
        $sessions = $fixture['registry']->get('landing_page_sessions');
        et_check($reader->has_source($pdo, $sessions)
            && (int) $pdo->query('SELECT COUNT(*) FROM ' . $sessions['source_table'])->fetchColumn() === 1
            && (int) $pdo->query('SELECT COUNT(*) FROM archive_batch_rows')->fetchColumn() === 1,
            'Failed source initialization preserves existing Session snapshots and receipts');
        $pdo->exec('DROP TRIGGER reject_initial_identity');
        $pdo = null;
    } else {
        clearstatcache(true, $path);
        et_check(!file_exists($path), 'Failed first payload never exposes an incomplete canonical generation');
        et_check($fixture['archive']->list_archive_files() === [], 'An interrupted new generation is absent from reader inventory');
    }
    $result = $fixture['archive']->archive_snapshot_batch($source, [$row], '2026-09-28 00:00:00', 'initial-identity', $path);
    et_check(count($result['rows']) === 1 && Kiwi_Retention_Archive_Reader::snapshot($source, $result['rows'][0])
        === Kiwi_Retention_Archive_Reader::snapshot($source, $row),
        'Retry after first-batch failure verifies the complete payload and Source-ID receipt for ' . $step . ' generation');
    $pdo = new PDO('sqlite:' . $path);
    et_check($pdo->query("SELECT archive_db_path FROM archive_batches WHERE archive_batch_id='initial-identity'")->fetchColumn() === $path,
        'First-batch metadata keeps the canonical archive path for ' . $step . ' generation');
}

function et_session_day_scenario(string $step): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->row_limit = 1;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($source, et_engagement(1));
    if (in_array($step, ['live_conflict', 'archive_conflict'], true)) {
        $archive_date = $step === 'live_conflict' ? '2026-07-05 12:00:00' : '2026-07-06 12:00:00';
        et_archive_sessions($fixture, [et_session(11, 1, $archive_date)]);
        et_full_row($sessions, et_session(11, 1, $step === 'live_conflict' ? '2026-07-06 12:00:00' : '2026-07-05 12:00:00'));
        et_summary($config, '2026-07-06', 1, 2);
        $run = et_finish($fixture, 80);
        et_check($run['status'] === 'failed' && $run['error_code'] === 'archive_reader_snapshot_conflict'
            && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
            'Day-bounded pair lookup still rejects complete cross-day Session conflicts: ' . $step);
        return;
    }
    for ($id = 1; $id <= 100; $id++) { et_full_row($sessions, et_session($id, 1, '2026-07-05 12:00:00')); }
    $target_present = $step === 'target';
    if ($target_present) { et_full_row($sessions, et_session(101, 1)); }
    et_summary($config, '2026-07-06', $target_present ? 1 : 0, $target_present ? 2 : 0);
    $run = et_finish($fixture, 80);
    $day = et_state($run)['daily_results']['2026-07-06']['modes'];
    et_check($run['status'] === 'completed' && $run['gate_status'] === 'passed'
        && $day['main']['metrics']['page_loaded_sessions']['raw'] === ($target_present ? 1 : 0)
        && $day['tkzone']['metrics']['page_loaded_sessions']['raw'] === ($target_present ? 1 : 0),
        'Day-bounded live lookup completes within a small worker budget despite 100 matching off-day Sessions: ' . $step);
    et_check((int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
        'Off-day live Sessions retain their date-independent archive/delete protection: ' . $step);
}

function et_dispatcher_scenario(): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->enabled = false;
    $fixture = et_fixture($config);
    $dispatcher = new Kiwi_Retention_Cleanup_Service($config, $fixture['registry'], $fixture['repo'], null,
        $fixture['archive'], null, $fixture['events'], $fixture['lock'], $fixture['gate']);
    $disabled = $dispatcher->run_source('landing_session_engagements', 'manual');
    $idle = $dispatcher->run_worker('landing_session_engagements');
    et_check($disabled['error_code'] === 'cleanup_disabled' && $idle['error_code'] === 'no_open_cleanup_run',
        'Shared dispatcher preserves disabled Engagement settings without creating a successor run');

    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->row_limit = 1;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $dispatcher = new Kiwi_Retention_Cleanup_Service($config, $fixture['registry'], $fixture['repo'], null,
        $fixture['archive'], null, $fixture['events'], $fixture['lock'], $fixture['gate']);
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $dispatcher->run_source('landing_session_engagements', 'manual');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    et_full_row($source, et_engagement(2, '2026-04-23 12:00:00'));
    for ($attempt = 0; $attempt < 80; $attempt++) {
        $dispatcher->run_worker('landing_session_engagements');
        $run = $fixture['repo']->find_run_by_id((int) $open['id']);
        if ($run['finished_at'] !== null) { break; }
    }
    et_check($run['status'] === 'completed' && (int) $run['deleted_rows'] === 1
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table'] . ' WHERE id=2') === 1,
        'Production dispatcher resumes independent Engagement workers and retains rows above the original target');
    $state = et_state($run);
    et_check((int) $run['target_max_primary_key'] === 1 && $state['after_target'] === 2
        && $state['counts']['rows_before'] === 1 && $state['counts']['rows_after'] === 1,
        'Before and after observations retain their distinct saved ID bounds rather than implying a deletion count');
}

function et_spawn_writer(string $database): array
{
    $environment = getenv(); $environment['KIWI_RETENTION_TEST_DATABASE'] = $database;
    $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, '--writer'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    if (!is_resource($process)) { throw new RuntimeException('fixture_writer_spawn_failed'); }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    return ['process' => $process, 'out' => $pipes[1], 'err' => $pipes[2]];
}
function et_resume_in_new_process(string $database, string $root): void
{
    global $wpdb;
    $parent_connection = (int) $wpdb->pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $environment = getenv();
    $environment['KIWI_RETENTION_TEST_DATABASE'] = $database;
    $environment['KIWI_RETENTION_TEST_ARCHIVE_ROOT'] = $root;
    $process = proc_open([PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, '--resume-existing'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    if (!is_resource($process)) { throw new RuntimeException('fixture_resume_spawn_failed'); }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    et_check($exit === 0 && $error === ''
        && preg_match('/^resume_complete pid=(\d+) connection=(\d+)$/m', $output, $match) === 1
        && (int) $match[1] !== getmypid() && (int) $match[2] !== $parent_connection,
        'Resume uses a new PHP process and a new MariaDB connection');
}
function et_wait_lock_waits(PDO $pdo, int $expected): bool
{
    $deadline = microtime(true) + 4;
    do {
        $waits = $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'")->fetch(PDO::FETCH_ASSOC);
        if ((int) ($waits['Value'] ?? 0) >= $expected) { return true; }
        usleep(20000);
    } while (microtime(true) < $deadline);
    return false;
}
function et_join_writer(array $child): void
{
    stream_set_blocking($child['out'], true); stream_set_blocking($child['err'], true);
    $output = stream_get_contents($child['out']); $error = stream_get_contents($child['err']);
    fclose($child['out']); fclose($child['err']);
    $exit = proc_close($child['process']);
    et_check($exit === 0 && strpos($output, 'writer_complete') !== false && $error === '', 'Real concurrent writer finishes without errors');
}
function et_full_row(array $source, array $row): array
{
    global $wpdb;
    $wpdb->insert($source['source_table'], $row);
    $result = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $source['source_table'] . ' WHERE id=%d', $row['id']));
    if ($result === null) { throw new RuntimeException('fixture_insert_failed'); }
    return $result;
}
function et_summary(Engagement_Test_Config $config, string $date, int $pages, int $clicks, int $cta_sessions = -1): void
{
    global $wpdb;
    foreach (['main', 'tkzone'] as $mode) {
        $row = ['metric_date' => $date, 'dimension_hash' => hash('sha256', $mode . $date),
            'created_at' => '2026-10-12 12:00:00', 'updated_at' => '2026-10-12 12:00:00',
            'page_loaded_sessions' => $pages, 'cta1_sessions' => $cta_sessions < 0 ? $pages : $cta_sessions,
            'cta1_click_events' => $clicks];
        if ($mode === 'tkzone') { $row['pid_set_hash'] = $config->get_landing_funnel_tkzone_summary_pid_set_hash(); }
        if (!$wpdb->insert('t72_kiwi_landing_funnel_daily_' . ($mode === 'main' ? '' : 'tkzone_') . 'summary', $row)) {
            throw new RuntimeException('fixture_summary_insert_failed');
        }
    }
}
function et_archive_sessions(array $fixture, array $rows): string
{
    global $wpdb;
    $source = $fixture['registry']->get('landing_page_sessions');
    foreach ($rows as $row) { et_full_row($source, $row); }
    $path = $fixture['archive']->resolve_archive_db_path();
    $result = $fixture['archive']->archive_primary_key_chunk($source, '2026-09-28 00:00:00', 'fixture-sessions-' . bin2hex(random_bytes(5)), 0, max(array_column($rows, 'id')), 500, 60, $path);
    if (empty($result['success'])) { throw new RuntimeException('fixture_session_archive_failed'); }
    $wpdb->pdo->exec('DELETE FROM ' . $source['source_table']);
    return $path;
}
function et_finish(array $fixture, int $calls = 200): array
{
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    for ($i = 0; $i < $calls; $i++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        if ($open === null) {
            global $wpdb;
            return $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
        }
    }
    throw new RuntimeException('fixture_worker_did_not_finish');
}
function et_state(array $run): array { return json_decode($run['gate_results_json'], true, 512, JSON_THROW_ON_ERROR); }

function et_tk_zero_day_scenario(string $step): void
{
    global $wpdb;
    $date = '2026-08-31';
    $config = new Engagement_Test_Config();
    if (in_array($step, ['resume', 'inventory', 'pid_change', 'late_session', 'late_sale', 'archive_append', 'archive_transfer', 'archive_growth', 'source_appears'], true)) { $config->row_limit = 1; }
    if (in_array($step, ['archive_pid_case', 'live_pid_case', 'sale_pid_case'], true)) { $config->pids = ['AbC']; }
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($source, et_engagement(1, $date . ' 12:00:00'));
    $path = et_archive_sessions($fixture, [et_session(11, 1, $date . ' 12:00:00', ['pid' => '999'])]);
    et_summary($config, $date, 1, 2);
    $wpdb->pdo->exec('DELETE FROM t72_kiwi_landing_funnel_daily_tkzone_summary');
    if (in_array($step, ['archive_pid_case', 'live_pid_case'], true)) {
        et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00', ['pid' => 'aBc']));
        if ($step === 'archive_pid_case') {
            $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'zero-pid-case', 0, 12, 500, 60, $path);
            $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']);
        }
    }
    if ($step === 'sale_pid_case') {
        $wpdb->insert('t72_kiwi_sales', ['status' => 'completed', 'pid' => 'aBc', 'attribution_metric_date' => $date]);
    }
    if (in_array($step, ['other_source', 'source_appears'], true)) {
        $other_path = dirname($path) . '/kiwi_retention_archive_2027.sqlite';
        $other_row = et_full_row($source, et_engagement(2, '2026-05-01 12:00:00'));
        $fixture['archive']->archive_snapshot_batch($source, [$other_row], '2026-09-28 00:00:00', 'zero-other-source', $other_path);
        $wpdb->pdo->exec('DELETE FROM ' . $source['source_table'] . ' WHERE id=2');
    }
    if (in_array($step, ['live_session', 'archive_transfer'], true)) { et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00')); }
    if (in_array($step, ['archive_session', 'multi_archive'], true)) {
        et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00', ['pid' => $step === 'archive_session' ? '106' : '999']));
        $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'zero-second-generation', 0, 12, 500, 60,
            dirname($path) . '/kiwi_retention_archive_2027.sqlite');
        $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']);
    }
    if (in_array($step, ['sale', 'other_pid_sale', 'other_day'], true)) {
        $wpdb->insert('t72_kiwi_sales', ['status' => 'completed', 'pid' => $step === 'other_pid_sale' ? '999' : '106',
            'attribution_metric_date' => $step === 'other_day' ? '2026-09-01' : $date]);
    }
    if ($step === 'other_day') { et_full_row($sessions, et_session(12, 2, '2026-09-01 00:00:00')); }
    if ($step === 'main_missing') { $wpdb->pdo->exec('DELETE FROM t72_kiwi_landing_funnel_daily_summary'); }
    if ($step === 'live_error') { $wpdb->fail_zero_query_table = $sessions['source_table']; }
    if ($step === 'sale_error') { $wpdb->fail_zero_query_table = 't72_kiwi_sales'; }
    if ($step === 'sale_missing') { $wpdb->pdo->exec('DROP TABLE t72_kiwi_sales'); }
    if ($step === 'source_missing') {
        $sqlite = new PDO('sqlite:' . $path); $sqlite->exec('DROP TABLE ' . $sessions['source_table']); $sqlite = null;
        $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_summary SET page_loaded_sessions=0,cta1_sessions=0,cta1_click_events=0');
    }
    if ($step === 'index_missing') {
        $sqlite = new PDO('sqlite:' . $path); $sqlite->exec('DROP INDEX ' . $sessions['source_table'] . '_retention_pair'); $sqlite = null;
    }
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $changed = false; $proof_checkpoints = 0; $maximum_probe_budget = 0;
    for ($call = 0; $call < 150; $call++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
        $state = et_state($run);
        if (isset($state['day']['tk_zero'])) {
            $proof_checkpoints++;
            $maximum_probe_budget = max($maximum_probe_budget, (int) ($state['last_worker_rows'] ?? 0));
            if (!$changed && $step === 'source_appears' && $state['day']['tk_zero']['next_origin'] >= 2) {
                et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00'));
                $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'zero-source-appears', 0, 12, 500, 60, $other_path);
                $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']); $changed = true;
            }
            if (!$changed && in_array($step, ['archive_append', 'archive_transfer', 'archive_growth'], true)
                && $state['day']['tk_zero']['next_origin'] >= 1) {
                if ($step !== 'archive_transfer') { et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00', ['pid' => $step === 'archive_growth' ? '999' : '106'])); }
                $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'zero-archive-growth', 0, 12, 500, 60, $path);
                $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']); $changed = true;
            }
            if (!$changed && in_array($step, ['late_session', 'late_sale'], true)
                && $state['day']['tk_zero']['next_origin'] >= 1) {
                if ($step === 'late_session') { et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00')); }
                else { $wpdb->insert('t72_kiwi_sales', ['status' => 'completed', 'pid' => '106', 'attribution_metric_date' => $date]); }
                $changed = true;
            }
            if (!$changed && $step === 'pid_change') { $config->pids = ['107']; $changed = true; }
            if (!$changed && $step === 'inventory') {
                et_full_row($sessions, et_session(12, 2, $date . ' 15:00:00'));
                $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'zero-changed-inventory', 0, 12, 500, 60,
                    dirname($path) . '/kiwi_retention_archive_2027.sqlite');
                $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']); $changed = true;
            }
        }
        if ($run['finished_at'] !== null) { break; }
    }
    $passes = in_array($step, ['empty', 'resume', 'multi_archive', 'other_day', 'other_pid_sale', 'archive_growth', 'other_source'], true);
    et_check(($passes ? $run['status'] === 'completed' && $run['gate_status'] === 'passed'
            : in_array($run['status'], ['skipped', 'failed'], true) && $run['gate_status'] !== 'passed'),
        'TK zero-day complete-source decision: ' . $step);
    et_check((int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
        'TK zero-day Dry-run preserves original rows: ' . $step);
    if ($passes) {
        $tk = $state['daily_results'][$date]['modes']['tkzone'];
        et_check($tk['coverage_present'] === false && $tk['empty_day_proof']['verified'] === true
            && count($tk['empty_day_proof']['checked_origins']) === (in_array($step, ['multi_archive', 'other_source'], true) ? 4 : 3),
            'TK zero-day audit retains absent summary and every independently checked origin: ' . $step);
    }
    if ($step === 'resume') {
        et_check($proof_checkpoints >= 1 && $maximum_probe_budget <= 1 && (int) $run['worker_runs'] < 150,
            'TK zero-day proof resumes across one-probe worker budgets');
    }
    if ($step === 'archive_growth') {
        et_check($changed && $state['daily_results'][$date]['modes']['tkzone']['empty_day_proof']['restarts'] === 1,
            'Unrelated immutable Session growth restarts the saved absence proof once and then completes');
    }
    if ($step === 'source_appears') {
        et_check($changed && $state['daily_results'][$date]['modes']['tkzone']['empty_day_proof']['restarts'] === 1,
            'First Session publication into a previously other-source-only generation invalidates absence');
    }
    if (in_array($step, ['inventory', 'pid_change'], true)) {
        et_check($changed && $run['status'] === 'failed' && $run['error_code'] === ($step === 'inventory' ? 'archive_inventory_changed' : 'engagement_pid_policy_changed'),
            'TK zero-day checkpoint cannot outlive its inventory or PID policy: ' . $step);
    }
    $wpdb->fail_zero_query_table = '';
}

function et_tk_zero_day_scenarios(): void
{
    foreach (['empty', 'resume', 'multi_archive', 'live_session', 'archive_session', 'sale', 'other_day',
        'other_pid_sale', 'main_missing', 'live_error', 'sale_error', 'sale_missing', 'source_missing',
        'index_missing', 'inventory', 'pid_change', 'late_session', 'late_sale', 'archive_append', 'archive_transfer', 'archive_growth',
        'archive_pid_case', 'live_pid_case', 'sale_pid_case', 'other_source', 'source_appears'] as $step) { et_tk_zero_day_scenario($step); }
    foreach (['page_loaded_sessions', 'cta1_sessions', 'cta1_click_events', 'cta2_sessions', 'cta2_click_events', 'cta3_sessions', 'cta3_click_events'] as $metric) {
        et_check(!Kiwi_Retention_Engagement_Worker::compare_day([$metric => 1], [], false, true)['ok']
            && !Kiwi_Retention_Engagement_Worker::compare_day([], [$metric => 1], false, true)['ok'],
            'TK zero-day proof cannot bypass a nonzero raw or summary metric: ' . $metric);
    }
}

function et_fields(array $row, array $expected, string $label): void
{
    foreach ($expected as $field => $value) {
        et_check(array_key_exists($field, $row)
            && ($value === null ? $row[$field] === null : (string) $row[$field] === (string) $value),
            $label . ': ' . $field);
    }
}

function et_writer_field_scenario(): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config());
    $table = $fixture['registry']->get('landing_session_engagements')['source_table'];
    $writer = new Kiwi_Landing_Session_Engagement_Repository(new Engagement_Test_Evaluator([
        'is_soft_flag' => 1, 'soft_flag_reason' => 'test-rule', 'soft_flag_rule_key' => 'rule-1',
    ]));
    $context = ['landing_key' => 'writer-landing', 'session_token' => 'page-first',
        'provider_key' => 'dimoco', 'service_key' => 'service-one', 'flow_key' => 'click',
        'pid' => '106', 'click_id' => 'click-123', 'tksource' => 'source-a', 'tkzone' => 'zone-a',
        'ua_ch_supported' => 1, 'ua_ch_mobile' => 1, 'ua_ch_platform' => 'Android',
        'ua_ch_platform_version' => '14', 'ua_ch_model' => 'Test Phone',
        'ua_ch_brands' => 'Brand A', 'ua_ch_full_version_list' => 'Brand A 14',
        'user_agent' => 'Fixture Browser'];
    $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
    $first = $writer->upsert_event($context, 'page_loaded', '2026-07-06 10:00:00');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id=%d', $first['id']));
    et_fields($row, [
        'created_at' => '2026-10-12 12:00:00', 'updated_at' => '2026-10-12 12:00:00',
        'last_event_at' => '2026-07-06 10:00:00', 'landing_key' => 'writer-landing',
        'session_token' => 'page-first', 'page_loaded_at' => '2026-07-06 10:00:00',
        'first_cta_click_at' => null, 'last_cta_click_at' => null, 'cta_click_count' => 0,
        'first_cta1_click_at' => null, 'last_cta1_click_at' => null, 'cta1_click_count' => 0,
        'first_cta2_click_at' => null, 'last_cta2_click_at' => null, 'cta2_click_count' => 0,
        'first_cta3_click_at' => null, 'last_cta3_click_at' => null, 'cta3_click_count' => 0,
        'provider_key' => 'dimoco', 'service_key' => 'service-one', 'flow_key' => 'click',
        'pid' => '106', 'click_id' => 'click-123', 'tksource' => 'source-a', 'tkzone' => 'zone-a',
        'ua_ch_supported' => 1, 'ua_ch_mobile' => 1, 'ua_ch_platform' => 'Android',
        'ua_ch_platform_version' => '14', 'ua_ch_model' => 'Test Phone',
        'ua_ch_brands' => 'Brand A', 'ua_ch_full_version_list' => 'Brand A 14',
        'user_agent' => 'Fixture Browser', 'is_soft_flag' => 1,
        'soft_flag_reason' => 'test-rule', 'soft_flag_rule_key' => 'rule-1',
        'soft_flag_evaluated_at' => '2026-10-12 12:00:00',
    ], 'First real Page Load stores its complete contract');

    $GLOBALS['engagement_test_now'] = '2026-10-12 13:00:00';
    $writer->upsert_event(array_merge($context, ['service_key' => 'replacement',
        'ua_ch_supported' => 0, 'ua_ch_mobile' => 0, 'user_agent' => 'Replacement Browser']),
        'page_loaded', '2026-07-06 11:00:00');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id=%d', $first['id']));
    et_fields($row, ['created_at' => '2026-10-12 12:00:00', 'updated_at' => '2026-10-12 13:00:00',
        'last_event_at' => '2026-07-06 11:00:00', 'page_loaded_at' => '2026-07-06 10:00:00',
        'service_key' => 'service-one', 'ua_ch_supported' => 1, 'ua_ch_mobile' => 1,
        'user_agent' => 'Fixture Browser', 'cta_click_count' => 0],
        'Repeated Page Load retains first and non-empty context');

    $GLOBALS['engagement_test_now'] = '2026-10-12 14:00:00';
    $writer->upsert_event($context + ['cta_step' => 'cta1'], 'cta_click', '2026-07-06 12:00:00');
    $writer->upsert_event($context + ['cta_step' => 'cta1'], 'cta_click', '2026-07-06 12:05:00');
    $writer->upsert_event($context + ['cta_step' => 'cta2'], 'cta_click', '2026-07-06 12:10:00');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id=%d', $first['id']));
    et_fields($row, ['updated_at' => '2026-10-12 14:00:00',
        'last_event_at' => '2026-07-06 12:10:00', 'page_loaded_at' => '2026-07-06 10:00:00',
        'first_cta_click_at' => '2026-07-06 12:00:00', 'last_cta_click_at' => '2026-07-06 12:10:00',
        'cta_click_count' => 3, 'first_cta1_click_at' => '2026-07-06 12:00:00',
        'last_cta1_click_at' => '2026-07-06 12:05:00', 'cta1_click_count' => 2,
        'first_cta2_click_at' => '2026-07-06 12:10:00',
        'last_cta2_click_at' => '2026-07-06 12:10:00', 'cta2_click_count' => 1,
        'first_cta3_click_at' => null, 'cta3_click_count' => 0],
        'Repeated CTA writes first, last and step counters');

    $GLOBALS['engagement_test_now'] = '2026-10-12 15:00:00';
    $cta_first = $writer->upsert_event(array_merge($context, ['session_token' => 'cta-first',
        'cta_step' => 'cta3']), 'cta_click', '2026-07-06 15:05:00');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id=%d', $cta_first['id']));
    et_fields($row, ['created_at' => '2026-10-12 15:00:00', 'updated_at' => '2026-10-12 15:00:00',
        'last_event_at' => '2026-07-06 15:05:00', 'page_loaded_at' => null,
        'first_cta_click_at' => '2026-07-06 15:05:00', 'last_cta_click_at' => '2026-07-06 15:05:00',
        'cta_click_count' => 1, 'cta1_click_count' => 0, 'cta2_click_count' => 0,
        'first_cta3_click_at' => '2026-07-06 15:05:00',
        'last_cta3_click_at' => '2026-07-06 15:05:00', 'cta3_click_count' => 1,
        'user_agent' => 'Fixture Browser', 'is_soft_flag' => 1,
        'soft_flag_evaluated_at' => '2026-10-12 15:00:00'],
        'Real CTA-first creates its own complete row');

    $wpdb->pdo->exec('DELETE FROM ' . $table . ' WHERE id=' . (int) $first['id']);
    $GLOBALS['engagement_test_now'] = '2026-10-12 16:00:00';
    $recreated = $writer->upsert_event(['landing_key' => 'writer-landing', 'session_token' => 'page-first'],
        'page_loaded', '2026-07-06 16:05:00');
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . $table . ' WHERE id=%d', $recreated['id']));
    et_check((int) $recreated['id'] !== (int) $first['id'], 'Cleanup recreation obtains a new row identity');
    et_fields($row, ['created_at' => '2026-10-12 16:00:00', 'updated_at' => '2026-10-12 16:00:00',
        'last_event_at' => '2026-07-06 16:05:00', 'page_loaded_at' => '2026-07-06 16:05:00',
        'first_cta_click_at' => null, 'cta_click_count' => 0, 'cta1_click_count' => 0,
        'provider_key' => '', 'service_key' => '', 'user_agent' => '',
        'ua_ch_brands' => '', 'ua_ch_full_version_list' => '', 'is_soft_flag' => 1,
        'soft_flag_evaluated_at' => '2026-10-12 16:00:00'],
        'Page Load after cleanup starts with fresh field values');
    $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
}

function et_process_resume_scenario(string $database, string $boundary): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    if ($boundary === 'receipt') {
        $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_receipt_commit'); };
    } else {
        $wpdb->fail_after_reads = true;
    }
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $fixture['worker']->run_worker('landing_session_engagements');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    $state = et_state($open);
    if ($boundary === 'receipt') {
        $sqlite = new PDO('sqlite:' . $open['archive_db_path']);
        $receipt_count = (int) $sqlite->query('SELECT COUNT(*) FROM archive_batch_rows')->fetchColumn();
        $sqlite = null;
        et_check($open['status'] === 'partial' && $state['phase'] === 'archive'
            && $receipt_count === 1 && isset($state['pending_batch']['receipt_ids'])
            && (int) $open['deleted_rows'] === 0
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
            'Receipt is durable while MySQL row and delete cursor remain untouched before restart');
        $fixture['archive']->after_commit = null;
    } else {
        et_check($open['status'] === 'partial' && $state['phase'] === 'archive'
            && (int) $open['deleted_rows'] === 1 && (int) $open['delete_last_primary_key'] === 1
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 0,
            'Committed MySQL delete and audit cursor survive interrupted after-count with the prior saved phase');
        $wpdb->fail_after_reads = false;
    }
    et_resume_in_new_process($database, $config->root);
    $run = $fixture['repo']->find_run_by_id((int) $open['id']);
    et_check($run['status'] === 'completed' && $run['finished_at'] !== null
        && (int) $run['archived_rows'] === 1 && (int) $run['deleted_rows'] === 1
        && (int) $run['delete_last_primary_key'] === 1
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 0,
        'New-process ' . $boundary . ' resume finishes once without recounting or cursor loss');
}

function et_mid_day_lookup_scenario(): void
{
    $config = new Engagement_Test_Config(); $config->row_limit = 1;
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($source, et_engagement(1));
    et_full_row($sessions, et_session(11, 1));
    et_full_row($sessions, et_session(12, 1));
    et_summary($config, '2026-07-06', 1, 2);
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $paused = null;
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $paused = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        $state = et_state($paused);
        if (($state['day']['lookup']['id'] ?? 0) === 11) { break; }
    }
    et_check($state['phase'] === 'coverage' && $state['day']['stage'] === 'raw'
        && $state['day']['lookup']['id'] === 11 && $state['day']['lookup']['main']
        && $state['last_worker_rows'] <= 1,
        'One-row budget persists a mid-day Session lookup and first matching cursor');
    $signature = $state['day']['lookup']['signature'];
    $fixture['worker'] = new Engagement_Test_Worker($config, $fixture['registry'], $fixture['repo'],
        $fixture['archive'], $fixture['events'], $fixture['lock'], $fixture['gate']);
    $fixture['worker']->run_worker('landing_session_engagements');
    $continued = et_state($fixture['repo']->find_open_run_for_source('landing_session_engagements'));
    et_check(($continued['day']['lookup']['id'] ?? 0) === 12
        && $continued['day']['lookup']['signature'] === $signature
        && $continued['last_worker_rows'] <= 1,
        'Fresh worker continues the saved lookup cursor without spending a second row budget');
    $run = et_finish($fixture, 80);
    $modes = et_state($run)['daily_results']['2026-07-06']['modes'];
    et_check($run['status'] === 'completed' && $run['gate_status'] === 'passed'
        && $modes['main']['metrics']['page_loaded_sessions']['raw'] === 1
        && $modes['tkzone']['metrics']['cta1_click_events']['raw'] === 2,
        'Mid-day continuation counts the engagement pair once after both matching Sessions');
}

function et_live_corrupt_receipt_scenario(): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    $live = et_full_row($source, et_engagement(1));
    $path = $fixture['archive']->resolve_archive_db_path();
    $fixture['archive']->archive_snapshot_batch($source, [$live], '2026-09-28 00:00:00', 'live-bad-receipt', $path);
    et_archive_sessions($fixture, [et_session(11, 1)]);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $sqlite = new PDO('sqlite:' . $path);
    $sqlite->exec("DELETE FROM archive_batch_rows WHERE archive_batch_id='live-bad-receipt' AND source_pk=1");
    $sqlite = null;
    $run = et_finish($fixture);
    et_check($run['status'] === 'failed' && $run['error_code'] === 'archive_reader_receipt_missing'
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
        'Live Engagement does not hide a corrupt current archive receipt');
}

function et_error_outcome_scenarios(): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $run = et_finish($fixture);
    et_check($run['status'] === 'skipped' && $run['gate_status'] === 'failed'
        && $run['error_code'] === 'coverage_gate_failed' && $run['finished_at'] !== null
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
        'Business Main/TK coverage miss is terminal skipped without archive or delete');

    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    et_archive_sessions($fixture, [et_session(11, 1)]);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $wpdb->fail_summary_reads = true;
    $run = et_finish($fixture);
    $wpdb->fail_summary_reads = false;
    et_check($run['status'] === 'failed' && $run['worker_phase'] === 'failed'
        && $run['error_code'] === 'engagement_query_failed' && $run['finished_at'] !== null
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
        'Technical pre-gate query failure is terminal failed without archive or delete');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_archive'); };
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $result = $fixture['worker']->run_worker('landing_session_engagements');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    et_check($result['schedule_worker'] && $open['status'] === 'partial'
        && $open['finished_at'] === null && et_state($open)['phase'] === 'archive'
        && (int) $open['deleted_rows'] === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
        'Post-receipt archive interruption remains open partial for the same run');
    $fixture['archive']->after_commit = null;
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && $run['run_id'] === $open['run_id']
        && (int) $run['deleted_rows'] === 1,
        'Partial archive interruption recovers within the same audit run');

    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    $wpdb->pdo->exec('UPDATE t72_kiwi_retention_cleanup_runs SET status=\'blocked\', error_code=\'fixture_blocked\' WHERE id=' . (int) $open['id']);
    $before = $fixture['repo']->find_run_by_id((int) $open['id']);
    $result = $fixture['worker']->run_worker('landing_session_engagements');
    et_check($result['status'] === 'blocked' && $result['error_code'] === 'fixture_blocked'
        && $fixture['repo']->find_run_by_id((int) $open['id']) === $before,
        'Existing blocked run is returned unchanged rather than newly finalized or resumed');
}

function et_invalid_checkpoint_scenario(): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    $wpdb->pdo->exec('UPDATE t72_kiwi_retention_cleanup_runs SET gate_results_json='
        . $wpdb->pdo->quote('{') . ' WHERE id=' . (int) $open['id']);
    $before = $fixture['repo']->find_run_by_id((int) $open['id']);
    $errors = [];
    for ($attempt = 0; $attempt < 2; $attempt++) {
        try { $fixture['worker']->run_worker('landing_session_engagements'); }
        catch (RuntimeException $error) { $errors[] = $error->getMessage(); }
    }
    et_check($errors === ['engagement_checkpoint_invalid', 'engagement_checkpoint_invalid']
        && $fixture['repo']->find_run_by_id((int) $open['id']) === $before,
        'Invalid saved checkpoint currently escapes twice without a guaranteed status rewrite; finally frees the worker lock');
}

function et_safety_pause_scenarios(): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_receipt_commit'); };
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $fixture['worker']->run_worker('landing_session_engagements');
    $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    $path = $before['archive_db_path'];
    $sqlite = new PDO('sqlite:' . $path);
    $receipt_before = $sqlite->query('SELECT * FROM archive_batch_rows ORDER BY archive_batch_id, source_pk')->fetchAll(PDO::FETCH_ASSOC);
    $sqlite = null;
    et_check(count($receipt_before) === 1, 'Controlled gate test starts from one committed SQLite receipt');
    $fixture['archive']->after_commit = null;
    $injected = false;
    $fixture['archive']->after_receipt_readback = function (string $read_path) use ($path, &$injected) {
        if ($read_path !== $path || !Kiwi_Retention_Archive_Write_Block::persist($path . '.lock')) {
            throw new RuntimeException('fixture_corruption_gate_injection_failed');
        }
        $injected = true;
    };
    $fixture['worker']->run_worker('landing_session_engagements');
    $paused = $fixture['repo']->find_run_by_id((int) $before['id']);
    et_check($injected && $paused['status'] === 'partial'
        && $paused['error_code'] === 'engagement_corruption_gate_blocked'
        && (int) $paused['delete_last_primary_key'] === (int) $before['delete_last_primary_key']
        && (int) $paused['deleted_rows'] === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
        'Corruption gate injected after receipt readback prevents MySQL delete and cursor advance');
    et_check(Kiwi_Retention_Archive_Write_Block::clear($path . '.lock'),
        'Controlled local corruption marker clears for receipt retry');
    $run = et_finish($fixture);
    $sqlite = new PDO('sqlite:' . $path);
    $receipt_after = $sqlite->query('SELECT * FROM archive_batch_rows ORDER BY archive_batch_id, source_pk')->fetchAll(PDO::FETCH_ASSOC);
    $sqlite = null;
    et_check($run['status'] === 'completed' && (int) $run['archived_rows'] === 1
        && (int) $run['deleted_rows'] === 1 && (int) $run['delete_last_primary_key'] === 1
        && $receipt_after === $receipt_before,
        'Original committed receipt resumes after the controlled gate clears');

    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->row_limit = 1;
    $fixture = et_fixture($config);
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['worker']->run_source('landing_session_engagements', 'manual');
    $path = $fixture['archive']->resolve_archive_db_path();
    $held = $fixture['lock']->acquire_for_archive($path);
    et_check(!empty($held['success']) && !empty($held['acquired']), 'Fixture holds the actual generation lock');
    try {
        $result = [];
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $result = $fixture['worker']->run_worker('landing_session_engagements');
            if (($result['error_code'] ?? '') === 'archive_lock_active') { break; }
        }
        $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        et_check(($result['error_code'] ?? '') === 'archive_lock_active' && $before['finished_at'] === null
            && (int) $before['deleted_rows'] === 0
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
            'Unavailable generation lock pauses archive work without deleting the MySQL row');
        $result = $fixture['worker']->run_worker('landing_session_engagements');
        et_check(($result['error_code'] ?? '') === 'archive_lock_active'
            && $fixture['repo']->find_run_by_id((int) $before['id']) === $before,
            'Repeated lock deferral does not overwrite the stored audit checkpoint');
    } finally { $fixture['lock']->release($held['handle'] ?? null); }
    $run = et_finish($fixture, 80);
    et_check($run['status'] === 'completed' && (int) $run['deleted_rows'] === 1,
        'Worker continues after generation lock release');
    $free = $fixture['lock']->acquire_for_archive($path);
    et_check(!empty($free['success']) && !empty($free['acquired']),
        'Generation lock is released after worker completion');
    $fixture['lock']->release($free['handle'] ?? null);
}

function et_recovery_scenarios(PDO $other): void
{
    global $wpdb;
    foreach (['same', 'year', 'part'] as $generation) {
        $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
        $config = new Engagement_Test_Config(); $config->dry_run = false;
        $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
        et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['user_agent' => 'Before']));
        $fixture['archive']->after_commit = function () use ($other, $source) {
            $other->exec('UPDATE ' . $source['source_table'] . " SET user_agent='After' WHERE id=1");
        };
        $first = et_finish($fixture); $fixture['archive']->after_commit = null;
        $old_path = $first['archive_db_path']; $old_hash = hash_file('sha256', $old_path);
        $expected = $wpdb->get_row('SELECT * FROM ' . $source['source_table'] . ' WHERE id=1');
        if ($generation === 'year') { $GLOBALS['engagement_test_now'] = '2027-01-12 12:00:00'; }
        if ($generation === 'part') {
            copy($old_path, dirname($old_path) . '/kiwi_retention_archive_2026_part_2.sqlite');
        }
        $second = et_finish($fixture);
        $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
        $copies = $reader->copies($source, 1);
        $chosen = $copies[array_key_last($copies)]; $reader->close();
        et_check((int) $first['deleted_rows'] === 0 && (int) $second['deleted_rows'] === 1
            && Kiwi_Retention_Archive_Reader::snapshot($source, $chosen) === Kiwi_Retention_Archive_Reader::snapshot($source, $expected),
            'Mutable renewal chooses a verified complete current snapshot across ' . $generation . ' generation');
        et_check(array_key_last($copies) === $second['archive_db_path'] && count($copies) === ($generation === 'same' ? 1 : 2),
            'Source-ID versions are ranked by actual archive year and numeric generation: ' . $generation);
        if ($generation !== 'same') {
            et_check(hash_file('sha256', $old_path) === $old_hash, 'Older engagement generation remains byte unchanged');
        }
    }
    $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    for ($i = 1; $i <= 4; $i++) { et_full_row($source, et_engagement($i, '2026-04-23 12:00:00')); }
    $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_commit'); };
    $fixture['worker']->run_source('landing_session_engagements'); $fixture['worker']->run_worker('landing_session_engagements');
    $fixture['archive']->after_commit = null; $config->row_limit = 1;
    for ($i = 0; $i < 4; $i++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        et_check((int) $open['deleted_rows'] === $i + 1 && et_state($open)['last_worker_rows'] <= 1,
            'Smaller resumed budget consumes committed receipt prefix exactly once');
    }
    $run = et_finish($fixture);
    et_check((int) $run['archived_rows'] === 4 && (int) $run['deleted_rows'] === 4,
        'Committed receipt page finishes without double-counting after budget reduction');

    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->row_limit = 1;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    foreach ([1, 2] as $i) { et_full_row($source, et_engagement($i, '2026-04-23 12:00:00')); }
    $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_commit'); };
    $fixture['worker']->run_source('landing_session_engagements');
    for ($i = 0; $i < 10; $i++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $run = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        if (isset(et_state($run)['pending_batch']['receipt_ids'])) { break; }
    }
    $fixture['archive']->after_commit = null; $after_a = null;
    $fixture['repo']->before_open_return = function () use ($fixture, &$after_a) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $after_a = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    };
    $fixture['worker']->run_worker('landing_session_engagements');
    $after_b = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    et_check((int) $after_a['deleted_rows'] === 1 && (int) $after_b['deleted_rows'] === 2
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 0,
        'Interleaved worker rereads durable progress rather than rewinding actual delete counts');
    et_check(!$fixture['repo']->update_run_checkpoint((int) $after_b['id'], ['deleted_rows' => 0], $after_a)
        && (int) $fixture['repo']->find_run_by_id((int) $after_b['id'])['deleted_rows'] === 2,
        'Atomic audit checkpoint rejects a stale write on the real MySQL connection');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () { global $wpdb; $wpdb->fail_after_reads = true; };
    $fixture['worker']->run_source('landing_session_engagements'); $fixture['worker']->run_worker('landing_session_engagements');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    et_check($open !== null && (int) $open['deleted_rows'] === 1 && $open['finished_at'] === null,
        'After-count query failure keeps committed deletion and an open recovery checkpoint');
    $wpdb->fail_after_reads = false; $fixture['archive']->after_commit = null;
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && (int) $run['deleted_rows'] === 1 && (int) $run['archived_rows'] === 1,
        'Final counting recovers without another archive or delete count');
}

function et_checkpoint_readback_scenario(PDO $other): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    for ($i = 1; $i <= 501; $i++) {
        et_full_row($source, et_engagement($i, '2026-07-06 12:00:00', ['updated_at' => '2026-10-01 12:00:00']));
    }
    $written_id = 0;
    $fixture['repo']->after_checkpoint_write = function ($id, $data) use ($other, &$written_id) {
        $written_id = $id; $state = $data['gate_results_json'];
        $state['candidate_cursor'] = 501; $state['counts']['rows_before'] = 501;
        $advance = $other->prepare('UPDATE t72_kiwi_retention_cleanup_runs SET worker_runs=worker_runs+1, gate_results_json=? WHERE id=?');
        $advance->execute([json_encode($state, JSON_THROW_ON_ERROR), $id]);
    };
    $fixture['worker']->run_source('landing_session_engagements'); $fixture['worker']->run_worker('landing_session_engagements');
    $run = $fixture['repo']->find_run_by_id($written_id);
    et_check((int) $run['worker_runs'] === 2 && et_state($run)['candidate_cursor'] === 501 && $run['finished_at'] === null,
        'Advancement between successful checkpoint write and readback is never adopted by stale local state');
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && et_state($run)['counts']['rows_before'] === 501,
        'Recovery continues from the other worker checkpoint without recounting preparation');
}

function et_pending_budget_scenario(): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    for ($i = 1; $i <= 4; $i++) { et_full_row($source, et_engagement($i, '2026-04-23 12:00:00')); }
    $fixture['archive']->before_commit = function () { throw new RuntimeException('controlled_before_commit'); };
    $fixture['worker']->run_source('landing_session_engagements'); $fixture['worker']->run_worker('landing_session_engagements');
    $fixture['archive']->before_commit = null; $config->row_limit = 1;
    for ($i = 1; $i <= 4; $i++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
        et_check((int) $run['deleted_rows'] === $i && (int) $run['archived_rows'] === $i
            && et_state($run)['last_worker_rows'] <= 1,
            'Smaller resumed budget consumes an uncommitted snapshot prefix exactly once');
    }
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && (int) $run['deleted_rows'] === 4,
        'Uncommitted snapshot page completes after bounded recovery without skipped source IDs');
}

function et_tiny_coverage_scenario(): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->row_limit = 1;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    et_archive_sessions($fixture, [et_session(11, 1), et_session(12, 1, '2026-07-06 12:00:00', ['pid' => '999'])]);
    et_summary($config, '2026-07-06', 1, 2);
    $fixture['worker']->run_source('landing_session_engagements');
    for ($i = 0; $i < 40; $i++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
        if (isset(et_state($run)['last_worker_rows'])) {
            et_check(et_state($run)['last_worker_rows'] <= 1, 'One-row budget bounds normal coverage continuation');
        }
        if ($run['finished_at'] !== null) { break; }
    }
    et_check($run['status'] === 'completed' && $run['gate_status'] === 'passed'
        && et_state($run)['daily_results']['2026-07-06']['modes']['tkzone']['metrics']['page_loaded_sessions']['raw'] === 1,
        'One-row budget completes a non-historical full-day Main and TK lookup without duplicate counting');
}

function et_receipt_payload_scenario(PDO $other, bool $same_batch = false): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['user_agent' => 'Original-receipt-payload']));
    $fixture['archive']->after_commit = function () { throw new RuntimeException('controlled_after_commit'); };
    $fixture['worker']->run_source('landing_session_engagements'); $fixture['worker']->run_worker('landing_session_engagements');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    $fixture['archive']->after_commit = null;
    $other->exec('UPDATE ' . $source['source_table'] . " SET user_agent='Changed-receipt-payload' WHERE id=1");
    $changed = $wpdb->get_row('SELECT * FROM ' . $source['source_table'] . ' WHERE id=1');
    $fixture['archive']->archive_snapshot_batch($source, [$changed], $open['cutoff_value'],
        $same_batch ? $open['archive_batch_id'] : 'fixture-newer-payload', $open['archive_db_path']);
    $fixture['worker']->run_worker('landing_session_engagements');
    $run = $fixture['repo']->find_run_by_id((int) $open['id']);
    et_check((int) $run['deleted_rows'] === 0 && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1
        && $run['error_code'] === ($same_batch ? 'engagement_snapshot_hash_mismatch' : 'archive_snapshot_receipt_invalid'),
        $same_batch ? 'Matching batch metadata never bypasses the byte-exact original pending snapshot hash'
            : 'A stale batch receipt never authorizes a different current payload even when archive and MySQL now agree');
}

function et_receipt_hash_scenario(PDO $other): void { et_receipt_payload_scenario($other, true); }

function et_audit_lookup_scenario(string $step): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['worker']->run_source('landing_session_engagements');
    $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    if ($step === 'open') { $wpdb->fail_open_audit_reads = 1; }
    elseif ($step === 'recheck') { $wpdb->fail_run_audit_reads = 2; }
    else {
        $fixture['archive']->after_commit = function () {
            global $wpdb; $wpdb->fail_after_reads = true; $wpdb->fail_run_audit_reads = 1;
        };
    }
    $result = null;
    try { $result = $fixture['worker']->run_worker('landing_session_engagements'); }
    catch (Throwable $error) { /* Assert below that the production worker contained the read failure. */ }
    et_check(is_array($result) && !$result['success'] && !empty($result['schedule_worker'])
        && !empty($result['reschedule_worker']) && $result['reschedule_delay_seconds'] === 60,
        'Transient ' . $step . ' audit lookup failure returns a scheduled retry rather than escaping');
    $wpdb->fail_open_audit_reads = 0; $wpdb->fail_run_audit_reads = 0; $wpdb->fail_after_reads = false;
    $fixture['archive']->after_commit = null;
    $persisted = $fixture['repo']->find_run_by_id((int) $before['id']);
    et_check($step === 'recovery' ? ((int) $persisted['deleted_rows'] === 1 && $persisted['finished_at'] === null)
        : $persisted === $before, 'Audit lookup outage retains the exact durable ' . $step . ' recovery state');
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && (int) $run['archived_rows'] === 1 && (int) $run['deleted_rows'] === 1,
        'Scheduled ' . $step . ' audit retry finishes the same run exactly once');
}

function et_scheduler_audit_scenario(string $step): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $before = null;
    if ($step === 'locked') {
        $fixture['repo']->before_open_return = function () use ($fixture, &$before) {
            global $wpdb;
            // The first scheduler read saw no run. A competing invocation
            // creates one before the original scheduler obtains its lock.
            $fixture['worker']->run_source('landing_session_engagements');
            $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
            $wpdb->fail_open_audit_reads = 1;
        };
    } else {
        $fixture['worker']->run_source('landing_session_engagements');
        $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        if ($step === 'open') { $wpdb->fail_open_audit_reads = 1; }
        else { $fixture['repo']->fail_stale_checks = 1; }
    }
    $result = null;
    try { $result = $fixture['worker']->run_source('landing_session_engagements'); }
    catch (Throwable $error) { /* The scheduler must contain the outage and return its retry result. */ }
    et_check(is_array($result) && !$result['success'] && !empty($result['schedule_worker'])
        && !empty($result['reschedule_worker']) && $result['reschedule_delay_seconds'] === 60,
        'Scheduler ' . $step . ' audit outage schedules the existing run rather than losing its worker event');
    $wpdb->fail_open_audit_reads = 0; $fixture['repo']->fail_stale_checks = 0;
    $persisted = $fixture['repo']->find_run_by_id((int) $before['id']);
    et_check($persisted === $before && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1,
        'Scheduler ' . $step . ' outage creates no competing audit and preserves the exact existing checkpoint');
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && $run['run_id'] === $before['run_id'] && (int) $run['deleted_rows'] === 1,
        'Scheduler ' . $step . ' recovery finishes the same existing run exactly once');
}

function et_dispatch_cron(): array
{
    $event = array_shift($GLOBALS['engagement_test_cron']);
    if ($event === null) { throw new RuntimeException('fixture_cron_event_missing'); }
    $action = $GLOBALS['engagement_test_actions'][$event['hook']] ?? null;
    if ($action === null) { throw new RuntimeException('fixture_cron_handler_missing'); }
    return call_user_func_array($action['callback'], array_slice($event['args'], 0, $action['accepted_args']));
}

function et_disabled_audit_scenario(string $step): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->enabled = $step === 'existing';
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $plugin = new Engagement_Test_Plugin($fixture['worker']); $plugin->register();
    if ($step === 'existing') {
        $plugin->start_source();
        $original = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        $config->enabled = false;
        $resumed = $plugin->start_source();
        $stored = $fixture['repo']->find_run_by_id((int) $original['id']);
        et_check($resumed['run_id'] === $original['run_id'] && (int) $stored['enabled'] === 1
            && $stored['finished_at'] === null && $stored['status'] === 'pending'
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1,
            'Disabling new starts never terminalizes or replaces an existing frozen active run');
        for ($i = 0; $i < 20 && $GLOBALS['engagement_test_cron']; $i++) { et_dispatch_cron(); }
        $stored = $fixture['repo']->find_run_by_id((int) $original['id']);
        et_check($stored['status'] === 'completed' && $stored['finished_at'] !== null
            && (int) $stored['deleted_rows'] === 1 && !$GLOBALS['engagement_test_cron'],
            'An existing active run completes under its frozen settings after new starts are disabled');
        return;
    }
    if ($step === 'insert') { $wpdb->fail_audit_inserts = 1; }
    else { $wpdb->fail_audit_once = true; }
    $result = $plugin->start_source();
    if ($step === 'insert') {
        et_check(!$result['success'] && !empty($result['retry_source'])
            && count($GLOBALS['engagement_test_cron']) === 1
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 0,
            'Failed disabled audit insertion preserves source retry without an unfinished audit');
        $result = et_dispatch_cron();
    }
    $stored = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
    et_check($result['success'] && $result['error_code'] === 'cleanup_disabled'
        && $stored['status'] === 'skipped' && $stored['gate_status'] === 'skipped'
        && $stored['worker_phase'] === 'cleanup_disabled' && $stored['error_code'] === 'cleanup_disabled'
        && $stored['finished_at'] !== null && !$GLOBALS['engagement_test_cron'],
        'Disabled audit is durably terminal without depending on a follow-up update: ' . $step);
    $wpdb->fail_audit_once = false;
    $now = $GLOBALS['engagement_test_now'];
    try {
        $GLOBALS['engagement_test_now'] = (new DateTimeImmutable($now))->modify('+31 minutes')->format('Y-m-d H:i:s');
        $stale = $fixture['repo']->mark_stale_unfinished_runs('landing_session_engagements', 30);
        $idle = $plugin->run_retention_cleanup_worker('landing_session_engagements');
        et_check($stale === [] && $idle['error_code'] === 'no_open_cleanup_run'
            && $fixture['repo']->find_run_by_id((int) $stored['id']) === $stored
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
            'Disabled audit never becomes a false timeout or successor worker and leaves source data intact: ' . $step);
    } finally { $GLOBALS['engagement_test_now'] = $now; }
}

function et_source_retry_scenario(string $step): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $plugin = new Engagement_Test_Plugin($fixture['worker']); $plugin->register();
    if ($step === 'invalid') {
        $result = $plugin->run_retention_cleanup_worker('landing_session_engagements',
            ['retry_source' => 'true', 'triggered_by' => 'manual']);
        et_check($result['error_code'] === 'no_open_cleanup_run' && !$GLOBALS['engagement_test_cron']
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 0,
            'A malformed retry context never creates a source run');
        return;
    }
    if ($step === 'terminal') {
        $completed = et_finish($fixture);
        $result = $plugin->run_retention_cleanup_worker('landing_session_engagements');
        et_check($result['error_code'] === 'no_open_cleanup_run' && !$GLOBALS['engagement_test_cron']
            && $fixture['repo']->find_run_by_id((int) $completed['id']) === $completed
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1,
            'An ordinary worker after completion never starts another cleanup run');
        return;
    }
    $existing = null;
    if (in_array($step, ['existing', 'existing_disabled'], true)) {
        $fixture['worker']->run_source('landing_session_engagements');
        $existing = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    }
    if ($step === 'stale') { $fixture['repo']->fail_stale_checks = 1; }
    else { $wpdb->fail_open_audit_reads = 1; }
    if ($step === 'queued') {
        wp_schedule_single_event(time(), 'kiwi_retention_cleanup_worker', ['landing_session_engagements']);
    }
    $result = $plugin->start_source();
    et_check(!$result['success'] && count($GLOBALS['engagement_test_cron']) === ($step === 'queued' ? 2 : 1),
        'Audit outage preserves exactly one distinct deferred source attempt: ' . $step);
    if ($step === 'repeat') {
        $wpdb->fail_open_audit_reads = 1; et_dispatch_cron();
        et_check(count($GLOBALS['engagement_test_cron']) === 1
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 0,
            'Repeated source outage preserves one pending start intent without creating an audit');
    }
    if (in_array($step, ['disabled', 'existing_disabled'], true)) { $config->enabled = false; }
    $wpdb->fail_open_audit_reads = 0; $fixture['repo']->fail_stale_checks = 0;
    if ($step === 'queued') {
        $ordinary = et_dispatch_cron();
        et_check($ordinary['error_code'] === 'no_open_cleanup_run' && count($GLOBALS['engagement_test_cron']) === 1,
            'An already queued ordinary worker cannot consume or discard the distinct source retry');
    }
    et_dispatch_cron();
    $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
    et_check(is_array($run) && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1
        && ($existing === null ? $run['triggered_by'] === 'manual' : $run['run_id'] === $existing['run_id']),
        'Source retry creates or resumes exactly one requested run with its original trigger: ' . $step);
    for ($i = 0; $i < 20 && $GLOBALS['engagement_test_cron']; $i++) { et_dispatch_cron(); }
    $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
    et_check($run['status'] === ($step === 'disabled' ? 'skipped' : 'completed')
        && (int) $run['deleted_rows'] === ($step === 'disabled' ? 0 : 1) && !$GLOBALS['engagement_test_cron'],
        'Source retry honors new-start enablement or the existing frozen scope without a retry loop: ' . $step);
}

function et_source_creation_scenario(string $step, PDO $other): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $plugin = new Engagement_Test_Plugin($fixture['worker']); $plugin->register();
    $competing = null;
    if ($step === 'target') { $wpdb->fail_target_reads = 1; }
    elseif ($step === 'insert') { $wpdb->fail_audit_inserts = 1; }
    elseif ($step === 'lock_error') { $wpdb->fail_creation_locks = 1; }
    elseif ($step === 'lease') {
        $fixture['repo']->before_create = function (string $lock) {
            global $wpdb;
            if ($lock !== '') { $statement = $wpdb->pdo->prepare('SELECT RELEASE_LOCK(?)'); $statement->execute([$lock]); }
            $wpdb->insert_id = 123; // A zero-row guarded INSERT must not reuse this value.
        };
    } else {
        $fixture['repo']->before_create = function () use ($fixture, $plugin, $other, &$competing) {
            global $wpdb;
            $primary = $wpdb; $transients = $GLOBALS['engagement_test_transients'];
            // Reproduce two requests that both missed the advisory transient
            // before either published it, using distinct MySQL connections.
            $GLOBALS['engagement_test_transients'] = [];
            $wpdb = new Engagement_Test_Wpdb($other);
            try { $competing = $plugin->start_source(); }
            finally { $wpdb = $primary; $GLOBALS['engagement_test_transients'] = $transients; }
        };
    }
    $result = null;
    try { $result = $plugin->start_source(); }
    catch (Throwable $error) { /* The assertion requires a contained, scheduled failure. */ }
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs');
    if ($step === 'parallel') {
        et_check($count === 1 && is_array($competing) && !empty($competing['retry_source']),
            'Concurrent source starts on separate connections create one audit despite a transient race');
    } else {
        et_check(is_array($result) && !$result['success'] && !empty($result['retry_source'])
            && count($GLOBALS['engagement_test_cron']) === 1 && $count === 0,
            'Source ' . $step . ' failure queues its original start without creating an audit');
    }
    for ($i = 0; $i < 20 && $GLOBALS['engagement_test_cron']; $i++) { et_dispatch_cron(); }
    $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
    et_check(is_array($run) && $run['status'] === 'completed' && $run['triggered_by'] === 'manual'
        && (int) $run['deleted_rows'] === 1 && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1,
        'Source ' . $step . ' retry recovers exactly one requested run');
}

function et_transient_start_scenario(string $step, PDO $other): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $plugin = new Engagement_Test_Plugin($fixture['worker']); $plugin->register();
    if ($step === 'existing') {
        $fixture['worker']->run_source('landing_session_engagements', 'wp_cli');
        $before = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
        $fixture['worker']->source_transient(true);
        $result = $plugin->start_source();
        et_check($result['run_id'] === $before['run_id'] && empty($result['retry_source'])
            && count($GLOBALS['engagement_test_cron']) === 1
            && $GLOBALS['engagement_test_cron'][0]['args'] === ['landing_session_engagements'],
            'An existing durable run bypasses the advisory transient and queues an ordinary worker');
        $fixture['worker']->source_transient(false);
    } elseif ($step === 'concurrent') {
        $competing = null;
        $fixture['repo']->before_create = function () use ($plugin, $other, &$competing) {
            global $wpdb;
            $primary = $wpdb; $transients = $GLOBALS['engagement_test_transients'];
            $wpdb = new Engagement_Test_Wpdb($other);
            try { $competing = $plugin->start_source(); }
            finally { $wpdb = $primary; }
            et_check($transients === $GLOBALS['engagement_test_transients'],
                'A concurrent blocked start neither clears nor replaces its owner transient');
        };
        $plugin->start_source();
        et_check(is_array($competing) && !empty($competing['retry_source'])
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1,
            'A concurrent start retains its intent while the first start creates exactly one run');
    } else {
        // Simulate a terminated creator: its connection-owned lock is gone,
        // but the existing source transient has not yet expired.
        $fixture['worker']->source_transient(true);
        $transients = $GLOBALS['engagement_test_transients'];
        $result = $plugin->start_source();
        et_check(!$result['success'] && !empty($result['retry_source'])
            && count($GLOBALS['engagement_test_cron']) === 1
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 0,
            'An orphan source transient preserves the requested start as a queued retry');
        $retry = et_dispatch_cron();
        et_check(!empty($retry['retry_source']) && count($GLOBALS['engagement_test_cron']) === 1
            && $transients === $GLOBALS['engagement_test_transients']
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 0,
            'Repeated advisory blocking preserves one original start without extending the transient');
        $fixture['worker']->source_transient(false); // Controlled transient expiry.
    }
    for ($i = 0; $i < 20 && $GLOBALS['engagement_test_cron']; $i++) { et_dispatch_cron(); }
    $run = $wpdb->get_row('SELECT * FROM t72_kiwi_retention_cleanup_runs ORDER BY id DESC LIMIT 1');
    et_check(is_array($run) && $run['status'] === 'completed' && $run['triggered_by'] === ($step === 'existing' ? 'wp_cli' : 'manual')
        && (int) $run['deleted_rows'] === 1 && (int) $wpdb->get_var('SELECT COUNT(*) FROM t72_kiwi_retention_cleanup_runs') === 1
        && !$GLOBALS['engagement_test_cron'],
        'Advisory transient ' . $step . ' path finishes the same requested run once');
}

function et_live_session_copy_scenario(string $step, PDO $other): void
{
    global $wpdb;
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($source, et_engagement(1));
    et_archive_sessions($fixture, [et_session(11, 1, '2026-07-06 12:00:00', ['user_agent' => 'Receipt-UA'])]);
    $sqlite = new PDO('sqlite:' . $fixture['archive']->resolve_archive_db_path());
    $archived = $sqlite->query('SELECT * FROM ' . $sessions['source_table'] . ' WHERE _source_pk=11')->fetch(PDO::FETCH_ASSOC);
    $sqlite = null;
    $live = Kiwi_Retention_Archive_Reader::snapshot($sessions, $archived);
    if ($step === 'conflict') { $live['user_agent'] = 'receipt-ua'; }
    if (!$wpdb->insert($sessions['source_table'], $live)) { throw new RuntimeException('fixture_session_restore_failed'); }
    et_summary($config, '2026-07-06', 1, 2);
    $removed = false;
    $after = function ($id, array $data) use ($fixture, $sessions, $other, &$removed, &$after): void {
        $state = $data['gate_results_json'] ?? [];
        if (($state['phase'] ?? '') === 'archive' && !empty($data['archive_db_path'])) {
            // A Session cleanup finishes after the complete-day evidence was
            // persisted but before Engagement archive/delete starts.
            $other->exec('DELETE FROM ' . $sessions['source_table'] . ' WHERE id=11');
            $removed = true;
        } else { $fixture['repo']->after_checkpoint_write = $after; }
    };
    $fixture['repo']->after_checkpoint_write = $after;
    $run = et_finish($fixture);
    if ($step === 'conflict') {
        et_check($run['status'] === 'failed' && $run['error_code'] === 'archive_reader_snapshot_conflict'
            && !$removed && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0
            && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1,
            'A live Session differing only outside counting fields blocks before coverage can authorize later delete'
                . ' (observed status=' . $run['status'] . ', deleted=' . (int) $run['deleted_rows'] . ')');
    } else {
        et_check($removed && $run['status'] === 'completed' && $run['gate_status'] === 'passed'
            && (int) $run['archived_rows'] === 1 && (int) $run['deleted_rows'] === 1,
            'A byte-matching live/archive Session counts once and permits guarded delete after the live Session is removed');
        $daily = et_state($run)['daily_results']['2026-07-06']['modes'];
        et_check($daily['main']['metrics']['page_loaded_sessions']['raw'] === 1
            && $daily['tkzone']['metrics']['page_loaded_sessions']['raw'] === 1,
            'Matching live/archive Session duplication preserves separate Main and TK pair counts');
    }
}

function et_mutable_receipt_scenario(string $step): void
{
    global $wpdb;
    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    $full = et_full_row($source, et_engagement(1)); $path = $fixture['archive']->resolve_archive_db_path();
    $first = $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'mutable-original', $path);
    $sqlite = new PDO('sqlite:' . $path);
    $original_row = $sqlite->query('SELECT * FROM ' . $source['source_table'])->fetch(PDO::FETCH_ASSOC);
    $original_receipt = $sqlite->query("SELECT * FROM archive_batch_rows WHERE archive_batch_id='mutable-original'")->fetchAll(PDO::FETCH_ASSOC);
    $original_batch = $sqlite->query("SELECT * FROM archive_batches WHERE archive_batch_id='mutable-original'")->fetch(PDO::FETCH_ASSOC);
    $schema = $sqlite->query("SELECT sql FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $full['cta1_click_count'] = 7; $full['user_agent'] = 'Renewed-Bytes';
    $before = $GLOBALS['engagement_test_now'];
    $GLOBALS['engagement_test_now'] = '2026-10-13 12:00:00';
    try { $renewed = $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'mutable-renewed', $path); }
    finally { $GLOBALS['engagement_test_now'] = $before; }
    if ($step === 'metadata') {
        $row = $sqlite->query('SELECT * FROM ' . $source['source_table'])->fetch(PDO::FETCH_ASSOC);
        et_check($row['_archive_batch_id'] === 'mutable-renewed' && $row['_archived_at'] === $original_row['_archived_at']
            && Kiwi_Retention_Archive_Reader::snapshot($source, $row) === Kiwi_Retention_Archive_Reader::snapshot($source, $full),
            'Renewed payload binds its current receipt and keeps its first archive time');
        et_check($original_receipt === $sqlite->query("SELECT * FROM archive_batch_rows WHERE archive_batch_id='mutable-original'")->fetchAll(PDO::FETCH_ASSOC)
            && $original_batch === $sqlite->query("SELECT * FROM archive_batches WHERE archive_batch_id='mutable-original'")->fetch(PDO::FETCH_ASSOC)
            && $schema === $sqlite->query("SELECT sql FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN),
            'Renewal preserves old receipt history, batch metadata and table columns');
        $retried = $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'mutable-renewed', $path);
        et_check($first['archive_inserted_count'] === 1 && $first['archive_duplicate_count'] === 0
            && $renewed['archive_inserted_count'] === 0 && $renewed['archive_duplicate_count'] === 1
            && $retried['archive_inserted_count'] === 0 && $retried['archive_duplicate_count'] === 1,
            'Mutable insert versus renewal counters remain stable on receipt retry');
        $batch = $sqlite->query("SELECT * FROM archive_batches WHERE archive_batch_id='mutable-renewed'")->fetch(PDO::FETCH_ASSOC);
        et_check((int) $batch['archived_rows'] === 1 && (int) $batch['archive_inserted_rows'] === 0 && (int) $batch['archive_duplicate_rows'] === 1,
            'Persisted mutable batch counters classify the renewal correctly');
        $invalid = $fixture['archive']->verify_batch_receipt($source, $path, 'mutable-original', [1]);
        et_check(!$invalid['success'], 'An old mutable batch receipt cannot verify the current version');
        $new = [];
        foreach ([2, 3] as $id) {
            $new[] = et_full_row($source, et_engagement($id));
            $foreign = $original_batch; $foreign['archive_batch_id'] = 'foreign-' . $id;
            $foreign[$id === 2 ? 'source_key' : 'source_table'] = 'other_identity';
            $statement = $sqlite->prepare('INSERT INTO archive_batches ("' . implode('","', array_keys($foreign))
                . '") VALUES (' . implode(',', array_fill(0, count($foreign), '?')) . ')');
            $statement->execute(array_values($foreign));
            $statement = $sqlite->prepare('INSERT INTO archive_batch_rows VALUES (?,?)');
            $statement->execute([$foreign['archive_batch_id'], $id]);
        }
        $page = $fixture['archive']->archive_snapshot_batch($source, $new, '2026-09-28 00:00:00', 'mutable-renewed', $path);
        et_check($page['archive_inserted_count'] === 2 && $page['archive_duplicate_count'] === 0,
            'Other source or table receipt identities do not turn new mutable rows into duplicates');
        $fixture['archive']->archive_snapshot_batch($source, $new, '2026-09-28 00:00:00', 'mutable-renewed', $path);
        $batch = $sqlite->query("SELECT * FROM archive_batches WHERE archive_batch_id='mutable-renewed'")->fetch(PDO::FETCH_ASSOC);
        et_check((int) $batch['archived_rows'] === 3 && (int) $batch['archive_inserted_rows'] === 2 && (int) $batch['archive_duplicate_rows'] === 1,
            'Mixed mutable page retries advance persisted total counters exactly once');
        return;
    }
    $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
    et_check(count($reader->copies($source, 1)) === 1, 'Healthy current mutable receipt is readable'); $reader->close();
    if ($step === 'missing') { $sqlite->exec("DELETE FROM archive_batch_rows WHERE archive_batch_id='mutable-renewed'"); }
    else { $sqlite->exec("UPDATE archive_batches SET source_table='wrong_table' WHERE archive_batch_id='mutable-renewed'"); }
    $blocked = false;
    try { $reader->copies($source, 1); }
    catch (RuntimeException $error) { $blocked = $error->getMessage() === 'archive_reader_receipt_missing'; }
    finally { $reader->close(); }
    et_check($blocked && $original_receipt === $sqlite->query("SELECT * FROM archive_batch_rows WHERE archive_batch_id='mutable-original'")->fetchAll(PDO::FETCH_ASSOC),
        'A ' . $step . ' current receipt blocks a renewed payload despite surviving old receipt evidence');
}

function et_version_day_scenarios(): void
{
    global $wpdb;
    $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    $full = et_full_row($source, et_engagement(1));
    et_full_row($source, et_engagement(2));
    $base = $fixture['archive']->resolve_archive_db_path();
    $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'version-base', $base);
    $part2 = dirname($base) . '/kiwi_retention_archive_2026_part_2.sqlite';
    $part10 = dirname($base) . '/kiwi_retention_archive_2026_part_10.sqlite';
    $middle = $full; $middle['cta1_click_count'] = 7; $middle['updated_at'] = '2026-09-15 12:00:00';
    $latest = $full; $latest['cta1_click_count'] = 3;
    $fixture['archive']->archive_snapshot_batch($source, [$middle], '2026-09-28 00:00:00', 'version-2', $part2);
    $fixture['archive']->archive_snapshot_batch($source, [$latest], '2026-09-28 00:00:00', 'version-10', $part10);
    touch($base, time() + 3600); // Neither mtime nor updated_at is the rank.
    $wpdb->pdo->exec('UPDATE ' . $source['source_table'] . " SET cta1_click_count=9,updated_at='2026-10-01 12:00:00' WHERE id=1");
    et_archive_sessions($fixture, [et_session(11, 1), et_session(12, 2)]);
    et_summary($fixture['config'], '2026-07-06', 2, 11);
    $run = et_finish($fixture);
    $modes = et_state($run)['daily_results']['2026-07-06']['modes'];
    et_check($run['gate_status'] === 'passed' && $modes['main']['metrics']['cta1_click_events']['raw'] === 11
        && $modes['tkzone']['metrics']['cta1_click_events']['raw'] === 11,
        'Full-day Main and TK metrics let MySQL win over all archived engagement versions');
    $wpdb->pdo->exec('DELETE FROM ' . $source['source_table'] . ' WHERE id=1');
    $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_summary SET cta1_click_events=5');
    $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_tkzone_summary SET cta1_click_events=5');
    $run = et_finish($fixture);
    $modes = et_state($run)['daily_results']['2026-07-06']['modes'];
    et_check($run['gate_status'] === 'passed' && $modes['main']['metrics']['cta1_click_events']['raw'] === 5
        && $modes['tkzone']['metrics']['cta1_click_events']['raw'] === 5
        && $modes['main']['metrics']['page_loaded_sessions']['raw'] === 2,
        'Complete day counts each archived source ID once using numeric part 10 before part 2');
    $sqlite = new PDO('sqlite:' . $part10);
    $sqlite->exec("DELETE FROM archive_batch_rows WHERE archive_batch_id='version-10' AND source_pk=1"); $sqlite = null;
    $run = et_finish($fixture);
    et_check($run['status'] === 'failed' && $run['error_code'] === 'archive_reader_receipt_missing'
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
        'Invalid newest engagement receipt blocks instead of falling back to an older version');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $base = et_archive_sessions($fixture, [et_session(11, 1, '2026-07-06 12:00:00', ['user_agent' => 'Before'])]);
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($sessions, et_session(11, 1, '2026-07-06 12:00:00', ['user_agent' => 'After']));
    $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'conflicting-immutable-session', 0, 11, 500, 60,
        dirname($base) . '/kiwi_retention_archive_2027.sqlite');
    $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $run = et_finish($fixture);
    et_check($run['status'] === 'failed' && $run['error_code'] === 'archive_reader_snapshot_conflict'
        && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
        'Immutable session conflict still compares complete snapshots beyond the five counting fields');
}

if (!in_array('mysql', PDO::getAvailableDrivers(), true) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('These tests require real PDO mysql and sqlite; no silent skip.');
}
$settings_file = getenv('KIWI_RETENTION_TEST_CREDENTIALS_FILE');
if (!$settings_file || !is_file($settings_file)) { throw new RuntimeException('Private local test credentials file is required.'); }
$settings = json_decode(file_get_contents($settings_file), true, 512, JSON_THROW_ON_ERROR);
if (!is_string($settings['dsn'] ?? null)
    || preg_match('/^mysql:host=(?:127\.0\.0\.1|localhost);port=([1-9][0-9]{0,4});charset=utf8mb4$/D', $settings['dsn'], $dsn_match) !== 1
    || (int) $dsn_match[1] > 65535
) { throw new RuntimeException('Only an explicit loopback TCP test instance is allowed.'); }

if (in_array($argv[1] ?? '', ['--writer', '--sms-sale-writer', '--sms-correction-peer'], true)) {
    $database = getenv('KIWI_RETENTION_TEST_DATABASE');
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', $database) !== 1) { throw new RuntimeException('Invalid private test database.'); }
    $wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
    if ($argv[1] === '--sms-correction-peer') {
        require __DIR__ . '/retention-sms-correction-engine.php';
        exit;
    }
    if ($argv[1] === '--sms-sale-writer') {
        require_once ABSPATH . 'includes/repositories/class-sales-repository.php';
        echo (int) $wpdb->get_var('SELECT CONNECTION_ID()'), "\n";
        flush();
        $write = (new Kiwi_Sales_Repository())->upsert_with_result(
            ['sale_reference' => 'parallel-sms-185', 'status' => 'completed', 'sale_type' => 'premium_sms_one_off'],
            static fn () => true
        );
        echo json_encode(['id' => (int) ($write['row']['id'] ?? 0), 'inserted' => $write['inserted']]), "\n";
        exit;
    }
    try {
        (new Kiwi_Landing_Session_Engagement_Repository(new Engagement_Test_Evaluator()))
            ->upsert_event(['landing_key' => 'fixture-landing', 'session_token' => 'fixture-1', 'cta_step' => 'cta1'], 'cta_click');
    } catch (Throwable $error) { fwrite(STDERR, 'fixture_database_error_' . $wpdb->last_failure_code . "\n"); exit(1); }
    echo "writer_complete\n";
    exit;
}
if (($argv[1] ?? '') === '--sms-scale-child') {
    $database = getenv('KIWI_RETENTION_TEST_DATABASE');
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', (string) $database) !== 1) {
        throw new RuntimeException('Invalid private SMS scale database');
    }
    $wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
    require __DIR__ . '/retention-sms-scale-child.php';
    exit;
}
if (($argv[1] ?? '') === '--sms-throughput-resume') {
    $database = getenv('KIWI_RETENTION_TEST_DATABASE');
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', (string) $database) !== 1) {
        throw new RuntimeException('Invalid private SMS resume fixture');
    }
    $wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
    require __DIR__ . '/retention-sms-throughput-engine.php';
    exit;
}
if (($argv[1] ?? '') === '--resume-existing') {
    $database = getenv('KIWI_RETENTION_TEST_DATABASE');
    $root = getenv('KIWI_RETENTION_TEST_ARCHIVE_ROOT');
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', (string) $database) !== 1
        || !is_string($root) || !is_dir($root . '/sqlite')) {
        throw new RuntimeException('Invalid private restart fixture.');
    }
    $wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
    $config = new Engagement_Test_Config(); $config->dry_run = false; $config->root = $root;
    $fixture = et_components($config);
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $fixture['worker']->run_worker('landing_session_engagements');
        if ($fixture['repo']->find_open_run_for_source('landing_session_engagements') === null) {
            echo 'resume_complete pid=', getmypid(), ' connection=',
                $wpdb->pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), "\n";
            exit;
        }
    }
    throw new RuntimeException('Restarted worker did not finish.');
}

if (($argv[1] ?? '') === '--sms-publication-peer') {
    $database = getenv('KIWI_RETENTION_TEST_DATABASE');
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', (string) $database) !== 1) { throw new RuntimeException('Invalid publication test database'); }
    $wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
    $request = json_decode(trim(fgets(STDIN)), true, 512, JSON_THROW_ON_ERROR);
    define('KIWI_RETENTION_ARCHIVE_ROOT', $request['root']);
    require __DIR__ . '/retention-sms-publication-peer.php';
    exit;
}

$database = 'codex_test_72_' . bin2hex(random_bytes(8));
$admin = et_connection($settings);
$admin->exec('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$wpdb = new Engagement_Test_Wpdb(et_connection($settings, $database));
$other = et_connection($settings, $database);
try {
    if (($argv[1] ?? '') === '--sms-daily-variant2') {
        require __DIR__ . '/retention-sms-daily-variant2-engine.php';
        return;
    }
    if (($argv[1] ?? '') === '--sms-sales-scale') {
        require __DIR__ . '/retention-sms-sales-scale-engine.php';
        return;
    }
    if (($argv[1] ?? '') === '--sms-sales-budget') {
        require __DIR__ . '/retention-sms-sales-budget-engine.php';
        return;
    }
    if (in_array('--sms-continuation', $argv, true)) {
        require __DIR__ . '/retention-sms-continuation-engine.php';
        return;
    }
    if (in_array('--sms-timeout-recovery', $argv, true)) {
        require __DIR__ . '/retention-sms-timeout-recovery-engine.php';
        return;
    }
    if (($argv[1] ?? '') === '--sms-scale') {
        require __DIR__ . '/retention-sms-scale-engine.php';
        return;
    }
    if (($argv[1] ?? '') === '--sms-throughput') {
        require __DIR__ . '/retention-sms-throughput-engine.php';
        return;
    }
    if (in_array('--sms-correction', $argv, true)) {
        require __DIR__ . '/retention-sms-correction-engine.php';
        return;
    }
    if (in_array('--sms-archive-batches', $argv, true)) {
        require __DIR__ . '/retention-sms-archive-batches-engine.php';
        return;
    }
    if (in_array($argv[1] ?? '', ['--sms-live', '--sms-group-incidents', '--sms-live-binary', '--sms-live-ci', '--sms-live-mixed-binary',
        '--sms-live-mixed-ci', '--sms-live-schema-change', '--sms-live-delete-schema-change', '--sms-inventory', '--sms-recovery', '--sms-scheduling', '--sms-version-recheck', '--sms-heartbeat', '--sms-parity'], true)) {
        require __DIR__ . '/retention-sms-live-engine.php';
        return;
    }
    if (in_array('--sms-preview', $argv, true) || in_array('--sms-live-time', $argv, true)) {
        require __DIR__ . '/retention-sms-preview-engine.php';
        return;
    }
    if (in_array('--sms-sale-booking', $argv, true)) {
        require __DIR__ . '/retention-sms-sale-booking-engine.php';
        return;
    }
    if (in_array('--sms-late-sale', $argv, true)) {
        require __DIR__ . '/retention-sms-late-sale-engine.php';
        return;
    }
    if (in_array('--sms-assignment-lookup', $argv, true)) {
        require __DIR__ . '/retention-sms-assignment-lookup-engine.php';
        return;
    }
    if (in_array('--health-pending', $argv, true)) { et_health_pending_scenario(); return; }
    if (in_array('--tk-zero-day', $argv, true)) {
        et_tk_zero_day_scenarios(); echo 'TK_ZERO_DAY_TESTS_PASSED ', $GLOBALS['et_checks'], "\n"; return;
    }
    if (in_array('--tk-zero-day-late', $argv, true)) {
        et_tk_zero_day_scenario('late_sale'); et_tk_zero_day_scenario('late_session'); return;
    }
    if (in_array('--tk-zero-day-pid', $argv, true)) {
        foreach (['live_pid_case', 'sale_pid_case', 'archive_pid_case'] as $step) { et_tk_zero_day_scenario($step); } return;
    }
    if (in_array('--tk-zero-day-absent', $argv, true)) {
        foreach (['source_missing', 'other_source', 'source_appears'] as $step) { et_tk_zero_day_scenario($step); } return;
    }
    foreach (['append', 'transfer'] as $transition) {
        if (in_array('--tk-zero-day-' . $transition, $argv, true)) { et_tk_zero_day_scenario('archive_' . $transition); return; }
    }
    if (in_array('--baseline=writer', $argv, true)) {
        et_writer_field_scenario(); echo 'WRITER_BASELINE_PASSED ', $GLOBALS['et_checks'], "\n"; return;
    }
    foreach (['receipt', 'after'] as $boundary) {
        if (in_array('--baseline=restart-' . $boundary, $argv, true)) {
            et_process_resume_scenario($database, $boundary);
            echo 'RESTART_BASELINE_PASSED ', $boundary, "\n"; return;
        }
    }
    $baseline_scenarios = ['mid-day' => 'et_mid_day_lookup_scenario',
        'live-corrupt-receipt' => 'et_live_corrupt_receipt_scenario',
        'errors' => 'et_error_outcome_scenarios',
        'invalid-checkpoint' => 'et_invalid_checkpoint_scenario',
        'safety-pause' => 'et_safety_pause_scenarios'];
    foreach ($baseline_scenarios as $name => $test) {
        if (in_array('--baseline=' . $name, $argv, true)) {
            $test(); echo 'BASELINE_PASSED ', $name, "\n"; return;
        }
    }
    foreach (['update', 'insert', 'existing'] as $step) {
        if (in_array('--disabled-audit=' . $step, $argv, true)) {
            et_disabled_audit_scenario($step); echo 'DISABLED_AUDIT_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['existing', 'new'] as $step) {
        if (in_array('--initial-archive=' . $step, $argv, true)) {
            et_initial_archive_scenario($step); echo 'INITIAL_ARCHIVE_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['target', 'offday', 'live_conflict', 'archive_conflict'] as $step) {
        if (in_array('--session-day=' . $step, $argv, true)) {
            et_session_day_scenario($step); echo 'SESSION_DAY_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['matching', 'conflict'] as $step) {
        if (in_array('--live-session-copy=' . $step, $argv, true)) {
            et_live_session_copy_scenario($step, $other); echo 'LIVE_SESSION_COPY_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['orphan', 'concurrent', 'existing'] as $step) {
        if (in_array('--transient-start=' . $step, $argv, true)) {
            et_transient_start_scenario($step, $other); echo 'TRANSIENT_START_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['target', 'insert', 'parallel', 'lease', 'lock_error'] as $step) {
        if (in_array('--source-creation=' . $step, $argv, true)) {
            et_source_creation_scenario($step, $other); echo 'SOURCE_CREATION_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['metadata', 'missing', 'identity'] as $step) {
        if (in_array('--mutable-receipt=' . $step, $argv, true)) {
            et_mutable_receipt_scenario($step); echo 'MUTABLE_RECEIPT_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['new', 'stale', 'existing', 'terminal', 'disabled', 'repeat', 'queued', 'invalid', 'existing_disabled'] as $step) {
        if (in_array('--source-retry=' . $step, $argv, true)) {
            et_source_retry_scenario($step); echo 'SOURCE_RETRY_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['open', 'locked', 'stale'] as $step) {
        if (in_array('--scheduler-audit=' . $step, $argv, true)) {
            et_scheduler_audit_scenario($step); echo 'SCHEDULER_AUDIT_TEST_PASSED ', $step, "\n"; return;
        }
    }
    foreach (['open', 'recheck', 'recovery'] as $step) {
        if (in_array('--audit-lookup=' . $step, $argv, true)) {
            et_audit_lookup_scenario($step); echo 'AUDIT_LOOKUP_TEST_PASSED ', $step, "\n"; return;
        }
    }
    $boundaries = ['checkpoint' => 'et_checkpoint_readback_scenario', 'pending' => 'et_pending_budget_scenario',
        'coverage' => 'et_tiny_coverage_scenario', 'receipt' => 'et_receipt_payload_scenario',
        'receipt_hash' => 'et_receipt_hash_scenario'];
    foreach ($boundaries as $name => $test) {
        if (in_array('--boundary=' . $name, $argv, true)) {
            $test($other); echo 'BOUNDARY_TEST_PASSED ', $name, "\n"; return;
        }
    }
    if (in_array('--dispatcher', $argv, true)) {
        et_dispatcher_scenario(); echo "DISPATCHER_TEST_PASSED\n"; return;
    }
    et_check(strpos($admin->query('SELECT VERSION()')->fetchColumn(), '11.8.9-MariaDB') === 0, 'Exact temporary MariaDB 11.8.9 engine');
    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_check(array_keys($source['archive_columns']) === array_column($wpdb->get_results('SHOW COLUMNS FROM ' . $source['source_table']), 'Field'), 'Complete engagement schema maps every source field');
    et_check($source['cutoff_column'] === 'updated_at', 'Retention uses updated_at');
    et_check((new Kiwi_Config())->get_default_retention_settings()['landing_session_engagements'] === ['enabled' => false, 'dry_run' => true, 'retention_days' => 14], 'Existing configuration stays disabled and dry-run by default');
    foreach (['UTC', 'Europe/Berlin', 'America/New_York'] as $timezone) {
        date_default_timezone_set($timezone);
        foreach (['2026-10-12 12:00:00' => '2026-09-28 00:00:00', '2026-03-30 12:00:00' => '2026-03-16 00:00:00'] as $now => $cutoff) {
            $GLOBALS['engagement_test_now'] = $now;
            et_check($fixture['worker']->cutoff(14) === $cutoff, 'WordPress calendar cutoff independent of PHP timezone and DST');
        }
    }
    $GLOBALS['engagement_test_now'] = '2026-10-12 12:00:00';
    date_default_timezone_set('UTC');
    et_check($fixture['worker']->cutoff(1) === '2026-10-05 00:00:00', 'Retention minimum is seven complete days');
    foreach ([['page_loaded_sessions', 100, 98, true], ['page_loaded_sessions', 100, 97, false],
        ['page_loaded_sessions', 98, 100, true], ['page_loaded_sessions', 149, 146, false],
        ['cta1_click_events', 25, 24, true], ['cta1_click_events', 25, 20, true], ['cta1_click_events', 25, 19, false],
        ['cta1_click_events', 1000, 980, true], ['cta1_click_events', 1000, 979, false]] as [$metric, $raw, $summary, $expected]) {
        et_check(Kiwi_Retention_Engagement_Worker::compare_day([$metric => $raw], [$metric => $summary], true)['ok'] === $expected, 'Exact daily tolerance boundary ' . $metric);
    }
    et_check(!Kiwi_Retention_Engagement_Worker::compare_day([], [], false)['ok'], 'Zero metrics never replace missing coverage');
    foreach (['2026-04-22' => false, '2026-04-23' => true, '2026-07-05' => true, '2026-07-06' => false] as $date => $expected) {
        et_check(Kiwi_Retention_Engagement_Worker::historical($date) === $expected, 'Historical exception has fixed boundaries');
    }

    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    et_full_row($source, et_engagement(2, '2026-07-06 12:00:00', ['updated_at' => '2026-10-01 12:00:00']));
    et_archive_sessions($fixture, [et_session(11, 1), et_session(12, 2)]);
    et_summary($fixture['config'], '2026-07-06', 2, 4);
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && $run['gate_status'] === 'passed', 'Real-engine dry-run completes full day coverage');
    et_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 2 && (int) $run['archived_rows'] === 0, 'Dry-run leaves original data and archive unchanged');
    $state = et_state($run);
    et_check($state['daily_results']['2026-07-06']['modes']['main']['metrics']['cta1_click_events']['raw'] === 4, 'Recently changed retained engagement remains in full-day metrics');
    et_check($state['counts']['changed_deferred'] === 1, 'Dry-run reports old-created rows protected by a recent update');

    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $run = et_finish($fixture);
    et_check($run['error_code'] === 'coverage_gate_failed' && (int) $run['archived_rows'] === 0, 'Missing Main and TK coverage block before archival');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    et_full_row($source, et_engagement(2, '2026-04-23 12:00:00'));
    et_full_row($fixture['registry']->get('landing_page_sessions'), et_session(11, 2, '2026-04-23 12:00:00'));
    $run = et_finish($fixture);
    et_check((int) $run['deleted_rows'] === 1 && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1, 'Historical exception preserves live-session protection');
    et_check((int) $run['archived_rows'] === 1, 'Session-protected row is not archived');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $original = et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['user_agent' => null]));
    $fixture['archive']->after_commit = function () use ($other, $source) { $other->exec('UPDATE ' . $source['source_table'] . " SET user_agent='' WHERE id=1"); };
    $run = et_finish($fixture);
    et_check((int) $run['deleted_rows'] === 0 && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1, 'NULL-to-empty-string change blocks snapshot delete');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () use ($other) {
        $other->exec("INSERT INTO t72_kiwi_landing_page_sessions (created_at,landing_key,session_token,pid) VALUES ('2026-10-12 12:00:00','FIXTURE-LANDING','FIXTURE-1','106')");
    };
    $run = et_finish($fixture);
    et_check((int) $run['deleted_rows'] === 0, 'Case-variant native MySQL session inserted between archive and delete prevents delete');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    et_full_row($source, et_engagement(2, '2026-04-23 12:00:00'));
    et_full_row($fixture['registry']->get('landing_page_sessions'), et_session(11, 2, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () { throw new RuntimeException('fixture_interrupted_after_sqlite_commit'); };
    $fixture['worker']->run_source('landing_session_engagements');
    $fixture['worker']->run_worker('landing_session_engagements');
    $fixture['archive']->after_commit = null;
    $run = et_finish($fixture);
    et_check((int) $run['deleted_rows'] === 1 && (int) $run['archived_rows'] === 1, 'Committed receipt resumes without double archive/delete counts');
    et_check(et_state($run)['counts']['session_deferred'] === 1, 'Interrupted page resumes without double-counting session deferrals');

    $fixture = et_fixture(new Engagement_Test_Config());
    $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $writer = new Kiwi_Landing_Session_Engagement_Repository(new Engagement_Test_Evaluator());
    $writer->upsert_event(['landing_key' => 'fixture-landing', 'session_token' => 'fixture-1', 'cta_step' => 'cta1'], 'cta_click');
    et_check((int) $wpdb->get_var('SELECT cta1_click_count FROM ' . $source['source_table'] . ' WHERE id=1') === 3, 'Transactional writer preserves existing counters');
    $wpdb->pdo->exec('DELETE FROM ' . $source['source_table'] . ' WHERE id=1');
    $writer->upsert_event(['landing_key' => 'fixture-landing', 'session_token' => 'fixture-1', 'cta_step' => 'cta1'], 'cta_click');
    et_check((int) $wpdb->get_var('SELECT cta1_click_count FROM ' . $source['source_table']) === 1, 'Writer safely recreates a row after cleanup');
    $new_row = $wpdb->get_row('SELECT * FROM ' . $source['source_table']);
    et_check($new_row['ua_ch_brands'] === '' && $new_row['ua_ch_full_version_list'] === '' && $new_row['user_agent'] === '',
        'New transactional rows preserve the existing empty UA defaults');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $other->beginTransaction();
    $other->query('SELECT * FROM ' . $source['source_table'] . ' WHERE id=1 FOR UPDATE')->fetchAll();
    $child_one = et_spawn_writer($database); $child_two = et_spawn_writer($database);
    $waiters_observed = et_wait_lock_waits($wpdb->pdo, 2);
    et_check($waiters_observed, 'Two real writers wait under the same existing unique-key lock');
    $other->commit();
    et_join_writer($child_one); et_join_writer($child_two);
    et_check((int) $wpdb->get_var('SELECT cta1_click_count FROM ' . $source['source_table'] . ' WHERE id=1') === 4, 'Concurrent writers cannot lose a counter update');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $waiting_writer = null;
    $fixture['repo']->before_delete_audit = function () use (&$waiting_writer, $database, $other) {
        $waiting_writer = et_spawn_writer($database);
        et_check(et_wait_lock_waits($other, 1), 'Writer waits under the actual cleanup delete transaction');
    };
    $run = et_finish($fixture);
    et_join_writer($waiting_writer);
    et_check((int) $run['deleted_rows'] === 1 && (int) $wpdb->get_var('SELECT cta1_click_count FROM ' . $source['source_table']) === 1,
        'Writer recreates after actual cleanup commit instead of updating a vanished ID');

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    $fixture['archive']->after_commit = function () { global $wpdb; $wpdb->fail_audit_once = true; };
    $fixture['worker']->run_source('landing_session_engagements');
    $fixture['worker']->run_worker('landing_session_engagements');
    et_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1, 'Audit failure after delete rolls back the source transaction');
    $fixture['archive']->after_commit = null;
    $run = et_finish($fixture);
    et_check((int) $run['deleted_rows'] === 1 && (int) $run['archived_rows'] === 1, 'Audit failure resumes from committed SQLite receipt exactly once');

    $fixture = et_fixture(new Engagement_Test_Config());
    $path = et_archive_sessions($fixture, [et_session(11, 1)]);
    $session_source = $fixture['registry']->get('landing_page_sessions');
    $index_name = array_key_first(Kiwi_Retention_Archive_Reader::read_indexes($session_source));
    $sqlite = new PDO('sqlite:' . $path); $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->exec('DROP INDEX "' . $index_name . '"'); $sqlite = null;
    $migration = new Kiwi_Retention_Archive_Read_Indexes_Migration_Service($fixture['archive'], $fixture['registry'], $fixture['lock'], $fixture['gate']);
    $before = hash_file('sha256', $path); $status = $migration->status(basename($path));
    et_check($status['success'] && !$status['ready'] && hash_file('sha256', $path) === $before, 'External status reports missing index without archive writes');
    $applied = $migration->apply(basename($path));
    et_check($applied['success'] && $applied['changed'] === 1 && $migration->status(basename($path))['ready'], 'Real SQLite status apply status builds exact covering pair index');
    et_check($migration->apply(basename($path))['changed'] === 0, 'External archive preparation is idempotent');
    $sqlite = new PDO('sqlite:' . $path);
    $plan = $sqlite->query("EXPLAIN QUERY PLAN SELECT landing_key,session_token,created_at,_source_pk,pid FROM \"{$session_source['source_table']}\" WHERE landing_key='FIXTURE-LANDING' COLLATE NOCASE AND session_token='FIXTURE-1' COLLATE NOCASE AND created_at>='2026-07-06' AND created_at<'2026-07-07' AND (created_at,_source_pk)>('2026-07-06',0) ORDER BY created_at,_source_pk LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    et_check(strpos(implode(' ', array_column($plan, 'detail')), 'COVERING INDEX') !== false, 'Actual session lookup uses the covering pair index');
    $payload_before = $sqlite->query('SELECT * FROM ' . $session_source['source_table'])->fetchAll(PDO::FETCH_ASSOC);
    $batches_before = $sqlite->query('SELECT * FROM archive_batches ORDER BY archive_batch_id')->fetchAll(PDO::FETCH_ASSOC);
    $receipts_before = $sqlite->query('SELECT * FROM archive_batch_rows ORDER BY archive_batch_id,source_pk')->fetchAll(PDO::FETCH_ASSOC);
    foreach (['landing_key,session_token,created_at,_source_pk,pid',
        'landing_key COLLATE NOCASE,session_token,created_at,_source_pk,pid',
        'landing_key COLLATE NOCASE DESC,session_token COLLATE NOCASE,created_at,_source_pk,pid',
        'landing_key COLLATE NOCASE,session_token COLLATE NOCASE,created_at COLLATE NOCASE,_source_pk,pid',
        'landing_key COLLATE NOCASE,session_token COLLATE NOCASE,created_at,_source_pk'] as $definition) {
        $sqlite->exec('DROP INDEX "' . $index_name . '"');
        $sqlite->exec('CREATE INDEX "' . $index_name . '" ON "' . $session_source['source_table'] . '" (' . $definition . ')');
        $sqlite = null; // Finish fixture writes/checkpoint before immutable reads.
        $before = hash_file('sha256', $path);
        $status = $migration->status(basename($path));
        et_check($status['success'] && !$status['ready'] && $status['indexes'][$index_name]['replacement_required']
            && hash_file('sha256', $path) === $before, 'Status detects wrong read-index definition without archive writes');
        $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
        $rejected = false;
        try { $reader->pair_page($session_source, $path, et_engagement(1), [], 500); }
        catch (RuntimeException $error) { $rejected = $error->getMessage() === 'archive_reader_indexes_missing'; }
        $reader->close();
        et_check($rejected, 'Runtime rejects wrong read index without repair or fallback scan');
        $replacement = $migration->apply(basename($path));
        et_check($replacement['success'] && $replacement['changed'] === 1 && $migration->status(basename($path))['ready'],
            'Only external apply replaces same-named wrong index with the exact NOCASE contract');
        $sqlite = new PDO('sqlite:' . $path);
        et_check($sqlite->query('SELECT * FROM ' . $session_source['source_table'])->fetchAll(PDO::FETCH_ASSOC) === $payload_before
            && $sqlite->query('SELECT * FROM archive_batches ORDER BY archive_batch_id')->fetchAll(PDO::FETCH_ASSOC) === $batches_before
            && $sqlite->query('SELECT * FROM archive_batch_rows ORDER BY archive_batch_id,source_pk')->fetchAll(PDO::FETCH_ASSOC) === $receipts_before,
            'Index replacement preserves payloads and receipts byte exactly');
    }
    foreach (['UNIQUE' => '', '' => ' WHERE pid IS NOT NULL'] as $unique => $predicate) {
        $sqlite->exec('DROP INDEX "' . $index_name . '"');
        $sqlite->exec('CREATE ' . $unique . ' INDEX "' . $index_name . '" ON "' . $session_source['source_table']
            . '" (landing_key COLLATE NOCASE,session_token COLLATE NOCASE,created_at,_source_pk,pid)' . $predicate);
        $sqlite = null;
        et_check(!$migration->status(basename($path))['ready'] && $migration->apply(basename($path))['changed'] === 1,
            'External preparation detects and replaces UNIQUE or partial read indexes');
        $sqlite = new PDO('sqlite:' . $path);
    }
    $source_id_unique = array_filter($sqlite->query('PRAGMA index_list("' . $session_source['source_table'] . '")')->fetchAll(PDO::FETCH_ASSOC),
        static function ($index) { return (int) $index['unique'] === 1; });
    et_check(count($source_id_unique) === 1 && $sqlite->query('PRAGMA index_info("' . reset($source_id_unique)['name'] . '")')->fetchAll(PDO::FETCH_ASSOC)[0]['name'] === '_source_pk',
        'External replacement preserves the original source-PK unique index');
    $sqlite->exec('DROP INDEX "' . $index_name . '"'); $sqlite = null;
    $migration->apply(basename($path));
    $held = $fixture['lock']->acquire_for_archive($path);
    et_check($migration->apply(basename($path))['reason_code'] === 'archive_lock_active', 'External preparation defers under generation lock');
    $fixture['lock']->release($held['handle']);

    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $full = et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['user_agent' => 'CaseSensitive', 'ua_ch_brands' => null]));
    $path = $fixture['archive']->resolve_archive_db_path();
    $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'fixture-first', $path);
    $wpdb->pdo->exec('UPDATE ' . $source['source_table'] . " SET cta1_click_count=7,user_agent='casesensitive',ua_ch_brands='' WHERE id=1");
    $fresh = $wpdb->get_row('SELECT * FROM ' . $source['source_table'] . ' WHERE id=1');
    $fixture['archive']->archive_snapshot_batch($source, [$fresh], '2026-09-28 00:00:00', 'fixture-second', $path);
    $sqlite = new PDO('sqlite:' . $path);
    $archived = $sqlite->query('SELECT * FROM ' . $source['source_table'])->fetch(PDO::FETCH_ASSOC);
    et_check(Kiwi_Retention_Archive_Reader::snapshot($source, $archived) === Kiwi_Retention_Archive_Reader::snapshot($source, $fresh), 'Mutable re-archive updates every field of the same source ID');
    et_check((int) $sqlite->query('SELECT COUNT(*) FROM ' . $source['source_table'])->fetchColumn() === 1, 'Re-archive deduplicates rather than inserting a second source ID');
    $day_plan = $sqlite->query('EXPLAIN QUERY PLAN SELECT * FROM ' . $source['source_table'] . " WHERE created_at>='2026-04-23' AND created_at<'2026-04-24' AND (created_at,_source_pk)>('2026-04-23',0) ORDER BY created_at,_source_pk LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    et_check(strpos(implode(' ', array_column($day_plan, 'detail')), '_retention_day') !== false && strpos(implode(' ', array_column($day_plan, 'detail')), 'TEMP B-TREE') === false,
        'Real engagement day pages use the required index without a sort scan');
    $sqlite = null;
    $copy_path = dirname($path) . '/kiwi_retention_archive_2026_part_2.sqlite'; copy($path, $copy_path);
    // Decision 10 explicitly permits a newer fully committed mutable version.
    $later = $fresh; $later['cta1_click_count'] = 8;
    $fixture['archive']->archive_snapshot_batch($source, [$later], '2026-09-28 00:00:00', 'fixture-later-generation', $copy_path);
    $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
    $copies = $reader->copies($source, 1);
    $reader->close();
    et_check(count($copies) === 2 && realpath(array_key_last($copies)) === realpath($copy_path)
        && (int) $copies[array_key_last($copies)]['cta1_click_count'] === 8,
        'Decision 10 permits verified older engagement versions and ranks the latest generation');
    $outside = false;
    try { $reader->open(dirname($fixture['config']->root) . '/kiwi_retention_archive_2026.sqlite'); }
    catch (RuntimeException $error) { $outside = true; }
    et_check($outside, 'Reader rejects a path outside the configured archive root');

    $config = new Engagement_Test_Config(); $config->enabled = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    $disabled = $fixture['worker']->run_source('landing_session_engagements');
    et_check($disabled['error_code'] === 'cleanup_disabled' && count($fixture['archive']->list_archive_files()) === 0
        && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $source['source_table']) === 1, 'Disabled source never opens archive/delete work');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['updated_at' => '2026-09-28 00:00:00']));
    et_full_row($source, et_engagement(2, '2026-04-23 12:00:00', ['updated_at' => '2026-09-27 23:59:59']));
    $run = et_finish($fixture);
    et_check(et_state($run)['counts']['age_candidates'] === 1 && et_state($run)['counts']['released'] === 1,
        'Strict updated_at cutoff excludes the exact midnight boundary');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1)); et_archive_sessions($fixture, [et_session(11, 1)]);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $wpdb->pdo->exec('DELETE FROM t72_kiwi_landing_funnel_daily_tkzone_summary');
    $run = et_finish($fixture);
    et_check($run['error_code'] === 'coverage_gate_failed' && (int) $run['archived_rows'] === 0, 'Missing TK alone blocks a day with valid Main coverage');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1)); et_archive_sessions($fixture, [et_session(11, 1)]);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $wpdb->fail_summary_reads = true;
    $run = et_finish($fixture); $wpdb->fail_summary_reads = false;
    et_check($run['status'] === 'failed' && $run['error_code'] === 'engagement_query_failed' && (int) $run['archived_rows'] === 0,
        'Technical summary read errors cannot release cleanup');

    $config = new Engagement_Test_Config(); $config->pids = ['Affiliate'];
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    et_archive_sessions($fixture, [et_session(11, 1, '2026-07-06 12:00:00', ['pid' => 'not-allowed', 'browser' => 'Browser-A', 'tkzone' => 'zone-a']),
        et_session(12, 1, '2026-07-06 12:00:00', ['pid' => 'affiliate', 'browser' => 'Browser-B', 'tkzone' => 'zone-b'])]);
    et_summary($config, '2026-07-06', 1, 2);
    $run = et_finish($fixture);
    et_check($run['gate_status'] === 'passed' && et_state($run)['daily_results']['2026-07-06']['modes']['tkzone']['metrics']['page_loaded_sessions']['raw'] === 1,
        'PID filter runs before pair combining; equal timestamps and different dimensions add no blocker');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    $full = et_full_row($source, et_engagement(1));
    et_full_row($source, et_engagement(2));
    $path = $fixture['archive']->resolve_archive_db_path();
    $fixture['archive']->archive_snapshot_batch($source, [$full], '2026-09-28 00:00:00', 'fixture-old-version', $path);
    $wpdb->pdo->exec('UPDATE ' . $source['source_table'] . " SET cta1_click_count=3,updated_at='2026-10-01 12:00:00' WHERE id=1");
    et_archive_sessions($fixture, [et_session(11, 1), et_session(12, 2)]);
    et_summary($fixture['config'], '2026-07-06', 2, 5);
    $run = et_finish($fixture);
    et_check(et_state($run)['daily_results']['2026-07-06']['modes']['main']['metrics']['cta1_click_events']['raw'] === 5,
        'Live source ID wins over its older archived engagement snapshot');
    $wpdb->pdo->exec('DELETE FROM ' . $source['source_table'] . ' WHERE id=1');
    $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_summary SET cta1_click_events=4');
    $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_tkzone_summary SET cta1_click_events=4');
    $run = et_finish($fixture);
    et_check(et_state($run)['daily_results']['2026-07-06']['modes']['main']['metrics']['cta1_click_events']['raw'] === 4,
        'Previously archived engagements remain in the next complete-day gate');
    et_full_row($source, et_engagement(3, '2026-07-06 12:00:00', ['cta1_click_count' => 9]));
    $run = et_finish($fixture);
    et_check(et_state($run)['daily_results']['2026-07-06']['modes']['main']['metrics']['cta1_click_events']['raw'] === 4,
        'Orphan engagement does not invent canonical sessions or clicks');

    $fixture = et_fixture(new Engagement_Test_Config());
    $path = et_archive_sessions($fixture, [et_session(11, 1)]);
    $migration = new Kiwi_Retention_Archive_Read_Indexes_Migration_Service($fixture['archive'], $fixture['registry'], $fixture['lock'], $fixture['gate']);
    $wpdb->pdo->exec('ALTER TABLE t72_kiwi_retention_cleanup_runs ENGINE=Aria');
    et_check($migration->status(basename($path))['reason_code'] === 'engagement_transaction_engine_required',
        'External preparation rejects a nontransactional cleanup audit');

    foreach (['page_loaded_sessions', 'cta1_sessions', 'cta1_click_events', 'cta2_sessions', 'cta2_click_events', 'cta3_sessions', 'cta3_click_events'] as $metric) {
        et_check(Kiwi_Retention_Engagement_Worker::compare_day([$metric => 1000], [$metric => 980], true)['ok']
            && !Kiwi_Retention_Engagement_Worker::compare_day([$metric => 1000], [$metric => 979], true)['ok'], 'Every daily metric uses its own inclusive exact percentage boundary');
    }
    et_check(!Kiwi_Retention_Engagement_Worker::compare_day(['cta1_click_events' => 6], ['cta2_click_events' => 6], true)['ok'],
        'Opposite metric deviations cannot cancel each other');

    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    $wpdb->maximum_limit = 0;
    $wpdb->pdo->beginTransaction();
    for ($first = 1; $first <= 50001; $first += 500) {
        $values = [];
        for ($id = $first; $id < min($first + 500, 50002); $id++) {
            $values[] = "('2026-04-23 12:00:00','2026-09-01 12:00:00','2026-04-23 12:00:00','fixture-landing','fixture-{$id}')";
        }
        $wpdb->pdo->exec('INSERT INTO ' . $source['source_table'] . ' (created_at,updated_at,last_event_at,landing_key,session_token) VALUES ' . implode(',', $values));
    }
    $wpdb->pdo->commit();
    $fixture['worker']->run_source('landing_session_engagements');
    $fixture['worker']->run_worker('landing_session_engagements');
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements'); $checkpoint = et_state($open);
    et_check($checkpoint['candidate_cursor'] === 50000 && $checkpoint['last_worker_rows'] === 50000 && $checkpoint['phase'] === 'candidates', 'Preparation checkpoints exactly at 50000 of 50001 rows');
    et_check($wpdb->maximum_limit <= 500, 'All worker source reader and summary pages stay within 500 rows');
    $run = et_finish($fixture);
    et_check($run['status'] === 'completed' && et_state($run)['counts']['released'] === 50001 && (int) $run['archived_rows'] === 0,
        'Large dry-run resumes all eligibility and final counting without archival');
    $fixture['config']->time_limit = 1; $wpdb->source_page_delay_us = 220000;
    $fixture['worker']->run_source('landing_session_engagements');
    $started = microtime(true); $fixture['worker']->run_worker('landing_session_engagements'); $elapsed = microtime(true) - $started;
    $open = $fixture['repo']->find_open_run_for_source('landing_session_engagements');
    et_check($elapsed >= 1 && $elapsed < 2 && et_state($open)['last_worker_rows'] < 50000 && (int) $open['archived_rows'] === 0,
        'Real elapsed-time budget pauses bounded preparation before destructive work');
    $wpdb->source_page_delay_us = 0;

    // Keep the current MySQL pair/day contract when data moves to SQLite.
    $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1));
    et_full_row($fixture['registry']->get('landing_page_sessions'), et_session(11, 1, '2026-07-06 12:00:00', ['pid' => '999']));
    et_full_row($fixture['registry']->get('landing_page_sessions'), et_session(12, 1, '2026-07-06 12:00:00', ['pid' => '106', 'session_token' => 'FIXTURE-1']));
    $mysql_membership = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$source['source_table']} e WHERE EXISTS (
        SELECT 1 FROM t72_kiwi_landing_page_sessions s WHERE s.landing_key=e.landing_key
        AND s.session_token=e.session_token AND s.pid='106' AND s.created_at>='2026-07-06' AND s.created_at<'2026-07-07')");
    et_check($mysql_membership === 1, 'Current MySQL collation combines case variants before TK counting');
    $path = $fixture['archive']->resolve_archive_db_path();
    $sessions = $fixture['registry']->get('landing_page_sessions');
    $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'fixture-case-pairs', 0, 12, 500, 60, $path);
    $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']);
    et_summary($fixture['config'], '2026-07-06', 1, 2);
    $run = et_finish($fixture);
    $observed = et_state($run)['daily_results']['2026-07-06']['modes']['tkzone']['metrics']['page_loaded_sessions']['raw'];
    echo json_encode(['contract_probe' => 'mysql_archive_pair_equivalence', 'mysql_tk_membership' => $mysql_membership,
        'archive_tk_membership' => $observed, 'gate_status' => $run['gate_status'], 'archived_rows' => (int) $run['archived_rows']]), "\n";
    et_check($observed === $mysql_membership && $run['gate_status'] === 'passed', 'Archive pair matching preserves current MySQL case-equivalence contract');

    // A live case-variant pair protects before archive, under native MySQL rules.
    $config = new Engagement_Test_Config(); $config->dry_run = false;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    et_full_row($source, et_engagement(1, '2026-04-23 12:00:00'));
    et_full_row($fixture['registry']->get('landing_page_sessions'), et_session(11, 1, '2026-10-12 12:00:00',
        ['landing_key' => 'FIXTURE-LANDING', 'session_token' => 'FIXTURE-1']));
    $run = et_finish($fixture);
    et_check((int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0
        && et_state($run)['counts']['session_deferred'] === 1, 'Native MySQL case-variant session protects before archival');

    // Case-tolerant membership must never weaken complete snapshot comparison.
    foreach (['user_agent', 'landing_key', 'session_token'] as $field) {
        $config = new Engagement_Test_Config(); $config->dry_run = false;
        $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
        et_full_row($source, et_engagement(1, '2026-04-23 12:00:00', ['user_agent' => 'CaseSensitive']));
        $value = ['user_agent' => 'casesensitive', 'landing_key' => 'FIXTURE-LANDING', 'session_token' => 'FIXTURE-1'][$field];
        $fixture['archive']->after_commit = function () use ($other, $source, $field, $value) {
            $other->exec('UPDATE ' . $source['source_table'] . ' SET ' . $field . '=' . $other->quote($value) . ' WHERE id=1');
        };
        $run = et_finish($fixture);
        et_check((int) $run['archived_rows'] === 1 && (int) $run['deleted_rows'] === 0
            && et_state($run)['counts']['changed_deferred'] === 1,
            'Case-only ' . $field . ' payload change blocks byte-exact delete');
    }

    // Equivalent ASCII pairs remain one membership across pages/checkpoints.
    $config = new Engagement_Test_Config(); $config->row_limit = 125;
    $fixture = et_fixture($config); $source = $fixture['registry']->get('landing_session_engagements');
    $sessions = $fixture['registry']->get('landing_page_sessions');
    et_full_row($source, et_engagement(1));
    for ($i = 1; $i <= 603; $i++) {
        et_full_row($sessions, et_session($i, 1, $i === 602 ? '2026-07-07 12:00:00' : '2026-07-06 12:00:00',
            ['landing_key' => $i === 603 ? 'different-landing' : ($i % 2 ? 'FIXTURE-LANDING' : 'fixture-landing'),
             'session_token' => $i % 3 ? 'FIXTURE-1' : 'fixture-1', 'pid' => $i === 601 ? '106' : '999']));
    }
    $mysql_pages = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$sessions['source_table']} s WHERE landing_key='fixture-landing'
        AND session_token='fixture-1' AND created_at>='2026-07-06' AND created_at<'2026-07-07'");
    $path = $fixture['archive']->resolve_archive_db_path(); $cursor = 0;
    while ($cursor < 603) {
        $page = $fixture['archive']->archive_primary_key_chunk($sessions, '2026-09-28 00:00:00', 'fixture-nocase-page-' . $cursor,
            $cursor, 603, 500, 60, $path);
        if (empty($page['success']) || $page['last_primary_key'] <= $cursor) { throw new RuntimeException('fixture_paged_archive_failed'); }
        $cursor = $page['last_primary_key'];
    }
    $wpdb->pdo->exec('DELETE FROM ' . $sessions['source_table']);
    $reader = new Kiwi_Retention_Archive_Reader($fixture['archive'], $fixture['lock'], $fixture['gate']);
    $cursor = []; $ids = [];
    do {
        $page = $reader->pair_page($sessions, $path, et_engagement(1), $cursor, 500);
        foreach ($page as $row) { $ids[] = (int) $row['id']; $cursor = ['created_at' => $row['created_at'], 'id' => (int) $row['id']]; }
    } while ($page);
    $reader->close();
    et_check($mysql_pages === 601 && $ids === range(1, 601), 'NOCASE pair keyset pages preserve all ASCII variants without duplicate or missing IDs');
    et_summary($config, '2026-07-06', 1, 2);
    $run = et_finish($fixture);
    $daily = et_state($run)['daily_results']['2026-07-06'];
    et_check($run['gate_status'] === 'passed' && $daily['modes']['main']['metrics']['page_loaded_sessions']['raw'] === 1
        && $daily['modes']['tkzone']['metrics']['page_loaded_sessions']['raw'] === 1,
        'Equivalent ASCII session pairs count once and find allowed PID after a checkpoint');
    et_check((int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0, 'ASCII-variant complete Dry-run changes no originals');

    // Document the deliberately bounded approximation, without normalizing data.
    $sqlite = new PDO('sqlite::memory:');
    foreach ([['Token-AbC', 'TOKEN-abc', true, true], ['ä', 'Ä', true, false],
        ['café', 'cafe', true, false], ['token ', 'token', true, false], ['a-b', 'ab', false, false]] as [$left, $right, $mysql_expected, $sqlite_expected]) {
        $native = $other->prepare('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_520_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_520_ci');
        $native->execute([$left, $right]);
        $limited = $sqlite->prepare('SELECT ? = ? COLLATE NOCASE'); $limited->execute([$left, $right]);
        et_check((bool) $native->fetchColumn() === $mysql_expected && (bool) $limited->fetchColumn() === $sqlite_expected,
            'Controlled NOCASE ASCII/Unicode/space boundary agrees with documented limitation');
    }
    foreach (['main', 'tkzone'] as $mode) {
        $fixture = et_fixture(new Engagement_Test_Config()); $source = $fixture['registry']->get('landing_session_engagements');
        et_full_row($source, et_engagement(1));
        et_archive_sessions($fixture, [et_session(11, 1, '2026-07-06 12:00:00',
            ['landing_key' => 'FIXTURE-LANDING', 'session_token' => 'FIXTURE-1'])]);
        et_summary($fixture['config'], '2026-07-06', 1, 2);
        $wpdb->pdo->exec('UPDATE t72_kiwi_landing_funnel_daily_' . ($mode === 'main' ? '' : 'tkzone_') . 'summary SET cta1_click_events=8');
        $run = et_finish($fixture); $modes = et_state($run)['daily_results']['2026-07-06']['modes'];
        et_check($run['gate_status'] === 'failed' && !$modes[$mode]['ok'] && $modes[$mode === 'main' ? 'tkzone' : 'main']['ok']
            && (int) $run['archived_rows'] === 0 && (int) $run['deleted_rows'] === 0,
            'NOCASE membership preserves separate ' . $mode . ' higher-deviation cleanup gate');
    }

    et_writer_field_scenario();
    foreach (['receipt', 'after'] as $boundary) { et_process_resume_scenario($database, $boundary); }
    foreach ($baseline_scenarios as $test) { $test(); }
    et_recovery_scenarios($other);
    foreach ($boundaries as $test) { $test($other); }
    foreach (['open', 'recheck', 'recovery'] as $step) { et_audit_lookup_scenario($step); }
    foreach (['open', 'locked', 'stale'] as $step) { et_scheduler_audit_scenario($step); }
    foreach (['new', 'stale', 'existing', 'terminal', 'disabled', 'repeat', 'queued', 'invalid', 'existing_disabled'] as $step) { et_source_retry_scenario($step); }
    et_version_day_scenarios();
    foreach (['target', 'insert', 'parallel', 'lease', 'lock_error'] as $step) { et_source_creation_scenario($step, $other); }
    foreach (['metadata', 'missing', 'identity'] as $step) { et_mutable_receipt_scenario($step); }
    foreach (['orphan', 'concurrent', 'existing'] as $step) { et_transient_start_scenario($step, $other); }
    foreach (['matching', 'conflict'] as $step) { et_live_session_copy_scenario($step, $other); }
    et_dispatcher_scenario();
    foreach (['existing', 'new'] as $step) { et_initial_archive_scenario($step); }
    foreach (['target', 'offday', 'live_conflict', 'archive_conflict'] as $step) { et_session_day_scenario($step); }
    foreach (['update', 'insert', 'existing'] as $step) { et_disabled_audit_scenario($step); }
    et_tk_zero_day_scenarios();
    et_health_pending_scenario();
    echo 'REAL_ENGINE_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";
} finally {
    $wpdb->query('ROLLBACK');
    $other = null;
    if (preg_match('/^codex_test_72_[a-z0-9_]+$/D', $database) === 1) { $admin->exec('DROP DATABASE ' . $database); }
}

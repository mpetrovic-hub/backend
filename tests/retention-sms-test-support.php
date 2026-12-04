<?php

foreach (['repositories/class-sms-body-variant-repository.php', 'repositories/class-sales-repository.php',
    'repositories/class-nth-event-repository.php', 'repositories/class-nth-flow-transaction-repository.php',
    'providers/nth/class-nth-premium-sms-normalizer.php', 'providers/nth/class-nth-sms-sale-evidence.php',
    'services/class-sms-body-variant-service.php'] as $file) {
    require_once ABSPATH . 'includes/' . $file;
}

class Sms_Retention_Test_Config extends Kiwi_Config
{
    public $rows = 50000;
    public $seconds = 60;
    public $root = '';
    public function get_retention_worker_row_limit(): int { return $this->rows; }
    public function get_retention_worker_time_limit_seconds(): int { return $this->seconds; }
    public function get_retention_archive_root(): string { return $this->root ?: parent::get_retention_archive_root(); }
}

class Sms_Retention_Test_Plugin extends Kiwi_Plugin
{
    private $service;
    public function __construct(Kiwi_Retention_Cleanup_Service $service) { $this->service = $service; }
    protected function build_retention_cleanup_service(): Kiwi_Retention_Cleanup_Service { return $this->service; }
    protected function log_retention_cleanup(string $message): void {}
}

class Sms_Retention_Test_Runs extends Kiwi_Retention_Cleanup_Run_Repository
{
    public $after_read;
    public function find_run_by_id(int $id): ?array
    {
        $row = parent::find_run_by_id($id);
        if ($row !== null && $this->after_read !== null) { ($this->after_read)($row); }
        return $row;
    }
}

class Sms_Retention_Test_Lock extends Kiwi_Retention_Archive_Lock
{
    public $busy_on_acquisition = 0;
    public $acquisitions = 0;
    public $injected = false;
    private $held;
    public function acquire_for_archive(string $path): array
    {
        ++$this->acquisitions;
        if ($this->acquisitions === $this->busy_on_acquisition && is_file($path . '.lock')) {
            $this->held = fopen($path . '.lock', 'rb');
            if (!flock($this->held, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Fixture archive lock unavailable'); }
            $this->injected = true;
        }
        return parent::acquire_for_archive($path);
    }
    public function release_injected(): void
    {
        if (is_resource($this->held)) { flock($this->held, LOCK_UN); fclose($this->held); }
        $this->held = null;
    }
}

function sms_test_create_tables(): void
{
    et_create_health_options();
    foreach ([new Kiwi_Sms_Body_Variant_Repository(), new Kiwi_Retention_Cleanup_Run_Repository(),
        new Kiwi_Retention_Table_Growth_Snapshot_Repository(), new Kiwi_Sales_Repository(),
        new Kiwi_Nth_Event_Repository(), new Kiwi_Nth_Flow_Transaction_Repository(),
        new Kiwi_Operational_Event_Repository(), new Kiwi_Landing_Session_Engagement_Repository()] as $repository) {
        $repository->create_table();
    }
}

function sms_test_summary_values(array $counts): array
{
    foreach (['cta1_cr'=>['cta1','assignments'], 'handoff_hidden_cr'=>['handoff_hidden','handoff_attempted'],
        'conv_cr'=>['conv','assignments'], 'conv_per_cta1_cr'=>['conv','cta1'],
        'conv_per_hidden_cr'=>['conv','handoff_hidden']] as $rate=>[$top,$bottom]) {
        $counts[$rate] = $counts[$bottom] ? round(100 * $counts[$top] / $counts[$bottom], 2) : 0;
    }
    return $counts;
}

function sms_test_worker_digest(string $root): string
{
    return hash('sha256', str_replace("\r\n", "\n", file_get_contents(rtrim($root, '/\\')
        . '/includes/services/class-retention-sms-worker.php')));
}

function sms_test_components(string $root, int $rows = 50000): array
{
    $key = Kiwi_Retention_Source_Registry::SOURCE_SMS_BODY_VARIANT_ASSIGNMENTS;
    $GLOBALS['retention_test_options']['kiwi_retention_settings'] = [$key=>[
        'enabled'=>true, 'dry_run'=>false, 'retention_days'=>90, 'tolerance_percent'=>2, 'tolerance_absolute'=>2,
    ]];
    $config = new Sms_Retention_Test_Config(); $config->root = $root; $config->rows = $rows;
    $runs = new Sms_Retention_Test_Runs();
    $lock = new Sms_Retention_Test_Lock();
    $events = new Kiwi_Operational_Event_Service();
    $gate = new Kiwi_Retention_Corruption_Safety_Gate_Coordinator($lock, $events, $runs);
    $archive = new Kiwi_Retention_Sqlite_Archive_Service($config);
    $service = new Kiwi_Retention_Cleanup_Service($config, new Kiwi_Retention_Source_Registry(), $runs,
        new Kiwi_Retention_Table_Growth_Snapshot_Repository(), $archive, null, $events, $lock, $gate);
    $plugin = new Sms_Retention_Test_Plugin($service);
    return compact('key', 'config', 'runs', 'lock', 'archive', 'plugin');
}

function sms_test_run_metadata(): ?array
{
    global $wpdb;
    return $wpdb->get_row("SELECT id,run_id,status,worker_phase,gate_status,error_code,finished_at,
        cutoff_value,target_max_primary_key,eligible_rows,archived_rows,deleted_rows,
        archive_last_primary_key,delete_last_primary_key,archive_db_path,
        OCTET_LENGTH(gate_results_json) AS state_bytes,
        SHA2(gate_results_json,256) AS state_sha256,
        JSON_UNQUOTE(JSON_EXTRACT(gate_results_json,'$.pending_archive.stage')) AS pending_stage,
        JSON_LENGTH(gate_results_json,'$.pending_archive.members') AS pending_members,
        JSON_EXTRACT(gate_results_json,'$.inventory_interrupted') AS inventory_interrupted,
        SHA2(JSON_EXTRACT(gate_results_json,'$.groups'),256) AS groups_sha256
        FROM {$wpdb->prefix}kiwi_retention_cleanup_runs WHERE source_key='sms_body_variant_assignments'
        AND dry_run=0 ORDER BY id DESC LIMIT 1");
}

function sms_test_child(array $context, string $context_path, string $code_root = ''): array
{
    $context['action'] = $context['action'] ?? 'worker';
    file_put_contents($context_path, json_encode($context, JSON_THROW_ON_ERROR));
    $environment = getenv();
    $environment['KIWI_RETENTION_TEST_DATABASE'] = $context['database'];
    if ($code_root !== '') { $environment['KIWI_RETENTION_TEST_CODE_ROOT'] = $code_root; }
    $command = [PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'),
        __DIR__ . '/retention-engagement-tests.php', '--sms-scale-child', $context_path];
    $child = proc_open($command, [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes, null, $environment);
    if (!is_resource($child)) { throw new RuntimeException('Cannot start the private SMS worker'); }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($child);
    if ($exit !== 0 || $error !== '') { throw new RuntimeException('Fresh SMS worker failed: ' . $output . $error); }
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

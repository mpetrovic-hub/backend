<?php

require_once __DIR__ . '/../tools/database/migrations/class-landing-kpi-summary-retirement-service.php';

class Kiwi_Test_Kpi_Retirement_Wpdb extends Kiwi_Test_Database_Deployment_Wpdb
{
    public $drop_failure = false;
    public $timeout_failure = false;
    public $retain_table = false;
    public $lock_lost = false;
    public $post_drop_drift = false;
    public $lock_lost_after_drop = false;

    public function get_var($statement)
    {
        $query = is_array($statement) ? $statement['query'] : $statement;
        if (strpos($query, 'SELECT IS_USED_LOCK(') === 0) {
            $this->queries[] = $query;
            return $this->lock_held && !$this->lock_lost ? 1 : 0;
        }

        return parent::get_var($statement);
    }

    public function query($sql)
    {
        $this->queries[] = $sql;
        if ($sql === 'SET SESSION lock_wait_timeout=0') {
            return $this->timeout_failure ? false : 0;
        }
        if ($sql === 'DROP TABLE `abc_kiwi_landing_kpi_summary`') {
            if ($this->drop_failure) {
                $this->last_error = 'private database error must not leak';
                return false;
            }
            if (!$this->retain_table) {
                unset($this->objects['abc_kiwi_landing_kpi_summary']);
            }
            if ($this->post_drop_drift) {
                unset($this->objects['abc_kiwi_test_table']);
            }
            if ($this->lock_lost_after_drop) {
                $this->lock_lost = true;
            }
            return 0;
        }

        throw new RuntimeException('Unexpected fixture mutation: ' . $sql);
    }
}

function kiwi_test_kpi_retirement_fixture(): array
{
    $wpdb = new Kiwi_Test_Kpi_Retirement_Wpdb();
    $wpdb->objects['abc_kiwi_test_table'] = [
        'type' => 'BASE TABLE', 'columns' => ['id', 'required_column'], 'indexes' => ['PRIMARY', 'required_index'],
    ];
    $wpdb->objects['abc_kiwi_landing_kpi_summary'] = [
        'type' => 'BASE TABLE',
        'columns' => ['id', 'created_at', 'updated_at', 'landing_key', 'service_key', 'provider_key', 'flow_key',
            'clicks', 'cta1', 'cta1_cr', 'cta2', 'cta2_cr', 'cta3', 'cta3_cr', 'conv', 'conv_cr'],
        'indexes' => ['PRIMARY', 'landing_key', 'service_key', 'provider_key', 'flow_key', 'updated_at'],
    ];
    $GLOBALS['kiwi_test_options'][Kiwi_Database_Deployment_Service::SCHEMA_VERSION_OPTION]
        = Kiwi_Database_Deployment_Service::TARGET_SCHEMA_VERSION;
    $service = new Kiwi_Landing_Kpi_Summary_Retirement_Service([], kiwi_test_database_contract(), static function (): array {
        return [];
    });

    return [$wpdb, $service];
}

kiwi_run_test('KPI retirement check is read-only and names the actual prefixed table', function (): void {
    global $wpdb;
    $previous = $wpdb;
    [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
    try {
        $before = $wpdb->objects;
        $result = $service->check();

        kiwi_assert_same(true, $result['success'], 'Expected the reviewed legacy table to be eligible for a separately authorized removal.');
        kiwi_assert_same('pending', $result['state'], 'Expected check to leave removal pending.');
        kiwi_assert_same('abc_kiwi_landing_kpi_summary', $result['table'], 'Expected the actual WordPress prefix.');
        kiwi_assert_same(false, $result['mutated'], 'Expected no schema/data mutation from check.');
        kiwi_assert_same($before, $wpdb->objects, 'Expected check to preserve every table.');
        kiwi_assert_same([], array_values(array_filter($wpdb->queries, static function ($sql): bool {
            return preg_match('/\b(?:DROP|ALTER|CREATE|INSERT|UPDATE|DELETE|GET_LOCK|RELEASE_LOCK|SET)\b/i', $sql) === 1;
        })), 'Expected check to perform read-only inspection without acquiring a lock.');
    } finally {
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement does not mistake malformed metadata for confirmed absence', function (): void {
    global $wpdb;
    $previous = $wpdb;
    try {
        foreach ([false, ''] as $unknown) {
            [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
            $wpdb->objects['abc_kiwi_landing_kpi_summary']['type'] = $unknown;
            $result = $service->check();
            kiwi_assert_same(false, $result['success'], 'Expected only a real no-row metadata result to prove absence.');
            kiwi_assert_same('unexpected_object_type', $result['error_code'], 'Expected malformed metadata to remain blocked.');
            kiwi_assert_same(null, $result['table_exists'], 'Expected unknown metadata not to claim table existence or absence.');
        }
    } finally {
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement refuses unready unknown or unreadable source states without mutation', function (): void {
    global $wpdb;
    $previous = $wpdb;
    $cases = ['schema_not_ready', 'unexpected_object_type', 'unexpected_legacy_columns',
        'table_inspection_failed', 'column_inspection_failed', 'invalid_table_name'];
    try {
        foreach ($cases as $code) {
            [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
            if ($code === 'schema_not_ready') { unset($wpdb->objects['abc_kiwi_test_table']); }
            if ($code === 'unexpected_object_type') { $wpdb->objects['abc_kiwi_landing_kpi_summary']['type'] = 'VIEW'; }
            if ($code === 'unexpected_legacy_columns') { $wpdb->objects['abc_kiwi_landing_kpi_summary']['columns'][] = 'unreviewed_business_data'; }
            if ($code === 'table_inspection_failed') { $wpdb->table_inspection_error_for = 'abc_kiwi_landing_kpi_summary'; }
            if ($code === 'column_inspection_failed') { $wpdb->column_inspection_error_for = 'abc_kiwi_landing_kpi_summary'; }
            if ($code === 'invalid_table_name') { $wpdb->prefix = 'unsafe`prefix_'; }
            $before = $wpdb->objects;

            $result = $service->apply();
            kiwi_assert_same(false, $result['success'], 'Expected refusal for ' . $code);
            kiwi_assert_same($code, $result['error_code'], 'Expected a concrete safe refusal reason.');
            kiwi_assert_same(false, $result['drop_attempted'], 'Expected no destructive attempt for ' . $code);
            kiwi_assert_same(false, $result['mutated'], 'Expected no mutation for ' . $code);
            kiwi_assert_same($before, $wpdb->objects, 'Expected every table preserved for ' . $code);
            kiwi_assert_same(false, $wpdb->lock_held, 'Expected the lock released for ' . $code);
            kiwi_assert_true(strpos(json_encode($result), 'must-not-leak') === false, 'Expected no raw database error in the result.');
        }
    } finally {
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement refuses unavailable locks and metadata-timeout setup before dropping', function (): void {
    global $wpdb;
    $previous = $wpdb;
    try {
        foreach (['lock_unavailable', 'session_lock_timeout_failed', 'lock_lost'] as $code) {
            [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
            $wpdb->lock_available = $code !== 'lock_unavailable';
            $wpdb->timeout_failure = $code === 'session_lock_timeout_failed';
            $wpdb->lock_lost = $code === 'lock_lost';
            $before = $wpdb->objects;
            $result = $service->apply();

            kiwi_assert_same($code, $result['error_code'], 'Expected the lock/connection gate to fail closed.');
            kiwi_assert_same(false, $result['drop_attempted'], 'Expected no destructive attempt.');
            kiwi_assert_same($before, $wpdb->objects, 'Expected table/data preservation.');
            kiwi_assert_same(false, $wpdb->lock_held, 'Expected no stranded deployment lock.');
        }
    } finally {
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement reports uncertain failed and incomplete irreversible steps without retry', function (): void {
    global $wpdb;
    $previous = $wpdb;
    try {
        foreach (['drop_failed', 'table_still_present', 'schema_not_ready', 'lock_lost_after_drop'] as $code) {
            [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
            $wpdb->drop_failure = $code === 'drop_failed';
            $wpdb->retain_table = $code === 'table_still_present';
            $wpdb->post_drop_drift = $code === 'schema_not_ready';
            $wpdb->lock_lost_after_drop = $code === 'lock_lost_after_drop';
            $result = $service->apply();

            kiwi_assert_same(false, $result['success'], 'Expected no success for ' . $code);
            kiwi_assert_same($code, $result['error_code'], 'Expected the actual failed postcondition.');
            kiwi_assert_same(true, $result['drop_attempted'], 'Expected the destructive attempt to remain visible.');
            kiwi_assert_same($code === 'drop_failed' ? null : true, $result['mutated'], 'Expected unknown acknowledgement to remain unknown.');
            kiwi_assert_same(1, count(array_filter($wpdb->queries, static function ($sql): bool {
                return strpos($sql, 'DROP TABLE ') === 0;
            })), 'Expected no automatic retry, restore or table recreation.');
            kiwi_assert_same(false, $wpdb->lock_held, 'Expected the deployment lock released.');
            kiwi_assert_true(strpos(json_encode($result), 'private database error') === false, 'Expected a safe error code instead of raw database text.');
        }
    } finally {
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement CLI check uses the existing early WordPress lifecycle', function (): void {
    global $wpdb;
    require_once __DIR__ . '/../tools/database/migrations/landing-kpi-summary-retirement.php';
    $previous = $wpdb;
    [$wpdb] = kiwi_test_kpi_retirement_fixture();
    try {
        $registered = WP_CLI::$commands['kiwi database migration landing-kpi-summary-retirement check'] ?? [];
        kiwi_assert_same('before_wp_load', $registered['args']['when'] ?? '', 'Expected the external lifecycle before normal WordPress load.');
        kiwi_assert_true(is_callable($registered['callable'] ?? null), 'Expected the check command to be callable.');
        WP_CLI::reset_runtime();
        kiwi_test_expect_cli_halt(static function () use ($registered): void {
            call_user_func($registered['callable'], [], []);
        }, 1);
        // The small unit fixture intentionally lacks the full canonical installation.
        $result = json_decode(WP_CLI::$lines[0] ?? '', true);
        kiwi_assert_same('check', $result['mode'] ?? '', 'Expected the public check mode, not a generic schema apply.');
        kiwi_assert_same('schema_not_ready', $result['error_code'] ?? '', 'Expected incomplete full schema to block removal.');
        kiwi_assert_same(1, WP_CLI::$runner->load_wordpress_calls, 'Expected one real runner load.');
        kiwi_assert_same(0, did_action('init'), 'Expected an explicit halt before normal init.');
        kiwi_assert_same(false, WP_CLI::$runner->continued_to_init, 'Expected no web/cron init side effects.');
    } finally {
        WP_CLI::reset_runtime();
        $wpdb = $previous;
    }
});

kiwi_run_test('KPI retirement apply removes only its old table and repeats without another drop', function (): void {
    global $wpdb;
    $previous = $wpdb;
    [$wpdb, $service] = kiwi_test_kpi_retirement_fixture();
    try {
        $wpdb->objects['other_kiwi_landing_kpi_summary'] = ['unrelated_data' => [40, 11]];
        $remaining = $wpdb->objects;
        unset($remaining['abc_kiwi_landing_kpi_summary']);
        $options = $GLOBALS['kiwi_test_options'];

        $first = $service->apply();
        kiwi_assert_same(true, $first['success'], 'Expected the separate removal to succeed.');
        kiwi_assert_same('removed', $first['state'], 'Expected absence after the destructive step.');
        kiwi_assert_same(true, $first['mutated'], 'Expected a confirmed first removal.');
        kiwi_assert_same(false, $first['table_exists'], 'Expected verified absence.');
        kiwi_assert_same($remaining, $wpdb->objects, 'Expected every other object and its data to remain unchanged.');
        kiwi_assert_same($options, $GLOBALS['kiwi_test_options'], 'Expected no schema-version/data rewrite.');
        kiwi_assert_same(false, $wpdb->lock_held, 'Expected the deployment lock to be released.');

        $repeat = $service->apply();
        kiwi_assert_same(true, $repeat['success'], 'Expected an already-removed table to remain a successful no-op.');
        kiwi_assert_same(true, $repeat['no_op'], 'Expected no repeated destructive step.');
        kiwi_assert_same(false, $repeat['mutated'], 'Expected no mutation on a repeated apply.');
        kiwi_assert_same(1, count(array_filter($wpdb->queries, static function ($sql): bool {
            return strpos($sql, 'DROP TABLE ') === 0;
        })), 'Expected exactly one DROP, never a data transfer or archive.');
    } finally {
        $wpdb = $previous;
    }
});

<?php

require_once __DIR__ . '/retention-sms-test-support.php';
foreach (['providers/nth/class-nth-client.php', 'repositories/class-click-attribution-repository.php',
    'services/class-affiliate-postback-dispatcher.php', 'services/class-conversion-attribution-resolver.php',
    'services/class-shared-sales-recorder.php', 'services/class-nth-fr-one-off-service.php'] as $file) {
    require_once ABSPATH . 'includes/' . $file;
}

$config = new class(sys_get_temp_dir() . '/kiwi-sms-late-sale-' . bin2hex(random_bytes(8))) extends Kiwi_Config {
    public function __construct(private string $root) {}
    public function get_retention_archive_root(): string { return $this->root; }
    public function get_nth_services(): array
    {
        return ['nth_fr_one_off_jplay' => [
            'country' => 'FR', 'flow' => 'one-off', 'shortcode' => '84072', 'keyword' => 'JPLAY*',
            'price' => 450, 'currency' => 'EUR', 'operator_nwc_map' => ['20801' => '20801'],
            'mt_message_template' => 'Local fixture {keyword}',
        ]];
    }
};

$variants = new Kiwi_Sms_Body_Variant_Repository();
$runs = new Kiwi_Retention_Cleanup_Run_Repository();
$sales = new Kiwi_Sales_Repository();
$events = new Kiwi_Nth_Event_Repository();
$flows = new Kiwi_Nth_Flow_Transaction_Repository();
$clicks = new Kiwi_Click_Attribution_Repository();
foreach ([$variants, $runs, $sales, $events, $flows, new Kiwi_Operational_Event_Repository()] as $repository) {
    $repository->create_table();
}
$wpdb->pdo->exec('CREATE TABLE ' . $wpdb->prefix . 'kiwi_click_attributions (
    id BIGINT PRIMARY KEY, tracking_token VARCHAR(100), transaction_id VARCHAR(120), service_key VARCHAR(100),
    provider_key VARCHAR(50), sale_reference VARCHAR(100), transaction_ref VARCHAR(150),
    message_ref VARCHAR(150), session_ref VARCHAR(150), external_ref VARCHAR(150)
)');

$archive = new Kiwi_Retention_Sqlite_Archive_Service($config);
$source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
$table = $source['source_table'];
$service_key = 'nth_fr_one_off_jplay';
$previous_time = $GLOBALS['engagement_test_now'];
try {
    $originals = [];
    foreach (['Earlier', 'Recent', 'Live', 'NoReceipt', 'Gone'] as $kind) {
        $GLOBALS['engagement_test_now'] = $kind === 'Live' ? '2026-10-12 12:00:00' : '2025-01-03 12:00:00';
        $originals[$kind] = $variants->insert_if_new([
            'landing_key' => 'lp-late-sale', 'service_key' => $service_key, 'provider_key' => 'nth',
            'variant_key' => 'bare_id', 'allocation_version' => 'fixture-' . $kind,
            'visible_token' => $kind . '230', 'transaction_id' => 'txn_fixture_' . $kind . '_230',
        ])['row'];
    }
    $GLOBALS['engagement_test_now'] = $previous_time;
    $new_path = $archive->resolve_archive_db_path();
    $previous_path = dirname($new_path) . DIRECTORY_SEPARATOR . Kiwi_Retention_Archive_Name::build('2025');
    foreach (['Earlier' => $previous_path, 'Recent' => $new_path, 'NoReceipt' => $new_path, 'Gone' => $new_path] as $kind => $path) {
        $row = $originals[$kind];
        $batch = 'late-sale-' . $kind;
        $archive->archive_snapshot_batch($source, [$row], '2026-09-14 00:00:00', $batch, $path);
        $wpdb->pdo->prepare('DELETE FROM ' . $table . ' WHERE id=?')->execute([$row['id']]);
        $audit = ['archive_scan_cursor' => (int) $row['id']];
        if ($kind === 'Earlier') {
            $audit = ['deleted_batches' => [[
                'batch_id' => $batch, 'ids' => [(int) $row['id']],
                'group' => array_intersect_key($row, array_flip(Kiwi_Sms_Body_Variant_Repository::SUMMARY_GROUP_COLUMNS)),
            ]]];
        }
        $runs->create_run(['run_id' => $batch, 'source_key' => $source['source_key'], 'source_table' => $table,
            'status' => 'completed', 'enabled' => 1, 'dry_run' => 0, 'deleted_rows' => 1,
            'archive_db_path' => $path, 'gate_status' => $kind === 'Earlier' ? 'passed' : 'not_required',
            'gate_results_json' => $audit]);
    }
    $sqlite = new PDO('sqlite:' . $new_path);
    $sqlite->prepare('DELETE FROM archive_batch_rows WHERE source_pk IN (?,?)')
        ->execute([$originals['NoReceipt']['id'], $originals['Gone']['id']]);
    $sqlite->prepare('DELETE FROM "' . $table . '" WHERE _source_pk=?')->execute([$originals['Gone']['id']]);
    $sqlite = null;

    // The usual lookup must work even when MySQL cannot read either generation's retained reports.
    $audit_table = $runs->get_table_name();
    $wpdb->pdo->exec("RENAME TABLE {$audit_table} TO {$audit_table}_unavailable");
    $before_audit_reads = $wpdb->retention_run_audit_reads;
    $summary_table = $wpdb->prefix . 'kiwi_sms_body_variant_summary';
    $wpdb->pdo->exec("CREATE TRIGGER reject_late_sale_summary BEFORE UPDATE ON {$summary_table} FOR EACH ROW
        BEGIN IF NEW.allocation_version = 'fixture-Live' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture conversion update failed';
        END IF; END");

    $lookup = new Kiwi_Sms_Body_Variant_Service($config, $variants);
    $client = new class($config) extends Kiwi_Nth_Client {
        public int $submissions = 0;
        public function submit_message(string $service_key, array $transaction): array
        {
            $id = 'local-sms-' . ++$this->submissions;
            return ['success' => true, 'status_code' => 200, 'request' => [], 'error' => '',
                'body' => '<res><resultCode>100</resultCode><messageId>' . $id . '</messageId></res>'];
        }
    };
    $postbacks = new class($config) extends Kiwi_Affiliate_Postback_Dispatcher {
        public function dispatch(array $attribution, array $conversion = []): array
        {
            throw new RuntimeException('Unexpected postback dispatch in a no-click fixture');
        }
    };
    $nth = new Kiwi_Nth_Fr_One_Off_Service($config, new Kiwi_Nth_Premium_Sms_Normalizer($config),
        $client, $events, $flows, new Kiwi_Shared_Sales_Recorder($sales),
        new Kiwi_Conversion_Attribution_Resolver($clicks, $postbacks), null, $lookup);

    $cases = [
        'earlier archived original' => ['Earlier230', ['found', 'archive'], $originals['Earlier']['transaction_id'], true],
        'recently archived original' => ['Recent230', ['found', 'archive'], $originals['Recent']['transaction_id'], true],
        'live original' => ['Live230', ['found', 'mysql'], $originals['Live']['transaction_id'], true],
        'unknown code' => ['Unknown230', ['not_found', null], null, true],
        'missing receipt' => ['NoReceipt230', ['read_error', 'archive'], null, true],
        'missing row and receipt' => ['Gone230', ['not_found', null], null, true],
        'negative terminal confirmation' => ['UnknownNegative230', ['not_found', null], null, false],
    ];
    foreach ($cases as $name => [$code, $expected_lookup, $expected_transaction, $confirmed]) {
        $result = $lookup->resolve_assignment_from_visible_token($code);
        et_check([$result['status'], $result['source'] ?? null] === $expected_lookup, "Lookup outcome: {$name}");
        $mo = $nth->handle_inbound_mo($service_key, ['Encrypted_MSISDN' => 'local-subscriber-' . $code,
            'Business_Number' => '84072', 'Message' => 'JPLAY+' . $code, 'keyword' => 'JPLAY',
            'NWC' => '20801', 'request_id' => 'local-session-' . $code]);
        $sale_reference = $mo['transaction']['sale_reference'] ?? '';
        et_check($mo['success'] && $sale_reference !== '' && $sales->find_by_sale_reference($sale_reference) === null,
            "The simulated submit creates a transaction before any Sale: {$name}");

        $report = ['message_id' => $mo['transaction']['external_message_id'], 'report_id' => 'local-report-' . $code,
            'shortcode' => '84072', 'keyword' => 'JPLAY', 'status' => $confirmed ? 'delivered' : 'failed'];
        $wpdb->last_failure_code = 0;
        $confirmation = $nth->handle_notification($service_key, $report);
        $saved = $sales->find_by_sale_reference($sale_reference);
        if ($confirmed) {
            $transaction = $saved['transaction_id'] ?? '';
            et_check($confirmation['success'] && (int) ($saved['id'] ?? 0) > 0 && $saved['status'] === 'completed'
                && ($expected_transaction !== null ? $transaction === $expected_transaction
                    : preg_match('/^txn_[0-9a-f]{32}$/D', $transaction) === 1)
                && ($confirmation['attribution']['reason'] ?? '') === 'attribution_not_found',
                "The confirmed Sale is stored with the expected transaction and no click: {$name}");
        } else {
            et_check(!$confirmation['success'] && $confirmation['message'] === 'failed' && $saved === null,
                'A terminal rejection creates no Sale');
        }
        if ($name === 'live original') {
            et_check($wpdb->last_failure_code === 1644
                && (int) $wpdb->get_var("SELECT conv FROM {$summary_table} WHERE allocation_version='fixture-Live'") === 0,
                'A real rejected post-sale summary update leaves the live original Sale committed');
        }

        $nth->handle_notification($service_key, $report);
        $report['report_id'] .= '-reissued';
        $nth->handle_notification($service_key, $report);
        et_check(($sales->find_by_sale_reference($sale_reference)['id'] ?? null) === ($saved['id'] ?? null),
            "Repeated and reissued responses preserve the Sale outcome: {$name}");
    }
    $stored = $wpdb->get_results('SELECT sale_reference,transaction_id FROM ' . $sales->get_table_name_for_schema());
    et_check(count($stored) === 6 && count(array_unique(array_column($stored, 'transaction_id'))) === 6
        && count(array_unique(array_column($stored, 'sale_reference'))) === 6,
        'Exactly six distinct Sales, transaction IDs and sale references remain in MariaDB');
    et_check($client->submissions === 7 && $wpdb->retention_run_audit_reads === $before_audit_reads,
        'Seven submissions reached only the simulated NTH transport, with no reads of the MySQL cleanup-run table');
} finally {
    $GLOBALS['engagement_test_now'] = $previous_time;
    foreach (glob($archive->get_archive_directory() . '/*') ?: [] as $file) { unlink($file); }
    if (is_dir($archive->get_archive_directory())) { rmdir($archive->get_archive_directory()); }
    if (is_dir($config->get_retention_archive_root())) { rmdir($config->get_retention_archive_root()); }
}

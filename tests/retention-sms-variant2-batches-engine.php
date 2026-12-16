<?php

$f = et_sms_batch_fixture(true);
foreach ([2, 4, 6, 8] as $id) { et_sms_batch_insert($f, $id, $f['passed_group']); }
et_sms_batch_insert($f, 9, $f['passed_group'], '2026-07-14 00:00:00');
et_sms_batch_insert($f, 501, $f['passed_group']);
$before_write = null;
$audit = $f['repo']->get_table_name();
$f['archive']->before_commit = static function () use ($other, $audit, &$before_write): void {
    $before_write = $other->query("SELECT * FROM {$audit}")->fetch(PDO::FETCH_ASSOC);
};
$f['archive']->after_commit = static function () use ($f): void {
    $f['archive']->after_commit = null;
    throw new RuntimeException('fixture_lost_sqlite_commit_ack');
};
$initial = et_sms_batch_step($f, 4);
et_check($initial['status'] === 'failed' && $before_write
    && (int) $before_write['archived_rows'] === 0 && (int) $before_write['deleted_rows'] === 0
    && array_keys(et_state($before_write)['pending_archive']['members']) === [2, 4, 6, 8],
    'Variant 2 durably plans the ordered set of IDs before SQLite writes');
et_sms_batch_insert($f, 3, $f['passed_group']);
$f['archive']->before_commit = static function (): void {
    throw new RuntimeException('fixture_unexpected_rewrite_after_sqlite_commit');
};
$recovered = et_sms_batch_step($f, 1);
$run = $f['repo']->find_run_by_id($f['run_id']);
et_check($recovered['status'] === 'more' && (int) $run['archived_rows'] === 1
    && (int) $run['archive_last_primary_key'] === 2 && (int) $run['deleted_rows'] === 0,
    'A resumed smaller budget confirms the first saved copy without writing again or deleting');
$done = et_sms_batch_complete($f, 1);
$state = et_state($done);
$remaining = $other->query('SELECT id FROM ' . $f['source']['source_table'] . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$archive = new PDO('sqlite:' . $f['path']);
$proofs = $archive->query('SELECT source_pk FROM archive_batch_rows ORDER BY source_pk')->fetchAll(PDO::FETCH_COLUMN);
et_check((int) $done['archived_rows'] === 4 && (int) $done['archive_inserted_rows'] === 4 && (int) $done['deleted_rows'] === 4
    && !isset($state['pending_archive'], $state['deleted_batches']) && $state['archive_scan_cursor'] === 8
    && array_map('intval', $remaining) === [3, 9, 501] && array_map('intval', $proofs) === [2, 4, 6, 8],
    'Only the four fixed IDs count and their completed SQLite receipts outlive the package');
$archive = null;

function et_sms_variant2_packet(): array
{
    $fixture = et_sms_batch_fixture(true);
    foreach (range(3, 347, 2) as $id) { et_sms_batch_insert($fixture, $id, $fixture['passed_group']); }
    et_check(et_sms_batch_step($fixture, 173)['status'] === 'more', 'A 173-row variant 2 packet can be confirmed');
    return $fixture;
}

function et_sms_variant2_live(PDO $observer, array $fixture): array
{
    $rows = $observer->query('SELECT id FROM ' . $fixture['source']['source_table'] . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

foreach (['membership', 'tagged-copy', 'tagged-copy-only-batch'] as $remaining_proof) {
    $f = et_sms_batch_fixture(true);
    $first = et_sms_batch_insert($f, 2, $f['passed_group']);
    foreach ([4, 6, 8] as $id) { et_sms_batch_insert($f, $id, $f['passed_group']); }
    if ($remaining_proof !== 'tagged-copy-only-batch') {
        $older = ['id'=>100, 'transaction_id'=>'older_tx_100', 'visible_token'=>'older_sms_100'] + $first;
        $f['archive']->archive_snapshot_batch($f['source'], [$older], '2026-07-14 00:00:00', 'prior-edition', $f['path']);
    }
    $f['archive']->after_commit = static function (): void {
        throw new RuntimeException('fixture_lost_sqlite_commit_ack');
    };
    et_check(et_sms_batch_step($f, 4)['status'] === 'failed', 'The fixture loses the acknowledgement of a committed copy');
    $f['archive']->after_commit = null;
    $run = $f['repo']->find_run_by_id($f['run_id']);
    $batch = $run['archive_batch_id'];
    $archive = new PDO('sqlite:' . $f['path']);
    $archive->prepare('DELETE FROM archive_batches WHERE archive_batch_id=?')->execute([$batch]);
    $archive->exec('DELETE FROM ' . $f['source']['source_table'] . ' WHERE _source_pk=2');
    if ($remaining_proof !== 'membership') {
        $archive->prepare('DELETE FROM archive_batch_rows WHERE archive_batch_id=?')->execute([$batch]);
    }
    $archive = null;
    $corrupted_bytes = hash_file('sha256', $f['path']);
    $blocked = et_sms_batch_step($f, 1);
    $returned = $f['repo']->find_run_by_id($f['run_id']);
    $archive = new PDO('sqlite:' . $f['path']);
    $binding = $archive->prepare('SELECT 1 FROM archive_batches WHERE archive_batch_id=?');
    $binding->execute([$batch]);
    $first_payload = $archive->query('SELECT 1 FROM ' . $f['source']['source_table'] . ' WHERE _source_pk=2');
    $pending = et_state($returned)['pending_archive'];
    et_check($blocked === ['status'=>'failed', 'reason'=>'sms_archive_receipt_invalid']
        && hash_file('sha256', $f['path']) === $corrupted_bytes
        && $binding->fetchColumn() === false && $first_payload->fetchColumn() === false
        && $pending === et_state($run)['pending_archive'] && array_keys($pending['members']) === [2, 4, 6, 8]
        && (int) $returned['archived_rows'] === 0 && (int) $returned['deleted_rows'] === 0
        && et_sms_variant2_live($other, $f) === [2, 4, 6, 8],
        "Orphaned {$remaining_proof} prevents any archive rewrite after losing copy acknowledgement, even beyond the next ID");
    $binding = $first_payload = $archive = null;
}

foreach (['receipt', 'payload'] as $missing) {
    $f = et_sms_variant2_packet();
    et_check(et_sms_batch_step($f, 50)['status'] === 'more', 'Fifty of 173 confirmed copies can be deleted in a smaller callback');
    $run = $f['repo']->find_run_by_id($f['run_id']);
    $state = et_state($run);
    $archive = new PDO('sqlite:' . $f['path']);
    $archive->exec($missing === 'receipt' ? 'DELETE FROM archive_batch_rows WHERE source_pk=347'
        : 'DELETE FROM ' . $f['source']['source_table'] . ' WHERE _source_pk=347');
    $archive = null;
    $blocked = et_sms_batch_step($f, 20);
    $retained = $f['repo']->find_run_by_id($f['run_id']);
    et_check($blocked === ['status'=>'failed', 'reason'=>'sms_archive_receipt_invalid']
        && (int) $retained['archived_rows'] === 173 && (int) $retained['deleted_rows'] === 50
        && array_keys($state['pending_archive']['members']) === range(103, 347, 2)
        && array_keys($state['pending_archive']['hashes']) === range(103, 347, 2)
        && !isset($state['pending_archive']['counted']) && $retained['gate_results_json'] === $run['gate_results_json']
        && et_sms_variant2_live($other, $f) === range(103, 347, 2),
        "A missing later {$missing} blocks the entire open package even when the next callback is limited to 20 IDs");
}

final class Sms_Variant2_Batch_Test_Pdo extends PDO
{
    public $after_statement;

    public function exec(string $statement): int|false
    {
        $count = parent::exec($statement);
        return $this->after_statement === null ? $count : ($this->after_statement)($statement, $count);
    }
}

$f = et_sms_variant2_packet();
$copied = $f['repo']->find_run_by_id($f['run_id']);
$state = et_state($copied);
$table = $f['source']['source_table'];
$audit = $f['repo']->get_table_name();
et_check((int) $copied['archived_rows'] === 173 && (int) $copied['deleted_rows'] === 0
    && (int) $copied['archive_last_primary_key'] === 347 && count($state['pending_archive']['hashes']) === 173
    && (int) $other->query("SELECT COUNT(*) FROM {$audit}")->fetchColumn() === 1
    && et_sms_variant2_live($other, $f) === range(3, 347, 2),
    'After confirming SQLite copies the separate readback is 173 archived, 0 deleted, one run and all protected originals');

$held = $f['lock']->acquire_for_archive($f['path'])['handle'];
$locked = et_sms_batch_step($f, 50);
$f['lock']->release($held);
et_check($locked['status'] === 'wait' && $f['repo']->find_run_by_id($f['run_id'])['gate_results_json'] === $copied['gate_results_json']
    && et_sms_variant2_live($other, $f) === range(3, 347, 2),
    'An archive lock preserves all 173 originals and the confirmed open package for another invocation');

$pdo = new Sms_Variant2_Batch_Test_Pdo($settings['dsn'] . ';dbname=' . $database, $settings['username'], $settings['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$wpdb->pdo = $pdo;
$pdo->after_statement = static fn(string $sql, int|false $count): int|false => $sql === 'START TRANSACTION' ? false : $count;
$no_start_ack = et_sms_batch_step($f, 50);
et_check($no_start_ack['status'] === 'failed' && (int) $pdo->query('SELECT @@session.in_transaction')->fetchColumn() === 0
    && et_sms_variant2_live($other, $f) === range(3, 347, 2),
    'An unacknowledged MariaDB transaction start is rolled back without touching any original');

$pdo->after_statement = static fn(string $sql, int|false $count): int|false =>
    str_starts_with($sql, "DELETE FROM {$table}") ? $count - 1 : $count;
$short_delete = et_sms_batch_step($f, 50);
et_check(($short_delete['reason'] ?? '') === 'sms_archive_delete_count_mismatch'
    && et_sms_variant2_live($other, $f) === range(3, 347, 2)
    && $f['repo']->find_run_by_id($f['run_id'])['gate_results_json'] === $copied['gate_results_json'],
    'A reported short DELETE rolls back the rows and preserves the exact pending state');

$pdo->after_statement = null;
$lost_connection_id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
$pdo->after_statement = static function (string $sql, int|false $count) use ($table, $other, $lost_connection_id, $settings, $database): int|false {
    if (str_starts_with($sql, "DELETE FROM {$table}")) {
        global $wpdb;
        $other->exec('KILL CONNECTION ' . $lost_connection_id);
        $wpdb->pdo = et_connection($settings, $database);
    }
    return $count;
};
$disconnected = et_sms_batch_step($f, 50);
et_check($disconnected['status'] === 'failed' && (int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $lost_connection_id
    && $f['repo']->find_run_by_id($f['run_id'])['gate_results_json'] === $copied['gate_results_json']
    && et_sms_variant2_live($other, $f) === range(3, 347, 2),
    'A real connection loss after DELETE rolls back its changes and a reconnect cannot confirm its checkpoint');

$other->exec("CREATE TRIGGER refuse_variant2_progress BEFORE UPDATE ON {$audit} FOR EACH ROW
    BEGIN IF NEW.deleted_rows > OLD.deleted_rows THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='local fixture'; END IF; END");
try {
    $failed_checkpoint = et_sms_batch_step($f, 50);
    et_check($failed_checkpoint['status'] === 'failed'
        && (int) $f['repo']->find_run_by_id($f['run_id'])['deleted_rows'] === 0
        && $f['repo']->find_run_by_id($f['run_id'])['gate_results_json'] === $copied['gate_results_json']
        && et_sms_variant2_live($other, $f) === range(3, 347, 2),
        'A real failure storing the checkpoint after DELETE rolls back all 50 unconfirmed deletions');
} finally {
    $other->exec('DROP TRIGGER refuse_variant2_progress');
}

$pdo = new Sms_Variant2_Batch_Test_Pdo($settings['dsn'] . ';dbname=' . $database, $settings['username'], $settings['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$wpdb->pdo = $pdo;
$pdo->after_statement = static fn(string $sql, int|false $count): int|false => $sql === 'COMMIT' ? false : $count;
$unacknowledged = et_sms_batch_step($f, 50);
$pdo->after_statement = null;
$partial = $other->query("SELECT * FROM {$audit}")->fetch(PDO::FETCH_ASSOC);
$state = et_state($partial);
et_check(($unacknowledged['reason'] ?? '') === 'sms_archive_delete_commit_unknown'
    && (int) $partial['archived_rows'] === 173 && (int) $partial['deleted_rows'] === 50
    && (int) $partial['delete_last_primary_key'] === 101
    && array_keys($state['pending_archive']['members']) === range(103, 347, 2)
    && array_keys($state['pending_archive']['hashes']) === range(103, 347, 2)
    && et_sms_variant2_live($other, $f) === range(103, 347, 2),
    'An unacknowledged real COMMIT leaves exactly 50 committed deletions and 123 open IDs with proofs');

$stale = et_sms_batch_step($f, 50, $copied);
et_check(($stale['reason'] ?? '') === 'sms_archive_audit_readback_failed'
    && $f['repo']->find_run_by_id($f['run_id'])['gate_results_json'] === $partial['gate_results_json']
    && et_sms_variant2_live($other, $f) === range(103, 347, 2),
    'A caller holding an older checkpoint cannot repeat a DELETE or overwrite its confirmed successor');

$other->exec("UPDATE {$table} SET raw_context='replacement payload' WHERE id=103");
$recopy = et_sms_batch_step($f, 20);
$requested = $f['repo']->find_run_by_id($f['run_id']);
et_check(($recopy['reason'] ?? '') === 'sms_archive_recopy_required'
    && $requested['archive_batch_id'] !== $partial['archive_batch_id'] && (int) $requested['archived_rows'] === 173
    && (int) $requested['deleted_rows'] === 50 && et_sms_variant2_live($other, $f) === range(103, 347, 2),
    'A changed MySQL original cannot be removed against the earlier verified copy');

$done = et_sms_batch_complete($f, 20);
$final_state = et_state($done);
$archived = new PDO('sqlite:' . $f['path']);
$proofs = $archived->query("SELECT DISTINCT s._source_pk FROM {$table} s JOIN archive_batch_rows r
    ON s._archive_batch_id=r.archive_batch_id AND s._source_pk=r.source_pk ORDER BY s._source_pk")->fetchAll(PDO::FETCH_COLUMN);
et_check((int) $done['archived_rows'] === 173 && (int) $done['archive_inserted_rows'] === 173
    && (int) $done['deleted_rows'] === 173 && $final_state['archive_scan_cursor'] === 347
    && !isset($final_state['pending_archive'], $final_state['deleted_batches']) && et_sms_variant2_live($other, $f) === []
    && $archived->query("SELECT raw_context FROM {$table} WHERE _source_pk=103")->fetchColumn() === 'replacement payload'
    && array_map('intval', $proofs) === range(3, 347, 2),
    'The resumed replacement confirms the latest payload, retains every SQLite receipt and counts each initial ID exactly once');
$archived = null;

$f = et_sms_batch_fixture(true);
$existing = et_sms_batch_insert($f, 5, $f['passed_group']);
$f['archive']->archive_snapshot_batch($f['source'], [$existing], '2026-07-14 00:00:00', 'prior-edition', $f['path']);
$done = et_sms_batch_complete($f);
$archived = new PDO('sqlite:' . $f['path']);
$batch_ids = $archived->query('SELECT archive_batch_id FROM archive_batch_rows WHERE source_pk=5 ORDER BY archive_batch_id')
    ->fetchAll(PDO::FETCH_COLUMN);
et_check((int) $done['archived_rows'] === 1 && (int) $done['archive_inserted_rows'] === 0
    && (int) $done['archive_duplicate_rows'] === 1 && (int) $done['deleted_rows'] === 1
    && (int) $done['delete_batches'] === 1 && in_array('prior-edition', $batch_ids, true)
    && in_array($done['archive_batch_id'], $batch_ids, true) && count($batch_ids) === 2,
    'An existing archive ID counts once in the new run as a duplicate, retaining its earlier receipt');
$archived = null;
echo 'SMS_VARIANT2_BATCH_TESTS_PASSED ', $GLOBALS['et_checks'], "\n";

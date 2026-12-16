<?php

if (!defined('ABSPATH')) {
    exit;
}

class Kiwi_Sms_Body_Variant_Service
{
    public const DELETED_ORIGINAL_UNAVAILABLE = 'sms_deleted_original_unavailable';

    private $config;
    private $repository;
    private $archive_reader;
    private $deletions;
    private $complete_archive_proof;

    public function __construct(
        Kiwi_Config $config,
        Kiwi_Sms_Body_Variant_Repository $repository,
        ?Kiwi_Retention_Archive_Reader $archive_reader = null,
        ?Kiwi_Retention_Sms_Deletion_Evidence $deletions = null
    ) {
        $this->config = $config;
        $this->repository = $repository;
        $this->archive_reader = $archive_reader;
        $this->deletions = $deletions;
    }

    public function build_variant_body(
        string $keyword,
        string $shortcode,
        array $landing_page,
        array $service,
        ?array $attribution,
        ?array $allocation = null
    ): ?array {
        $transaction_id = $this->sanitize_token((string) (($attribution['transaction_id'] ?? '')), 120);

        if ($transaction_id === '' || !$this->is_enabled_for_landing($landing_page, $service)) {
            return null;
        }

        $keyword = $this->normalize_keyword_seed($keyword);
        $shortcode = $this->sanitize_token($shortcode, 50);

        if ($keyword === '' || $shortcode === '') {
            return null;
        }

        $existing = $this->repository->find_by_transaction_id($transaction_id);

        if (is_array($existing)) {
            $body = trim((string) ($existing['sms_body'] ?? ''));

            if ($body !== '') {
                return [
                    'body' => $body,
                    'assignment' => $existing,
                ];
            }
        }

        $entry = $this->resolve_allocation($transaction_id, $allocation);

        if ($entry === null) {
            return null;
        }

        $variant_key = $entry['variant_key'];
        $seed = $entry['seed'];
        $visible_token = $this->build_visible_token($transaction_id, $variant_key, $seed);
        $body = $keyword . ' ' . $visible_token;
        $result = $this->repository->insert_if_new([
            'landing_key' => (string) ($landing_page['key'] ?? ''),
            'service_key' => (string) ($landing_page['service_key'] ?? ($service['service_key'] ?? '')),
            'provider_key' => (string) ($landing_page['provider'] ?? ($service['provider'] ?? '')),
            'flow_key' => (string) ($landing_page['flow'] ?? ($service['flow'] ?? '')),
            'country' => (string) ($landing_page['country'] ?? ($service['country'] ?? '')),
            'keyword' => $keyword,
            'shortcode' => $shortcode,
            'pid' => (string) ($attribution['pid'] ?? ''),
            'click_id' => (string) ($attribution['click_id'] ?? ''),
            'session_token' => (string) ($attribution['session_ref'] ?? ''),
            'transaction_id' => $transaction_id,
            'visible_token' => $visible_token,
            'variant_key' => $variant_key,
            'seed' => $seed,
            'allocation_version' => $entry['allocation_version'],
            'sms_body' => $body,
            'raw_context' => [
                'source' => 'primary_cta',
            ],
        ]);

        if (!is_array($result['row'] ?? null)) {
            return null;
        }

        return [
            'body' => trim((string) ($result['row']['sms_body'] ?? $body)),
            'assignment' => $result['row'],
        ];
    }

    public function resolve_transaction_id_from_visible_token(string $visible_token): string
    {
        $result = $this->resolve_assignment_from_visible_token($visible_token);
        return (string) ($result['assignment']['transaction_id'] ?? '');
    }

    /** A failed read must remain distinguishable from a successful lookup without a match. */
    public function resolve_assignment_from_visible_token(string $visible_token): array
    {
        return $this->resolve_assignment('visible_token', $visible_token);
    }

    public function resolve_assignment_from_transaction_id(string $transaction_id): array
    {
        return $this->resolve_assignment('transaction_id', $transaction_id);
    }

    /** Narrow the indexed ASCII candidates using the original MySQL column's equality rules. */
    public static function original_code_matcher(array $source, string $column, string $code): callable
    {
        $comparison = null;
        $wanted = null;
        return static function (string $candidate) use ($source, $column, $code, &$comparison, &$wanted): bool {
            if ($candidate === $code) { return true; }
            if (strcasecmp($candidate, $code) !== 0) { return false; }
            $comparison ??= Kiwi_Mysql_Text_Comparison::for_columns($source['source_table'], [$column]);
            $wanted ??= $comparison->key([$column => $code]);
            return $comparison->key([$column => $candidate]) === $wanted;
        };
    }

    private function resolve_assignment(string $column, string $code): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,140}$/D', $code) !== 1) {
            return ['status' => 'not_found'];
        }
        try {
            $rows = $column === 'visible_token'
                ? $this->repository->find_visible_token_matches($code)
                : $this->repository->find_transaction_id_matches($code);
        } catch (Throwable $error) {
            return ['status' => 'read_error', 'source' => 'mysql'];
        }
        if ($rows) {
            return $this->assignment_lookup_result($rows, 'mysql');
        }
        $source = Kiwi_Retention_Source_Registry::sms_body_variant_assignments();
        $reader = $this->archive_reader ?? new Kiwi_Retention_Archive_Reader(new Kiwi_Retention_Sqlite_Archive_Service($this->config));
        $matches_code = self::original_code_matcher($source, $column, $code);
        $comparison_failed = false;
        $accept = static function (string $candidate) use ($matches_code, &$comparison_failed): bool {
            try { return $matches_code($candidate); }
            catch (Throwable $error) { $comparison_failed = true; throw $error; }
        };
        try {
            $matches = [];
            $match_source = 'archive';
            $ids = $reader->matching_source_ids($source, $column, $code, $accept);
            $paths = array_column($reader->files(), 'path');
            if ($this->lookup_depends_on_missing_original($reader, $source, $paths)) {
                return ['status' => 'read_error', 'source' => 'archive', 'reason' => self::DELETED_ORIGINAL_UNAVAILABLE];
            }
            foreach ($ids as $id) {
                try {
                    $live_row = $this->repository->find_assignment_by_id($id);
                } catch (Throwable $error) {
                    return ['status' => 'read_error', 'source' => 'mysql'];
                }
                if ($live_row !== null) {
                    // An older archived code can still point to a row that changed in MySQL.
                    $row = $live_row;
                } else {
                    $copy = $reader->latest_receipted_rows($source, $paths, [$id])[$id] ?? null;
                    if (empty($copy['verified'])) { throw new RuntimeException('sms_assignment_archive_copy_missing'); }
                    $row = $copy['row'];
                }
                if ($accept((string) $row[$column])) {
                    $matches[] = $row;
                    $match_source = $live_row === null ? 'archive' : 'mysql';
                    if (count($matches) === 2) { break; }
                }
            }
            $reader->assert_inventory_unchanged();
            return $this->assignment_lookup_result($matches, $match_source);
        } catch (Throwable $error) {
            return ['status' => 'read_error', 'source' => $comparison_failed ? 'mysql' : 'archive'];
        } finally {
            $reader->close();
        }
    }

    /** A lost original can hide a second matching code. Only a live or a verified later row supplies its current codes. */
    private function lookup_depends_on_missing_original(Kiwi_Retention_Archive_Reader $reader, array $source, array $paths): bool
    {
        // Historical statistics can supply MySQL deletion evidence explicitly.
        // Inbound SMS and live Sale lookup use the SQLite copies and receipts.
        $deletions = $this->deletions;
        $token = $deletions === null ? null : $deletions->protected_read_token();
        $basis = $token === null ? null : $reader->basis();
        if ($token !== null && $deletions->protected_read_token() !== $token) {
            throw new RuntimeException('sms_deletion_audit_changed');
        }
        if ($token !== null && $this->complete_archive_proof === [$token, $basis]) { return false; }
        $this->complete_archive_proof = null;
        $deadline = microtime(true) + $this->config->get_retention_worker_time_limit_seconds();
        $request_limit = (int)ini_get('max_execution_time');
        if ($request_limit > 0 && isset($_SERVER['REQUEST_TIME_FLOAT'])) {
            $deadline = min($deadline, (float)$_SERVER['REQUEST_TIME_FLOAT'] + $request_limit);
        }
        foreach ($this->missing_archive_originals($reader, $deletions, $source, $paths, $deadline) as [$missing_path, $ids, $audit_id]) {
            if (microtime(true) >= $deadline) { throw new RuntimeException('archive_code_search_timeout'); }
            $absent = $this->repository->missing_original_ids($ids);
            if (!$absent) { continue; }
            $possible = array_filter($paths, static fn(string $path): bool => Kiwi_Retention_Archive_Name::compare_paths($path, $missing_path) >= 0);
            $copies = $reader->latest_receipted_rows($source, $possible, $absent);
            foreach ($absent as $id) {
                $copy = $copies[$id] ?? null;
                if (empty($copy['verified'])) { return true; }
                if ($copy['path'] === $missing_path) {
                    // Within one generation a restore can reveal an older valid batch for the same ID.
                    if ($audit_id === null || $deletions === null) { return true; }
                    $replacement = $deletions->deletion_receipt($copy['row'], $copy['path'], $copy['row']);
                    if (($replacement['audit_id'] ?? 0) <= $audit_id) { return true; }
                }
            }
        }
        if ($token !== null) {
            if ($reader->basis() !== $basis || $deletions->protected_read_token() !== $token) {
                throw new RuntimeException('sms_deletion_audit_changed');
            }
            $this->complete_archive_proof = [$token, $basis];
        }
        return false;
    }

    private function missing_archive_originals(Kiwi_Retention_Archive_Reader $reader, ?Kiwi_Retention_Sms_Deletion_Evidence $deletions,
        array $source, array $paths, float $deadline): iterable
    {
        if ($deletions !== null) {
            $available = array_fill_keys($paths, true);
            foreach ($deletions->acknowledged_id_batches($deadline) as [$path, $batch, $ids, $audit_id]) {
                if (microtime(true) >= $deadline) { throw new RuntimeException('archive_code_search_timeout'); }
                if (isset($available[$path])) { $ids = $reader->missing_batch_payloads($source, $path, $batch, $ids); }
                if ($ids) { yield [$path, $ids, $audit_id]; }
            }
        }
        foreach ($reader->missing_snapshot_batches($source, $paths, $deadline) as [$path, $ids]) { yield [$path, $ids, null]; }
    }

    public function observe_sale_insert(array $code): array
    {
        if (!$code) {
            return [];
        }
        $field = array_key_first($code);
        return $this->repository->lock_original_for_sale($field, $code[$field]);
    }

    public function record_confirmed_sale(array $proof, array $observation): bool
    {
        if (($proof['status'] ?? '') !== 'found' || ($observation['code'] ?? null) !== $proof['original_code']) {
            return false;
        }
        if ($proof['source'] === 'mysql') {
            return $observation['live_id'] === (int) $proof['assignment']['id']
                && $this->repository->mark_event_for_original($proof['assignment'], 'conv');
        }
        return $proof['source'] === 'archive' && $observation['live_id'] === null
            && $this->repository->increment_archived_conversion($proof['assignment']);
    }

    private function assignment_lookup_result(array $matches, string $source): array
    {
        if (!$matches) { return ['status' => 'not_found']; }
        if (count($matches) > 1) { return ['status' => 'ambiguous', 'source' => $source]; }
        $row = $matches[0];
        if ((int) ($row['id'] ?? 0) < 1 || preg_match('/^[A-Za-z0-9_-]{1,120}$/D', (string) ($row['transaction_id'] ?? '')) !== 1) {
            return ['status' => 'read_error', 'source' => $source];
        }
        return ['status' => 'found', 'source' => $source, 'assignment' => $row];
    }

    /** Select a complete entry using the supplied generation as the stable hash salt. */
    private function resolve_allocation(string $transaction_id, ?array $allocation): ?array
    {
        $version = $allocation['allocation_version'] ?? null;
        $entries = $allocation['entries'] ?? null;

        if (!is_string($version) || $version === '' || $this->sanitize_token($version, 50) !== $version
            || !is_array($entries) || $entries === []) {
            return null;
        }

        $total = 0;
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_int($entry['weight'] ?? null) || $entry['weight'] <= 0
                || $entry['weight'] > 100
                || !in_array($entry['variant_key'] ?? '', ['as_is_txn_prefix', 'bare_id', 'game_word', 'cta_phrase', 'download_phrase'], true)
                || !is_string($entry['seed'] ?? null) || $this->sanitize_token($entry['seed'], 50) !== $entry['seed']) {
                return null;
            }
            $plain = in_array($entry['variant_key'], ['as_is_txn_prefix', 'bare_id'], true);
            if ($plain !== ($entry['seed'] === '')) {
                return null;
            }
            $total += $entry['weight'];
        }
        if ($total !== 100) {
            return null;
        }

        $bucket = $this->stable_index($transaction_id, 100, $version);
        foreach ($entries as $entry) {
            if ($bucket < $entry['weight']) {
                return ['variant_key' => $entry['variant_key'], 'seed' => $entry['seed'], 'allocation_version' => $version];
            }
            $bucket -= $entry['weight'];
        }

        return null;
    }

    public function build_visible_token(string $transaction_id, string $variant_key, string $seed = ''): string
    {
        $transaction_id = $this->sanitize_token($transaction_id, 120);
        $variant_key = trim($variant_key);
        $bare_id = $this->bare_transaction_id($transaction_id);

        if ($variant_key === 'as_is_txn_prefix') {
            return $transaction_id;
        }

        if ($variant_key === 'bare_id') {
            return $bare_id;
        }

        if (in_array($variant_key, ['game_word', 'cta_phrase', 'download_phrase'], true)) {
            $seed = $this->sanitize_token($seed, 50);

            return $seed . $bare_id;
        }

        return $transaction_id;
    }

    private function is_enabled_for_landing(array $landing_page, array $service): bool
    {
        if (!$this->config->is_sms_body_variant_experiment_enabled()) {
            return false;
        }

        $country = strtoupper(trim((string) ($landing_page['country'] ?? ($service['country'] ?? ''))));

        if ($country === '') {
            return false;
        }

        return in_array($country, $this->config->get_sms_body_variant_experiment_countries(), true);
    }

    private function stable_index(string $transaction_id, int $bucket_count, string $salt): int
    {
        if ($bucket_count <= 1) {
            return 0;
        }

        $hash = hash('sha256', $salt . '|' . $transaction_id);
        $slice = substr($hash, 0, 8);
        $number = hexdec($slice);

        return (int) ($number % $bucket_count);
    }

    private function bare_transaction_id(string $transaction_id): string
    {
        $transaction_id = $this->sanitize_token($transaction_id, 120);

        if (stripos($transaction_id, 'txn_') === 0) {
            return substr($transaction_id, 4);
        }

        return $transaction_id;
    }

    private function normalize_keyword_seed(string $keyword): string
    {
        $keyword = trim($keyword);

        if ($keyword === '') {
            return '';
        }

        $parts = preg_split('/\s+/', $keyword);
        $keyword = is_array($parts) && !empty($parts)
            ? (string) $parts[0]
            : $keyword;
        $keyword = rtrim($keyword, '*');
        $keyword = preg_replace('/[^A-Za-z0-9]/', '', $keyword);
        $keyword = is_string($keyword) ? $keyword : '';

        return strtoupper($keyword);
    }

    private function sanitize_token(string $value, int $max_length): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $value = preg_replace('/[^A-Za-z0-9_-]/', '', $value);
        $value = is_string($value) ? $value : '';

        return substr($value, 0, $max_length);
    }
}

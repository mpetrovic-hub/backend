<?php

if (!defined('ABSPATH')) {
    exit;
}

/** External-only retirement after compatible application deployment and approval. */
final class Kiwi_Landing_Kpi_Summary_Retirement_Service extends Kiwi_Database_Deployment_Service
{
    public const ARTIFACT_VERSION = '2026-12-17-1';
    private const TABLE_SUFFIX = 'kiwi_landing_kpi_summary';
    private const LEGACY_COLUMNS = [
        'id', 'created_at', 'updated_at', 'landing_key', 'service_key', 'provider_key', 'flow_key',
        'clicks', 'cta1', 'cta1_cr', 'cta2', 'cta2_cr', 'cta3', 'cta3_cr', 'conv', 'conv_cr',
    ];

    private $mode = 'check';
    private $drop_attempted = false;
    private $mutated = false;
    private $table_exists;
    private $schema_status = [];

    /** Alias for the existing external runner's read-only operation. */
    public function status(): array
    {
        return $this->check();
    }

    public function check(): array
    {
        $this->begin('check');
        try {
            return $this->inspect_state();
        } catch (Throwable $error) {
            return $this->failure('inspection_failed');
        }
    }

    public function apply(): array
    {
        global $wpdb;
        $this->begin('apply');
        if (!$this->acquire_lock()) {
            return $this->failure('lock_unavailable');
        }
        try {
            $before = $this->inspect_state();
            if (!$before['success'] || $before['state'] === 'removed') {
                return $before;
            }
            $wpdb->last_error = '';
            if ($wpdb->query('SET SESSION lock_wait_timeout=0') === false || $wpdb->last_error !== '') {
                return $this->failure('session_lock_timeout_failed');
            }
            if (!$this->owns_lock()) {
                return $this->failure('lock_lost');
            }

            $this->drop_attempted = true;
            // A failed/lost acknowledgement cannot prove whether irreversible DDL committed.
            $this->mutated = null;
            $wpdb->last_error = '';
            $removed = $wpdb->query('DROP TABLE `' . $this->table_name() . '`');
            $this->table_exists = null;
            if ($removed === false || $wpdb->last_error !== '') {
                return $this->failure('drop_failed');
            }
            $this->mutated = true;
            if (!$this->owns_lock()) {
                return $this->failure('lock_lost_after_drop');
            }
            $after = $this->inspect_state();
            if (!$after['success']) {
                return $after;
            }
            if ($after['state'] !== 'removed') {
                return $this->failure('table_still_present');
            }

            return $after;
        } catch (Throwable $error) {
            return $this->failure('removal_exception');
        } finally {
            $this->release_lock();
        }
    }

    private function inspect_state(): array
    {
        global $wpdb;
        if (class_exists('Kiwi_Landing_Kpi_Summary_Repository', false)
            || class_exists('Kiwi_Landing_Kpi_Service', false)
        ) {
            return $this->failure('legacy_application_loaded');
        }
        $table = $this->table_name();
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $table) !== 1) {
            return $this->failure('invalid_table_name');
        }
        $this->schema_status = parent::status();
        if (empty($this->schema_status['ready'])) {
            return $this->failure('schema_not_ready');
        }

        $wpdb->last_error = '';
        $type = $wpdb->get_var($wpdb->prepare(
            'SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ));
        if ($wpdb->last_error !== '') {
            return $this->failure('table_inspection_failed');
        }
        if ($type === null) {
            $this->table_exists = false;
            return $this->result(true, 'removed');
        }
        if ($type !== 'BASE TABLE') {
            $this->table_exists = is_string($type) && $type !== '' ? true : null;
            return $this->failure('unexpected_object_type');
        }
        $this->table_exists = true;

        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return $this->failure('column_inspection_failed');
        }
        $actual = array_column($rows, 'COLUMN_NAME');
        $expected = self::LEGACY_COLUMNS;
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            return $this->failure('unexpected_legacy_columns');
        }

        return $this->result(true, 'pending');
    }

    private function begin(string $mode): void
    {
        $this->mode = $mode;
        $this->drop_attempted = false;
        $this->mutated = false;
        $this->table_exists = null;
        $this->schema_status = [];
    }

    private function table_name(): string
    {
        global $wpdb;
        return (string) ($wpdb->prefix ?? '') . self::TABLE_SUFFIX;
    }

    private function owns_lock(): bool
    {
        global $wpdb;
        // Use the same lock identity as the existing external schema runner.
        $name = 'kiwi_backend_database_apply_' . substr(hash('sha256', (string) $wpdb->prefix), 0, 20);
        $wpdb->last_error = '';
        return (string) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $name)) === '1'
            && $wpdb->last_error === '';
    }

    private function result(bool $success, string $state): array
    {
        return [
            'success' => $success, 'mode' => $this->mode, 'state' => $state,
            'artifact_version' => self::ARTIFACT_VERSION, 'table' => $this->table_name(),
            'table_exists' => $this->table_exists, 'drop_attempted' => $this->drop_attempted,
            'mutated' => $this->mutated, 'no_op' => $success && $this->mode === 'apply' && !$this->drop_attempted,
            'schema_status' => $this->schema_status,
        ];
    }

    private function failure(string $code): array
    {
        return $this->result(false, 'blocked') + [
            'error_code' => $code,
            'recovery' => 'Keep compatible application code active; inspect check/status before a separately authorized retry. Removal has no automatic rollback or archive.',
        ];
    }
}

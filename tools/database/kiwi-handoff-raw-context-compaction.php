<?php

// Explicit --require artifact, deliberately stopping WordPress before init and Cron.
if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI')) {
    if (defined('STDERR')) { fwrite(STDERR, "Handoff compaction requires WP-CLI through --require.\n"); }
    exit(2);
}

final class Kiwi_Handoff_Raw_Context_Compaction_Command
{
    /**
     * Preview one bounded packet without updating Handoffs.
     * @synopsis --packet=<private-file> [--limit=<rows>] [--after-created=<mysql-date>] [--after-id=<id>]
     */
    public function preview(array $args, array $assoc_args): void { $this->run('preview', $assoc_args); }

    /**
     * Apply exactly one previously reviewed packet. Requires separate production authorization.
     * @synopsis --packet=<private-file> --packet-id=<sha256>
     */
    public function apply(array $args, array $assoc_args): void { $this->run('apply', $assoc_args); }

    private function run(string $mode, array $options): void
    {
        WP_CLI::add_wp_hook('plugins_loaded', function () use ($mode, $options): void {
            try {
                if (did_action('init') > 0 || !class_exists('Kiwi_Retention_Sqlite_Archive_Service')) {
                    throw new RuntimeException('kiwi_lifecycle_unavailable');
                }
                require_once __DIR__ . '/class-handoff-raw-context-compactor.php';
                require_once __DIR__ . '/class-handoff-raw-context-compaction-service.php';
                $service = new Kiwi_Handoff_Raw_Context_Compaction_Service();
                $packet = (string) ($options['packet'] ?? '');
                if ($packet === '') { throw new RuntimeException('packet_required'); }
                if ($mode === 'preview') {
                    $limit = filter_var($options['limit'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
                    if ($limit === false) { throw new RuntimeException('limit_invalid'); }
                    $after = null;
                    if (isset($options['after-created']) || isset($options['after-id'])) {
                        $id = filter_var($options['after-id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                        if ($id === false) { throw new RuntimeException('cursor_invalid'); }
                        $after = ['created_at' => (string) ($options['after-created'] ?? ''), 'id' => $id];
                    }
                    $result = $service->preview($packet, $limit, $after);
                } else { $result = $service->apply($packet, (string) ($options['packet-id'] ?? '')); }
                WP_CLI::line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                WP_CLI::halt(isset($result['error_code']) ? 2 : 0);
            } catch (Throwable $error) {
                // Never print SQL, raw contexts, paths or arbitrary bootstrap/engine messages.
                $reason = $error instanceof RuntimeException && preg_match('/^[a-z_]+$/D', $error->getMessage())
                    ? $error->getMessage() : 'compaction_failed';
                WP_CLI::line(json_encode(['mode' => $mode, 'error_code' => $reason, 'stopped' => true]));
                WP_CLI::halt(2);
            }
        }, 0);
        WP_CLI::get_runner()->load_wordpress();
        WP_CLI::error('WordPress did not stop at the required lifecycle boundary.');
    }
}

final class Kiwi_Handoff_Raw_Context_Compaction_Namespace {}
WP_CLI::add_command('kiwi', new Kiwi_Handoff_Raw_Context_Compaction_Namespace());
WP_CLI::add_command('kiwi retention', new Kiwi_Handoff_Raw_Context_Compaction_Namespace());
WP_CLI::add_command('kiwi retention handoff-compaction', new Kiwi_Handoff_Raw_Context_Compaction_Command(),
    ['when' => 'before_wp_load', 'shortdesc' => 'Preview or explicitly compact one Handoff packet.']);

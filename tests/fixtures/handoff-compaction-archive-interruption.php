<?php

// Executed only by the disposable WordPress integration test in a child WP-CLI process.
if (!defined('DB_NAME') || DB_NAME !== 'codex_test_134' || DB_HOST !== '127.0.0.1:33134'
    || wp_get_environment_type() !== 'local' || !getenv('KIWI_HANDOFF_TEST_RUN_ID')) {
    throw new RuntimeException('Disposable local test target required.');
}
$archive = new class extends Kiwi_Retention_Sqlite_Archive_Service {
    public function archive_primary_key_chunk(...$args): array
    {
        $result = parent::archive_primary_key_chunk(...$args);
        if (empty($result['success'])) { throw new RuntimeException('fixture_archive_write_failed'); }
        // Terminate before the worker can update its checkpoint or enter its exception/finally handlers.
        echo "fixture_archive_page_committed\n";
        exit(23);
    }
};
(new Kiwi_Retention_Cleanup_Service(null, null, null, null, $archive))->run_worker('landing_handoff_events');
throw new RuntimeException('Fixture did not reach the committed archive page.');

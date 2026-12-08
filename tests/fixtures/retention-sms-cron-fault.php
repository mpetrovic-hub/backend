<?php

// Test-only MU plugin. Never installed by the backend; inert outside the explicit disposable fixture.
if (PHP_SAPI !== 'cli' || !defined('DOING_CRON') || !DOING_CRON
    || !defined('WP_ENVIRONMENT_TYPE') || WP_ENVIRONMENT_TYPE !== 'local'
    || !defined('DB_NAME') || !preg_match('/^codex_test_198_wp_[a-f0-9]{12}$/D', DB_NAME)
    || !defined('DB_HOST') || !preg_match('/^127\.0\.0\.1:[1-9][0-9]{0,4}$/D', DB_HOST)
    || !defined('KIWI_SMS_WP_FIXTURE_ROOT')) { return; }
$mode = getenv('KIWI_SMS_WP_FAULT');
if (!in_array($mode, ['abort-start','abort-copy'], true)) { return; }
$armed = false;
add_filter('query', static function (string $sql) use ($mode, &$armed): string {
    global $wpdb;
    $table = $wpdb->prefix . 'kiwi_retention_cleanup_runs';
    if ($armed && preg_match('/^SELECT\s+\*\s+FROM\s+' . preg_quote($table, '/') . '\s+WHERE\s+id\s*=/i', $sql)) {
        file_put_contents(KIWI_SMS_WP_FIXTURE_ROOT . '/fault-' . $mode . '.json', json_encode([
            'mode'=>$mode,'pid'=>getmypid(),'at_utc'=>gmdate('Y-m-d\TH:i:s\Z'),'before_checkpoint_readback'=>true,
        ], JSON_THROW_ON_ERROR));
        posix_kill(getmypid(), SIGKILL);
    }
    if (str_starts_with($sql, 'UPDATE ' . $table . ' SET ')) {
        if ($mode === 'abort-start' && str_contains($sql, '`worker_last_started_at`=')) { $armed = true; }
        if ($mode === 'abort-copy' && preg_match('/`archived_rows`=[1-9][0-9]*/', $sql)) { $armed = true; }
    }
    return $sql;
});

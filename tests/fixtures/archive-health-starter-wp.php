<?php

// Stand in for the host's WP-CLI executable with the repository's synthetic PHP fixtures.
putenv('KIWI_TEST_FILTER=__archive_health_starter_load_only__');
ob_start();
require dirname(__DIR__) . '/run-tests.php';
ob_end_clean();

if (count($argv) !== 7 || array_slice($argv, 3, 3) !== ['kiwi', 'retention', 'archive-health']) {
    exit(2);
}

if ($argv[6] === 'ssh') {
    $fixture = kiwi_test_attempt_service();
    $transport = new Kiwi_Retention_Archive_Health_Transport($fixture['service']);
    exit($transport->serve((string) getenv('SSH_ORIGINAL_COMMAND'), STDIN, STDOUT));
}

if ($argv[6] === 'freshness') {
    $fixture = kiwi_test_freshness_service('2026-03-20T05:00:00Z');
    kiwi_assert_same(0, $fixture['service']->freshness(true, true)['_exit_code'], 'Fixture activation succeeds.');
    $fixture['clock']->now = new DateTimeImmutable('2026-03-21T05:00:00Z');
    $result = $fixture['service']->freshness();
    echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
    exit($result['_exit_code']);
}

exit(2);

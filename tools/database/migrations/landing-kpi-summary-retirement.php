<?php

// Reuse the reviewed plugins_loaded / before-init lifecycle and safe JSON exits.
require_once dirname(__DIR__) . '/kiwi-database.php';

$retirement_command = new Kiwi_Database_Command(null, static function () {
    require_once dirname(__DIR__) . '/class-database-deployment-service.php';
    require_once __DIR__ . '/class-landing-kpi-summary-retirement-service.php';

    return new Kiwi_Landing_Kpi_Summary_Retirement_Service();
});

WP_CLI::add_command('kiwi database migration', new Kiwi_WP_CLI_Command_Namespace());
WP_CLI::add_command('kiwi database migration landing-kpi-summary-retirement', new Kiwi_WP_CLI_Command_Namespace());

foreach (['check' => 'status', 'apply' => 'apply'] as $name => $method) {
    $registered = WP_CLI::add_command(
        'kiwi database migration landing-kpi-summary-retirement ' . $name,
        [$retirement_command, $method],
        [
            'when' => 'before_wp_load',
            'shortdesc' => $name === 'check'
                ? 'Inspect the legacy landing totals table without changing it.'
                : 'Remove only the legacy landing totals table after separate authorization.',
        ]
    );
    if (!$registered) {
        WP_CLI::error('WP-CLI could not register the landing KPI retirement command.', false);
        WP_CLI::halt(1);
    }
}

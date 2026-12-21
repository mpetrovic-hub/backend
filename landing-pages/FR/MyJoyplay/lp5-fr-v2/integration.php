<?php

return [
    'key' => 'lp5-fr-v2',
    'country' => 'FR',
    'flow' => 'nth-fr-one-off',
    'provider' => 'nth',
    'documentation' => '/integrations/nth/fr/one-off/fr-one-off-nth-api.md',

    'locale' => 'fr',
    'service_type' => 'premium_sms',
    'business_number' => '84072',
    'keyword' => 'Jplay*',
    'title' => 'LP5v2 France One-off',
    'active' => true,
    'favicon' => 'favicons/lp5-fr/favicon-v4.png',

    'backend_path' => '/lp/fr/myjoyplay5v2',
    'dedicated_path' => '/',
    'hostnames' => [ 'your.joy-play.com'],
    'service_key' => 'nth_fr_one_off_jplay',
    'shortcode' => '84072',
    'price_label' => 'Activer en envoyant JPLAY au 84072. 4,50 EUR / SMS + prix d\'un SMS',
    'kpi_cta_steps' => [
        'cta1' => 'class="cta"', //defines the selector for the cta1 KPI
    ],
];

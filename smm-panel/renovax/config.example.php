<?php
// Copy to config.php and fill in. Never commit or share config.php.
return [
    'db' => ['host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''],

    // Where the panel keeps its customers. Check the names in phpMyAdmin: they depend on the script.
    'users' => [
        'table'    => 'users',
        'id'       => 'id',
        'username' => 'username', // '' if the panel only has emails
        'email'    => 'email',
        'balance'  => 'balance',
    ],

    'renovax' => [
        'api_base'       => 'https://payments.renovax.net',
        'bearer_token'   => '',
        'webhook_secret' => '',
    ],

    'currency'   => 'USD', // currency of the panel balance
    'min_amount' => 1,
    'max_amount' => 5000,

    'public_url' => 'https://example.com/renovax', // where this folder is served, without a final slash
    'panel_url'  => 'https://example.com/',        // "back to the panel" link
    'language'   => 'es',                          // es or en

    // Invoices that one IP can create in 10 minutes. Behind Cloudflare use HTTP_CF_CONNECTING_IP.
    'max_per_ip' => 20,
    'ip_header'  => 'REMOTE_ADDR',
];

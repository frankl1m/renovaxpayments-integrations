<?php
declare(strict_types=1);

ini_set('display_errors', '0');
if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit('Copy config.example.php to config.php and edit it.');
}
$cfg = require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/RenovaxPaymentsClient.php';

function rnx_db(array $cfg): PDO
{
    $db = $cfg['db'];

    return new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/** Quoted name of the users table ('table') or of one of its columns, taken from config.php. */
function rnx_name(array $cfg, string $key): string
{
    $name = (string) ($cfg['users'][$key] ?? '');
    if (!preg_match('/^\w+$/D', $name)) {
        throw new RuntimeException("config.php: users.$key is not a valid name");
    }

    return "`$name`";
}

<?php
// Run: php tests/buyer-data.php  (checks the buyer data helper of every PHP integration)
$root    = dirname(__DIR__);
$helpers = [
    'woocommerce' => ['woocommerce/renovaxpayments/includes/class-renovax-api-client.php', 'Renovax_API_Client::buyer_fields'],
    'magento2'    => ['magento2/Renovax/Payments/Model/Api/Client.php', 'Renovax\Payments\Model\Api\Client::buyerFields'],
    'prestashop'  => ['prestashop/renovaxpayments/classes/RenovaxApiClient.php', 'RenovaxApiClient::buyerFields'],
    'whmcs'       => ['whmcs/modules/gateways/renovaxpayments.php', '_renovaxpayments_buyer_fields'],
    'dhru-fusion' => ['dhru-fusion/modules/gateways/renovaxpayments.php', '_renovaxpayments_buyer_fields'],
];

// WHMCS and DHRU declare the same functions, so each one runs in its own process.
if (!isset($argv[1])) {
    $failed = 0;
    foreach (array_keys($helpers) as $name) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $name, $code);
        $failed |= $code;
    }
    exit($failed);
}

define('ABSPATH', $root);
define('WHMCS', true);
define('_PS_VERSION_', '8');
[$file, $helper] = $helpers[$argv[1]];
require $root . '/' . $file;

function same($expected, $actual)
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$GLOBALS['argv'][1]}: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$address = ['first_name' => 'Ana', 'last_name' => 'Núñez', 'address_line1' => 'Calle 1', 'city' => 'Miami', 'postal_code' => '33101', 'country' => 'us'];
$names   = ['first_name' => 'Ana', 'last_name' => 'Núñez'];

$full = $helper(' ana@example.com ', $address, ['city' => str_repeat('é', 120)] + $address);
same('Ana Núñez', $full['customer_name']);
same('ana@example.com', $full['customer_email']);
same('US', $full['billing']['country']);
same(str_repeat('é', 100), $full['shipping']['city']);
same($names, $helper('', ['postal_code' => ''] + $address)['billing']);
same($names, $helper('', ['country' => 'United States'] + $address)['billing']);
same([], $helper('not-an-email', [], ['first_name' => null]));
echo "ok {$argv[1]}\n";

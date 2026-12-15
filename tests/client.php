<?php
// Run: php tests/client.php  (checks the shared API client and that every copy of it is the same)
$root = dirname(__DIR__);
$main = $root . '/smm-panel/renovax/lib/RenovaxPaymentsClient.php';
require $main;

function check($ok, $what)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getFilename() === 'RenovaxPaymentsClient.php') {
        $same = str_replace("\r", '', file_get_contents($file)) === str_replace("\r", '', file_get_contents($main));
        check($same, $file . ' is not a copy of ' . $main);
    }
}

$order = array('amount' => '10.00', 'currency' => 'USD');
$soon  = date('c', time() + 600);
$cases = array(
    array(true,  array('status' => 'pending', 'amount' => '10.00000000', 'currency' => 'USD', 'expires_at' => $soon)),
    array(false, array('status' => 'pending', 'amount' => '10', 'currency' => 'USD', 'expires_at' => date('c', time() - 1))),
    array(false, array('status' => 'pending', 'amount' => '12', 'currency' => 'USD', 'expires_at' => $soon)),
    array(false, array('status' => 'pending', 'amount' => '10', 'currency' => 'EUR', 'expires_at' => $soon)),
    array(false, array('status' => 'expired', 'amount' => '10', 'currency' => 'USD')),
    array(false, array('status' => 'failed', 'amount' => '10', 'currency' => 'USD')),
    array(true,  array('status' => 'confirmed', 'amount' => '10', 'currency' => 'USD')),
    array(false, array('status' => 'confirmed', 'amount' => '4', 'currency' => 'USD')),
    array(true,  array('status' => 'under_review', 'amount' => '4', 'currency' => 'USD')),
);
foreach ($cases as $i => $case) {
    check(RenovaxPaymentsClient::isReusable($case[1], $order) === $case[0], 'isReusable case ' . $i);
}

$event = array('event_type' => 'invoice.paid', 'status' => 'confirmed', 'invoice_id' => 'x', 'invoice_amount' => '10.00000000', 'invoice_currency' => 'USD');
$body  = json_encode($event);
$sig   = 'sha256=' . hash_hmac('sha256', $body, 's3cret');
check(RenovaxPaymentsClient::verifyWebhook($body, $sig, 's3cret') === $event, 'valid signature');
check(RenovaxPaymentsClient::verifyWebhook($body . ' ', $sig, 's3cret') === null, 'changed body');
check(RenovaxPaymentsClient::verifyWebhook($body, 'sha256=' . hash_hmac('sha256', $body, ''), '') === null, 'empty secret');
check(RenovaxPaymentsClient::isPaid($event), 'paid');
check(!RenovaxPaymentsClient::isPaid(array('status' => 'authorized') + $event), 'not confirmed');
check(RenovaxPaymentsClient::covers($event, '10.00', 'usd'), 'covers');
check(!RenovaxPaymentsClient::covers($event, '10.01', 'USD'), 'short');
check(!RenovaxPaymentsClient::covers($event, '10', 'EUR'), 'currency');
echo "ok client\n";

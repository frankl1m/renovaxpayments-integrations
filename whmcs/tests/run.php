<?php
// php whmcs/tests/run.php — the gateway and its callback against stubs of WHMCS and a fake API. Needs pdo_sqlite and php in PATH.

$dir = sys_get_temp_dir() . '/rnx-whmcs-' . getmypid();
mkdir("$dir/modules/gateways/callback", 0777, true);
mkdir("$dir/includes");
copy(__DIR__ . '/../modules/gateways/renovaxpayments.php', "$dir/modules/gateways/renovaxpayments.php");
copy(__DIR__ . '/../modules/gateways/callback/renovaxpayments.php', "$dir/modules/gateways/callback/renovaxpayments.php");
file_put_contents("$dir/init.php", '<?php require ' . var_export(__DIR__ . '/stubs.php', true) . ';');
file_put_contents("$dir/includes/gatewayfunctions.php", '<?php');
file_put_contents("$dir/includes/invoicefunctions.php", '<?php');
// Like the real API: the first invoice of a client_remote_id is always the answer.
file_put_contents("$dir/api.php", '<?php header("Content-Type: application/json"); $f = __DIR__ . "/api.json";
$db = json_decode(@file_get_contents($f), true) ?: ["inv" => [], "req" => []]; $b = json_decode(file_get_contents("php://input"), true);
$db["req"][] = [$_SERVER["REQUEST_URI"], $b];
if (strpos($_SERVER["REQUEST_URI"], "/refund")) { $r = ["status" => "success", "provider_refund_id" => "re_1"]; }
else { $k = $b["client_remote_id"]; $db["inv"][$k] = $r = $db["inv"][$k] ?? ["id" => "id-" . count($db["inv"]), "amount" => $b["amount"],
"currency" => $b["currency"], "status" => "pending", "expires_at" => date("c", time() + 900), "pay_url" => "https://pay.test/" . $k]; }
file_put_contents($f, json_encode($db)); echo json_encode($r);');
putenv("RNX_DB=$dir/db.sqlite");
require __DIR__ . '/stubs.php';
require "$dir/modules/gateways/renovaxpayments.php";

use WHMCS\Database\Capsule;

$sql = Capsule::pdo();
$sql->exec('CREATE TABLE log (line); CREATE TABLE tblaccounts (invoiceid, transid, amountin, fees, gateway, description);
    CREATE TABLE tblinvoices (id INTEGER, userid INTEGER, total); CREATE TABLE tblclients (id INTEGER, currency INTEGER); CREATE TABLE tblcurrencies (id INTEGER, code);
    INSERT INTO tblinvoices VALUES (7, 1, 10), (8, 2, 600); INSERT INTO tblclients VALUES (1, 1), (2, 2);
    INSERT INTO tblcurrencies VALUES (1, "USD"), (2, "DOP");');

$failed = 0;
function check($what, $ok)
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
}
function serve($dir, $port, array $env = [])
{
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [['pipe', 'r'], ['file', "$dir/server.log", 'a'], ['file', "$dir/server.log", 'a']], $pipes, $dir, $env + getenv());
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
    return $p;
}
function hook(array $event, $port = 18761, $secret = 's3cret')
{
    $body = json_encode($event + ['event_type' => 'invoice.paid', 'status' => 'confirmed', 'invoice_amount' => '10.00',
        'invoice_currency' => 'USD', 'amount_received' => '9.20', 'currency' => 'EUR', 'fee' => '0.46',
        'metadata' => ['whmcs_invoiceid' => '7', 'whmcs_systemurl' => 'https://billing.example/whmcs/']]);
    $ch = curl_init("http://127.0.0.1:$port/modules/gateways/callback/renovaxpayments.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Renovax-Signature: sha256=' . hash_hmac('sha256', $body, $secret)]]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_HTTP_CODE);
}
function row($transid)
{
    return Capsule::pdo()->query("SELECT * FROM tblaccounts WHERE transid = '$transid'")->fetchAll(PDO::FETCH_ASSOC);
}
function refund($amount, $currency, $transid)
{
    global $dir;
    $r = renovaxpayments_refund(['api_base_url' => 'http://127.0.0.1:18764/api.php', 'bearer_token' => 't', 'transid' => $transid,
        'amount' => $amount, 'currency' => $currency]);
    $requests = json_decode(file_get_contents("$dir/api.json"), true)['req'];
    return [$r['status'], end($requests)[1]];
}

$servers = [serve($dir, 18761), serve($dir, 18762, ['RNX_FAIL' => '1']), serve($dir, 18763, ['RNX_CONVERT' => '1']), serve($dir, 18764)];

$params = ['api_base_url' => 'http://127.0.0.1:18764/api.php', 'bearer_token' => 't', 'invoiceid' => 7, 'amount' => '10.00', 'currency' => 'USD',
    'returnurl' => 'https://billing.example/whmcs/viewinvoice.php?id=7', 'systemurl' => 'https://billing.example/whmcs/',
    'clientdetails' => ['firstname' => 'Sin&eacute;ad', 'lastname' => 'O&#039;Brien', 'email' => 'a@example.com']];
$first = renovaxpayments_link($params);
check('link', strpos($first, 'https://pay.test/7"') !== false);
check('a second view reuses the invoice', renovaxpayments_link($params) === $first);
$api = json_decode(file_get_contents("$dir/api.json"), true);
check('names without HTML entities', $api['req'][0][1]['customer_name'] === "Sinéad O'Brien");
$api['inv'][7]['status'] = 'expired';
file_put_contents("$dir/api.json", json_encode($api));
$second = renovaxpayments_link($params);
check('an expired invoice is replaced once', $second !== $first && renovaxpayments_link($params) === $second);
check('a changed amount gets its own invoice', !in_array(renovaxpayments_link(['amount' => '12.00'] + $params), [$first, $second], true));

check('bad signature: 401', hook(['invoice_id' => 'a'], 18761, 'other') === 401 && !row('a'));
check('database failure: 503', hook(['invoice_id' => 'a'], 18762) === 503 && !row('a'));
check('retry after the failure credits it', hook(['invoice_id' => 'a']) === 200 && (float) row('a')[0]['amountin'] === 10.0);
check('fee in the invoice currency', (float) row('a')[0]['fees'] === 0.5);
hook(['invoice_id' => 'a', 'event_type' => 'invoice.overpaid']);
check('credited once', count(row('a')) === 1);
$meta = ['whmcs_invoiceid' => '7', 'whmcs_systemurl' => 'https://other.example/'];
check('another WHMCS is ignored', hook(['invoice_id' => 'b', 'metadata' => $meta]) === 200 && !row('b'));
check('pending is not credited', hook(['invoice_id' => 'b', 'status' => 'pending']) === 200 && !row('b'));
check('partial is not credited', hook(['invoice_id' => 'b', 'event_type' => 'invoice.partial']) === 200 && !row('b'));
$dop = ['whmcs_invoiceid' => '8', 'whmcs_systemurl' => 'http://www.billing.example/whmcs'];
check('another currency is not credited', hook(['invoice_id' => 'b', 'metadata' => $dop]) === 200 && !row('b'));
check('Convert To For Processing credits the client currency', hook(['invoice_id' => 'c', 'metadata' => $dop], 18763) === 200 && (float) row('c')[0]['amountin'] === 600.0);
hook(['invoice_id' => 'd', 'currency' => 'USD', 'amount_received' => '10.00']);

check('full refund sends no amount', refund('10.00', 'USD', 'a') === ['success', []]);
check('partial refund in another currency is declined', refund('4.00', 'USD', 'a')[0] === 'declined');
check('partial refund in the same currency', refund('4.00', 'USD', 'd') === ['success', ['amount' => '4.00']]);
check('full refund of a converted payment', refund('10.00', 'USD', 'c') === ['success', []]);

foreach ($servers as $p) { proc_terminate($p); }
echo $failed ? "$failed failed, files in $dir\n" : "whmcs ok\n";
exit($failed ? 1 : 0);

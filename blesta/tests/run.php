<?php
// php blesta/tests/run.php — the gateway against stubs of Blesta (which is proprietary) and a fake API.

error_reporting(E_ALL);
define('DS', DIRECTORY_SEPARATOR);
define('ROOTWEBDIR', __DIR__);

if (PHP_SAPI === 'cli-server') { // The fake API: the first invoice of a client_remote_id is always the answer.
    $f = getenv('RNX_FILE');
    $db = json_decode(@file_get_contents($f), true) ?: ['inv' => [], 'req' => []];
    $body = json_decode(file_get_contents('php://input'), true);
    $db['req'][] = $body;
    $k = $body['client_remote_id'] ?? '';
    $out = $k === '' ? ['status' => 'success'] : ($db['inv'][$k] ?? ['id' => 'id-' . count($db['inv']), 'status' => 'pending', 'pay_url' => "https://pay.test/$k"] + $body);
    if ($k !== '') { $db['inv'][$k] = $out; }
    file_put_contents($f, json_encode($db));
    header('Content-Type: application/json');
    exit(json_encode($out));
}

ob_start(); // validate() sets the response code

class Fake
{
    public static $paid = 0;
    public static $lock = 1;
    public $errors;
    public $vars;
    public function setErrors($errors) { $this->errors = $errors; }
    public function query() { return $this; }
    public function fetch() { return $this->vars ? 'pay: ' . $this->vars['pay_url'] : (object) ['ok' => self::$lock]; }
    public function set($key, $value) { $this->vars[$key] = $value; }
    public function get($id) { return (object) ['currency' => 'USD', 'client_id' => 5, 'paid' => self::$paid, 'email' => 'a@example.com']; }
}
class Loader
{
    public static function load($file) { require_once $file; }
    public static function loadComponents($o, $names) { foreach ($names as $n) { $o->$n = new Fake; } }
    public static function loadModels($o, $names) { self::loadComponents($o, $names); }
    public static function loadHelpers($o, $names) { self::loadComponents($o, $names); }
}
class Language
{
    public static function loadLang() {}
    public static function _($key) { return $key; }
}
class Configure
{
    public static function get($key) { return $key === 'Blesta.company_id' ? 1 : 'https://billing.example/callback/gw/'; }
}
#[AllowDynamicProperties]
abstract class NonmerchantGateway
{
    protected function loadConfig($file) { json_decode(file_get_contents($file)) ?: exit("config.json\n"); }
    protected function log() {}
    protected function makeView() { return new Fake; }
    protected function getCommonError($type) { return [$type]; }
}
require __DIR__ . '/../renovaxpayments/renovaxpayments.php';

class TestGateway extends Renovaxpayments
{
    public $body;
    protected function rawBody() { return $this->body; }
}

$file = tempnam(sys_get_temp_dir(), 'rnx');
$api = proc_open([PHP_BINARY, '-S', '127.0.0.1:18771', __FILE__], [['pipe', 'r'], ['file', "$file.log", 'a'], ['file', "$file.log", 'a']], $pipes, null, ['RNX_FILE' => $file] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 18771); $i++) { usleep(100000); }

$failed = 0;
function check($what, $ok)
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
}
$gateway = new TestGateway;
$gateway->setMeta(['api_base_url' => 'http://127.0.0.1:18771', 'bearer_token' => 't', 'webhook_secret' => 's']);
$gateway->setCurrency('USD');
$contact = ['client_id' => 5, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'address1' => 'Calle 1', 'city' => 'Madrid', 'zip' => '28001',
    'state' => ['code' => 'M'], 'country' => ['alpha2' => 'ES']];
$pay = function ($amount, $invoices) use ($gateway, $contact) {
    return $gateway->buildProcess($contact, $amount, $invoices, ['return_url' => 'https://billing.example/client/pay/received/renovaxpayments/']);
};
$one = [['id' => 9, 'amount' => '10.00']];
$first = $pay(10, $one);
check('link', strpos($first, 'https://pay.test/blesta-5-') !== false);
check('reloading reuses the invoice', $pay(10, $one) === $first);
$sent = json_decode(file_get_contents($file), true)['req'][0];
check('buyer', $sent['customer_name'] === 'Ana Ruiz' && $sent['customer_email'] === 'a@example.com' && $sent['billing']['country'] === 'ES');
check('order_url', $sent['order_url'] === 'https://billing.example/client/invoices/');
Fake::$paid = 10;
check('a second equal partial payment is another one', $pay(10, $one) !== $first);
check('each deposit is another one', $pay(10, null) !== $pay(10, null));

$hook = function (array $change = [], $secret = 's') use ($gateway, $sent) {
    $gateway->Input->errors = null;
    $gateway->body = json_encode($change + ['event_type' => 'invoice.paid', 'status' => 'confirmed', 'invoice_id' => 'uuid', 'invoice_amount' => '10.00',
        'invoice_currency' => 'USD', 'currency' => 'USDT', 'metadata' => $sent['metadata']]);
    $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] = 'sha256=' . hash_hmac('sha256', $gateway->body, $secret);
    return [$gateway->validate([], []), key($gateway->Input->errors['webhook'] ?? [])];
};
[$tx] = $hook();
check('paid', $tx['status'] === 'approved' && $tx['client_id'] === '5' && $tx['invoices'][0] == ['id' => '9', 'amount' => '10.00']);
check('bad signature', $hook([], 'x') === [null, 'signature']);
check('partial', $hook(['event_type' => 'invoice.partial']) === [null, 'ignored']);
check('another installation', $hook(['metadata' => ['blesta_installation' => 'https://other/1'] + $sent['metadata']]) === [null, 'ignored']);
check('another currency', $hook(['invoice_currency' => 'EUR']) === [null, 'mismatch']);
check('another client', $hook(['metadata' => ['blesta_client_id' => '6'] + $sent['metadata']]) === [null, 'mismatch']);
Fake::$lock = 0;
check('lock timeout', $hook() === [null, 'lock']);

$refund = function ($reference, $amount) use ($gateway, $file) {
    $gateway->Input->errors = null;
    $result = $gateway->refund($reference, 'uuid', $amount);
    $requests = json_decode(file_get_contents($file), true)['req'];
    return [$result['status'] ?? null, end($requests)];
};
check('full refund sends no amount', $refund($tx['reference_id'], 10) === ['refunded', []]);
check('partial refund in another currency is refused', $refund($tx['reference_id'], 4)[0] === null);
check('partial refund in the same currency', $refund('10.00 USD USD', 4) === ['refunded', ['amount' => '4.00']]);

proc_terminate($api);
proc_close($api);
@unlink($file);
@unlink("$file.log");
echo $failed ? "$failed failed\n" : "blesta ok\n";
exit($failed ? 1 : 0);

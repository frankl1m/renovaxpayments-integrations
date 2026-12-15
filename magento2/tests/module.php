<?php
// Run: php magento2/tests/module.php  (client, webhook and refund, with stand-ins for the Magento classes)
namespace Magento\Framework {
    class Phrase { public function __construct(private string $t, private array $a) {}
        public function render(): string { foreach ($this->a as $i => $v) $this->t = str_replace('%' . ($i + 1), (string) $v, $this->t); return $this->t; }
        public function __toString(): string { return $this->render(); } }
}
namespace Magento\Framework\Exception { class LocalizedException extends \Exception { public function __construct($p) { parent::__construct((string) $p); } } }
namespace Magento\Framework\HTTP\Client {
    // Fake API: idempotent by client_remote_id, like the real one.
    class Curl { public static array $db = []; public static array $refunds = []; public static string $auth = ''; private $answer; private int $code = 200;
        public function setOption($k, $v) {} public function addHeader($k, $v) { if ($k === 'Authorization') self::$auth = $v; }
        public function post($url, $json) { $b = json_decode($json, true);
            if (str_ends_with($url, '/refund')) { self::$refunds[] = [$url, $b]; $this->answer = ['status' => 'success']; return; }
            $k = $b['client_remote_id']; self::$db[$k] ??= ['id' => 'inv' . (count(self::$db) + 1), 'pay_url' => 'https://pay', 'status' => 'pending',
                'amount' => $b['amount'], 'currency' => $b['currency'], 'expires_at' => date('c', time() + 900)]; $this->answer = self::$db[$k]; }
        public function getStatus() { return $this->code; } public function getBody() { return json_encode($this->answer); } }
}
namespace Magento\Framework\App\Action { interface HttpPostActionInterface {} }
namespace Magento\Framework\App { interface CsrfAwareActionInterface {} interface RequestInterface {} interface CacheInterface {}
    class ObjectManager { public static function getInstance() { return new self; } public function get($c) { return new \Enc; } } }
namespace Magento\Framework\App\Request { class InvalidRequestException {} }
namespace Magento\Framework\Controller\Result { class JsonFactory { public function create() { return new \Result; } } }
namespace Magento\Framework\App\Config { interface ScopeConfigInterface {} }
namespace Magento\Framework\Encryption { interface EncryptorInterface {} }
namespace Magento\Framework\Lock { interface LockManagerInterface {} }
namespace Magento\Sales\Api { interface OrderRepositoryInterface {} }
namespace Magento\Sales\Model { class Order { const STATE_COMPLETE = 'complete'; const STATE_PROCESSING = 'processing';
    public array $d = []; public array $notes = []; public bool $inv = false; public string $state = 'pending_payment'; public $pay;
    public function __construct() { $this->pay = new \Pay; $this->pay->order = $this; }
    public function getId() { return 7; } public function getIncrementId() { return '100'; } public function getGrandTotal() { return 50.0; } public function getOrderCurrencyCode() { return 'USD'; }
    public function hasInvoices() { return $this->inv; } public function getState() { return $this->state; } public function setState($s) { $this->state = $s; return $this; } public function setStatus($s) { return $this; }
    public function isCanceled() { return $this->state === 'canceled'; } public function canCancel() { return !$this->inv && !in_array($this->state, ['holded', 'canceled']); } public function cancel() { $this->state = 'canceled'; }
    public function canHold() { return !in_array($this->state, ['holded', 'canceled']); } public function hold() { $this->state = 'holded'; } public function canUnhold() { return $this->state === 'holded'; } public function unhold() { $this->state = 'pending_payment'; }
    public function canInvoice() { return !$this->inv && !in_array($this->state, ['holded', 'canceled']); } public function getPayment() { return $this->pay; }
    public function getData($k) { return $this->d[$k] ?? null; } public function setData($k, $v) { $this->d[$k] = $v; } public function addCommentToStatusHistory($n) { $this->notes[] = $n; } } }
namespace Magento\Sales\Model\ResourceModel\Order { class CollectionFactory { public static $o; public function create() { return $this; } public function addFieldToFilter($a, $b) { return $this; } public function setPageSize($n) { return $this; } public function getFirstItem() { return self::$o; } } }
namespace Magento\Sales\Model\Order { class Invoice { const CAPTURE_OFFLINE = 'offline'; public $o; public function setRequestedCaptureCase($c) {} public function setTransactionId($t) {} public function register() { $this->o->inv = true; } public function getOrder() { return $this->o; } } }
namespace Magento\Sales\Model\Service { class InvoiceService { public function prepareInvoice($o) { $i = new \Magento\Sales\Model\Order\Invoice; $i->o = $o; return $i; } } }
namespace Magento\Framework\DB { class Transaction { public function addObject($o) { return $this; } public function save() {} } }
namespace Magento\Payment\Model { interface InfoInterface {} }
namespace Magento\Payment\Model\Method { class AbstractMethod { public function getConfigData($k) { return $k === 'bearer_token' ? 'enc:tok' : 'https://api'; } } }
namespace Psr\Log { interface LoggerInterface {} }
namespace {
    function __($t, ...$a) { return new \Magento\Framework\Phrase($t, $a); }
    class Enc implements \Magento\Framework\Encryption\EncryptorInterface { public function decrypt($v) { return str_replace('enc:', '', $v); } }
    class Result { public int $code = 200; public $data; public function setHttpResponseCode($c) { $this->code = $c; return $this; } public function setData($d) { $this->data = $d; return $this; } }
    class Pay implements \Magento\Payment\Model\InfoInterface { public $order; public array $i = []; public $memo; public function getOrder() { return $this->order; } public function getCreditmemo() { return $this->memo; }
        public function setAdditionalInformation($k, $v) { $this->i[$k] = $v; } public function getAdditionalInformation($k) { return $this->i[$k] ?? null; } public function unsAdditionalInformation($k) { unset($this->i[$k]); } }
    class Memo { public function __construct(private float $t) {} public function getGrandTotal() { return $this->t; } public function getCustomerNote() { return ''; } }
    class Req implements \Magento\Framework\App\RequestInterface { public function __construct(private string $b) {} public function getContent() { return $this->b; }
        public function getHeader($h) { return $h === 'X-Renovax-Signature' ? 'sha256=' . hash_hmac('sha256', $this->b, 'sec') : ''; } }
    class Env implements \Magento\Framework\App\Config\ScopeConfigInterface, \Magento\Framework\App\CacheInterface, \Magento\Framework\Lock\LockManagerInterface, \Magento\Sales\Api\OrderRepositoryInterface, \Psr\Log\LoggerInterface {
        public function getValue($p) { return 'enc:sec'; } public function load($k) { return false; } public function save(...$a) {} public function lock($n, $t) { return true; } public function unlock($n) {} public function error($m) { echo "log: $m\n"; } }

    $dir = dirname(__DIR__) . '/Renovax/Payments/';
    require $dir . 'Model/Api/Client.php'; require $dir . 'Controller/Webhook/Index.php'; require $dir . 'Model/Payment.php';
    use Magento\Framework\HTTP\Client\Curl; use Magento\Sales\Model\Order;

    function same($expected, $actual) { if ($expected !== $actual) { fwrite(STDERR, 'FAIL line ' . debug_backtrace()[0]['line'] . ': ' . var_export($actual, true) . "\n"); exit(1); } }
    function webhook(Order $o, array $event): Result {
        \Magento\Sales\Model\ResourceModel\Order\CollectionFactory::$o = $o; $env = new Env;
        $event += ['event_type' => 'invoice.paid', 'status' => 'confirmed', 'invoice_id' => 'a', 'invoice_amount' => '50.00', 'invoice_currency' => 'USD', 'currency' => 'USDT', 'metadata' => ['magento_order_increment' => '100']];
        return (new \Renovax\Payments\Controller\Webhook\Index(new Req(json_encode($event)), new \Magento\Framework\Controller\Result\JsonFactory, $env, new Enc, $env, $env, $env,
            new \Magento\Sales\Model\ResourceModel\Order\CollectionFactory, new \Magento\Sales\Model\Service\InvoiceService, new \Magento\Framework\DB\Transaction, $env))->execute();
    }
    function order(string $invoice = 'a'): Order { $o = new Order; $o->d['renovax_invoice_id'] = $invoice; return $o; }

    // An expired invoice or one with another amount is replaced; a double click gets the same one.
    $c = new \Renovax\Payments\Model\Api\Client('https://api', 'tok'); $p = ['client_remote_id' => '100', 'amount' => '50.00', 'currency' => 'USD'];
    same('inv1', $c->payableInvoice($p)['id']); same('inv1', $c->payableInvoice($p)['id']);
    Curl::$db['100']['status'] = 'expired';
    same('inv2', $c->payableInvoice($p)['id']); same('inv2', $c->payableInvoice($p)['id']);
    same('inv3', $c->payableInvoice(['amount' => '60.00'] + $p)['id']);

    $o = order('b'); same(200, webhook($o, [])->code); same(true, $o->inv); same('a', $o->d['renovax_invoice_id']); // an older invoice was paid
    $o = order(); webhook($o, ['invoice_amount' => '10.00']); same(false, $o->inv); same('holded', $o->state); same(1, count($o->notes));
    $o = order(); webhook($o, ['invoice_currency' => 'EUR']); same(false, $o->inv);
    $o = order(); webhook($o, ['status' => 'pending']); same(false, $o->inv); same('pending_payment', $o->state);
    $o = order(); $o->state = 'canceled'; same(200, webhook($o, [])->code); same(1, count($o->notes));
    $o = order('b'); webhook($o, ['event_type' => 'invoice.expired', 'status' => 'expired']); same('pending_payment', $o->state);
    $o = order(); webhook($o, ['event_type' => 'invoice.expired', 'status' => 'expired']); same('canceled', $o->state);
    $o = order(); webhook($o, ['event_type' => 'invoice.partial']); same('holded', $o->state); webhook($o, ['event_type' => 'invoice.expired']); same('holded', $o->state);
    webhook($o, []); same(true, $o->inv);

    // Full refund: no amount. Partial: only in the currency received.
    $method = new \Renovax\Payments\Model\Payment;
    $o->pay->memo = new Memo(50.0); $method->refund($o->pay, 45.0); same([], end(Curl::$refunds)[1]); same('Bearer tok', Curl::$auth);
    $o->pay->memo = new Memo(20.0); $n = count(Curl::$refunds);
    try { $method->refund($o->pay, 18.0); same('exception', null); } catch (\Magento\Framework\Exception\LocalizedException $e) {} same($n, count(Curl::$refunds));
    $o->pay->i['renovax_received_currency'] = 'USD'; $method->refund($o->pay, 18.0); same('20.00', end(Curl::$refunds)[1]['amount']);
    echo "ok\n";
}

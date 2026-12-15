<?php
/**
 * RenovaxPayments — DHRU Fusion Webhook Receiver
 *
 * Server path:
 *   /modules/callback/renovaxpaymentscallback.php
 *
 * Register this URL as the merchant's webhook_url in RenovaxPayments:
 *   webhook_url = https://your-dhru.com/modules/callback/renovaxpaymentscallback.php
 *
 * Responses:
 *   200 — event processed (or already processed idempotently / ignored).
 *   401 — invalid HMAC signature.
 *   4xx — invalid payload.
 *   5xx — internal error; Renovax retries with backoff.
 *
 * Event handling:
 *   invoice.paid / invoice.overpaid → addpayment(gross), DHRU closes naturally
 *   invoice.partial                  → pending transfers wait for settlement; confirmed short payments credit net
 *   invoice.partial_settled          → rewrite invoice + addpayment + force-close
 *
 */

// Survive connection drops and give DB operations enough time to finish.
ignore_user_abort(true);
set_time_limit(120);

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

define('DEFINE_MY_ACCESS', true);
define('DEFINE_DHRU_FILE', true);
define('ROOTDIR', __DIR__);

include ROOTDIR . '/comm.php';
require ROOTDIR . '/includes/fun.inc.php';
include ROOTDIR . '/includes/gateway.fun.php';
include ROOTDIR . '/includes/invoice.fun.php';

// ---------------------------------------------------------------------------
// Phase 1 — Security + input validation (no DB writes yet).
//   Everything here runs before we flush the response.  If any check fails
//   we send the appropriate 4xx/5xx and stop — RENOVAX Payments will retry on 5xx.
// ---------------------------------------------------------------------------

// 1a) Load gateway config (needed for the HMAC secret).
$GATEWAY = loadGatewayModule('renovaxpayments');
if (empty($GATEWAY) || (isset($GATEWAY['active']) && $GATEWAY['active'] != 1)) {
    rnx_exit(503, array('ok' => false, 'error' => 'gateway_not_active'));
}

$secret = trim($GATEWAY['webhook_secret'] ?? '');
if ($secret === '') {
    rnx_exit(500, array('ok' => false, 'error' => 'webhook_secret_not_configured'));
}

// 1b) Read raw body.
$payload = trim((string) file_get_contents('php://input'));
if ($payload === '') {
    rnx_exit(400, array('ok' => false, 'error' => 'empty_body'));
}

// 1c) Verify HMAC-SHA256 — must happen before any output.
$signatureHeader = $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] ?? '';
$providedSig     = str_replace('sha256=', '', $signatureHeader);
$expectedSig     = hash_hmac('sha256', $payload, $secret);

if ($providedSig === '' || !hash_equals($expectedSig, $providedSig)) {
    rnx_exit(401, array('ok' => false, 'error' => 'invalid_signature'));
}

// 1d) Parse JSON.
$event = json_decode($payload, true);
if (!is_array($event)) {
    rnx_exit(400, array('ok' => false, 'error' => 'invalid_json'));
}

$eventType = $_SERVER['HTTP_X_RENOVAX_EVENT_TYPE'] ?? ($event['event_type'] ?? '');
$invoiceId = $event['invoice_id'] ?? '';
$status    = $event['status']     ?? '';

// Older invoices can still echo previously supplied Telegram credentials.
unset($event['metadata']['dhru_tg_bot'], $event['metadata']['dhru_tg_chat']);
$isSettled = $eventType === 'invoice.partial_settled' && $status === 'partially_settled';
$isPartial = $eventType === 'invoice.partial';
if ($isPartial && $status === 'partially_paid') {
    // Cumulative transfers are reconciled once on final confirmation or settlement.
    rnx_exit(200, array('ok' => true, 'pending_settlement' => true));
}
if (!$isSettled && ($status !== 'confirmed' || !in_array($eventType, array('invoice.paid', 'invoice.overpaid', 'invoice.partial'), true))) {
    rnx_exit(200, array('ok' => true, 'ignored' => true));
}

// 1f) Validate required fields before any DB access.
// invoice_amount es el monto base de la factura (sin markup del merchant).
// Es el valor canónico para acreditar en DHRU.
$invoiceAmount = floatval($event['invoice_amount'] ?? 0);
$amountNet     = floatval($event['amount_net_fiat'] ?? ($event['amount_net'] ?? 0));
$renovaxFee    = floatval($event['fee'] ?? 0);
$txHash        = $event['tx_hash'] ?? '';

$dhruInvoiceId = intval($event['metadata']['dhru_invoiceid'] ?? 0);
if ($dhruInvoiceId <= 0) {
    rnx_exit(400, array('ok' => false, 'error' => 'missing_dhru_invoiceid'));
}

if ($invoiceAmount <= 0) {
    logtransaction('renovaxpayments', $event, 'zero_amount');
    rnx_exit(400, array('ok' => false, 'error' => 'zero_amount'));
}

// ---------------------------------------------------------------------------
// Keep callbacks for this invoice serialized until the payment has been recorded.
$lockName = 'rnx_dhru_' . $dhruInvoiceId;
$locked = dquery("SELECT GET_LOCK('{$lockName}', 5) AS acquired");
if (!$locked || (int) mysqli_fetch_assoc($locked)['acquired'] !== 1) {
    rnx_exit(503, array('ok' => false, 'error' => 'invoice_busy'));
}
register_shutdown_function(function () use ($lockName) {
    dquery("SELECT RELEASE_LOCK('{$lockName}')");
});

if (!dquery('START TRANSACTION')) {
    rnx_exit(503, array('ok' => false, 'error' => 'db_unavailable'));
}

// 3a) Validate invoice belongs to this gateway.
if (!checkinvoiceid($dhruInvoiceId, 'renovaxpayments')) {
    rnx_exit(503, array('ok' => false, 'error' => 'invoice_unavailable'));
}

// 3b) Idempotency: skip if already paid.
$invoice = rnx_get_dhru_invoice($dhruInvoiceId);
if ($invoice && ($invoice['status'] ?? '') === 'Paid') {
    logtransaction('renovaxpayments', $event, 'already_paid');
    rnx_exit(200, array('ok' => true, 'already_paid' => true));
}

// 3c) Idempotency: skip if this transaction ID was already recorded.
$transidUse = preg_match('/^[A-Za-z0-9_\-\.:]{1,128}$/D', (string) $txHash) ? $txHash : $invoiceId;
if (rnx_txid_exists($transidUse)) {
    logtransaction('renovaxpayments', $event, 'already_processed');
    rnx_exit(200, array('ok' => true, 'duplicate' => true));
}
logtransaction('renovaxpayments', $event, 'received');

// 3d) Record payment. DHRU handles open/close based on cumulative
// payments vs invoice total. Only partial_settled rewrites + force-closes
// because the admin decided to settle at the received amount.
$sendEmail = in_array($eventType, array('invoice.paid', 'invoice.overpaid'), true) ? 1 : 0;
$baseDesc = 'RenovaxPayments ' . $eventType;
$noteTx = $txHash !== '' ? "tx:{$txHash}" : null;
$payAmount = $invoiceAmount;
if ($isPartial || $isSettled) {
    $net = $event['amount_net_fiat'] ?? null;
    if ($net === null && ($event['currency'] ?? '') === ($event['invoice_currency'] ?? '')) {
        $net = $event['amount_net'] ?? null;
    }
    if (!is_numeric($net) || $net <= 0) {
        rnx_exit(503, array('ok' => false, 'error' => 'missing_invoice_currency_amount'));
    }
    $payAmount = round((float) $net, 3);
    $gross = $event['amount_received_fiat'] ?? null;
    if ($gross !== null) $renovaxFee = max(0, round((float) $gross - $payAmount, 3));
}

// Admin-forced settlement: rewrite invoice to the settled amount so DHRU
// closes balanced — no debt for the customer, no ghost balance for the merchant.
if ($isSettled) {
    $settledSubtotal = $payAmount;
    $auditNote = sprintf(
        'RENOVAX Payments partial_settled: invoice=%.3f net=%.3f fee=%.3f subtotal=%.3f',
        $invoiceAmount, $amountNet, $renovaxFee, $settledSubtotal
    );
    rnx_rewrite_invoice_from_net($dhruInvoiceId, $settledSubtotal, 0, $settledSubtotal, $auditNote);
    $payAmount = $settledSubtotal;
}

addpayment(
    $dhruInvoiceId,
    $transidUse,
    $payAmount,
    $isSettled ? $renovaxFee : 0,
    'renovaxpayments',
    $sendEmail,
    null,
    $baseDesc,
    null,
    $noteTx
);

if (!rnx_txid_exists($transidUse)) {
    rnx_exit(503, array('ok' => false, 'error' => 'payment_not_recorded'));
}

// 3e) Force-close only for admin settlements.
if ($isSettled) {
    $invoiceAfter = rnx_get_dhru_invoice($dhruInvoiceId);
    if (($invoiceAfter['status'] ?? '') !== 'Paid') {
        processinvoicetopaid($dhruInvoiceId, 0, null, null);
        if ((rnx_get_dhru_invoice($dhruInvoiceId)['status'] ?? '') !== 'Paid') {
            rnx_exit(503, array('ok' => false, 'error' => 'settlement_incomplete'));
        }
    }
}

// 3f) Audit + Telegram notification.
$invoiceAfter = rnx_get_dhru_invoice($dhruInvoiceId);
logtransaction('renovaxpayments', array_merge($event, array(
    '_credited' => array(
        'gross'     => $invoiceAmount,
        'net'       => $amountNet,
        'fee'       => $renovaxFee,
        'status'    => $invoiceAfter['status'] ?? 'unknown',
        'eventType' => $eventType,
    ),
)), 'credited');

if (!dquery('COMMIT')) {
    rnx_exit(503, array('ok' => false, 'error' => 'commit_failed'));
}

// 3g) Telegram notification — if bot token + chat ID configured.
$tgBot  = $GATEWAY['telegram_bot_token'] ?? '';
$tgChat = $GATEWAY['telegram_chat_id'] ?? '';
if ($tgBot !== '' && $tgChat !== '') {
    $tgCur = $event['invoice_currency'] ?? 'USD';
    if ($eventType === 'invoice.partial') {
        $partialMissing = $event['partial']['missing'] ?? '?';
        $tgMsg  = "⚠️ Partial payment received\n";
        $tgMsg .= "Invoice: #{$dhruInvoiceId}\n";
        $tgMsg .= "Paid: " . number_format($amountNet, 2) . " {$tgCur}\n";
        $tgMsg .= "Missing: " . $partialMissing . " {$tgCur}\n";
        $tgMsg .= "Fee: " . number_format($renovaxFee, 2) . " {$tgCur}";
        if ($txHash !== '') {
            $tgMsg .= "\nTx: {$txHash}";
        }
    } elseif ($eventType === 'invoice.partial_settled') {
        $tgMsg  = "🔒 Partial settlement closed\n";
        $tgMsg .= "Invoice: #{$dhruInvoiceId}\n";
        $tgMsg .= "Settled: " . number_format($payAmount, 2) . " {$tgCur}\n";
        $tgMsg .= "Fee: " . number_format($renovaxFee, 2) . " {$tgCur}";
        if ($txHash !== '') {
            $tgMsg .= "\nTx: {$txHash}";
        }
    } else {
        $tgMsg  = "✅ Payment confirmed\n";
        $tgMsg .= "Invoice: #{$dhruInvoiceId}\n";
        $tgMsg .= "Amount: " . number_format($amountNet, 2) . " {$tgCur}\n";
        $tgMsg .= "Fee: " . number_format($renovaxFee, 2) . " {$tgCur}";
        if ($txHash !== '') {
            $tgMsg .= "\nTx: {$txHash}";
        }
    }
    rnx_send_telegram($tgBot, $tgChat, $tgMsg);
}

rnx_exit(200, array('ok' => true));

// ===========================================================================
// Helpers
// ===========================================================================

/**
 * Send a JSON response, set headers, and exit immediately.
 * Used during Phase 1 (before the connection is closed).
 */
function rnx_exit($code, $data)
{
    http_response_code($code);
    header('Content-Type: application/json');
    exit(json_encode($data));
}

function rnx_get_dhru_invoice($order_id)
{
    $id     = intval($order_id);
    $result = dquery("SELECT * FROM `tbl_invoices` WHERE `id` = '{$id}' LIMIT 1");
    if (!$result) return false;
    return mysqli_fetch_assoc($result);
}

function rnx_txid_exists($transid)
{
    if ($transid === '' || $transid === null) return false;
    if (!preg_match('/^[A-Za-z0-9_\-\.:]{1,128}$/', (string) $transid)) {
        return false;
    }
    $result = dquery("SELECT `id` FROM `tbl_transaction` WHERE `transid` = '{$transid}' LIMIT 1");
    if (!$result) rnx_exit(503, array('ok' => false, 'error' => 'transaction_lookup_failed'));
    return mysqli_num_rows($result) > 0;
}

function rnx_rewrite_invoice_from_net($invoiceid, $subtotal, $tax, $total, $note)
{
    $id    = intval($invoiceid);
    $sub   = number_format(floatval($subtotal), 3, '.', '');
    $tx    = number_format(floatval($tax),      3, '.', '');
    $tot   = number_format(floatval($total),    3, '.', '');
    $nSafe = preg_replace('/[\x00-\x1F\x7F\'"\\\\]/', ' ', (string) $note);

    $updated = dquery(
        "UPDATE `tbl_invoices` "
        . "SET `subtotal` = {$sub}, "
        . "    `tax`      = {$tx}, "
        . "    `total`    = {$tot}, "
        . "    `notes`    = CONCAT(IFNULL(`notes`,''), '\n', '{$nSafe}') "
        . "WHERE `id` = {$id} LIMIT 1"
    );
    if (!$updated) rnx_exit(503, array('ok' => false, 'error' => 'invoice_update_failed'));

    $updated = dquery(
        "UPDATE `tbl_invoiceitems` "
        . "SET `amount` = {$sub} "
        . "WHERE `invoiceid` = {$id} AND `type` = 'AddFunds'"
    );
    if (!$updated) rnx_exit(503, array('ok' => false, 'error' => 'item_update_failed'));
}

function rnx_send_telegram($botToken, $chatId, $message)
{
    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $payload = json_encode(array(
        'chat_id'    => $chatId,
        'text'       => $message,
        'parse_mode' => 'HTML',
    ));

    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
        CURLOPT_POSTFIELDS     => $payload,
    ));
    curl_exec($ch);
    curl_close($ch);
}

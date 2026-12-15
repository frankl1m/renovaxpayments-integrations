<?php
/**
 * RENOVAX Payments — WHMCS Webhook Receiver.
 *
 * Server path:
 *   /modules/gateways/callback/renovaxpayments.php
 *
 * Register this URL as the merchant's webhook_url in RENOVAX Payments:
 *   https://YOUR-WHMCS/modules/gateways/callback/renovaxpayments.php
 *
 * Responses:
 *   200 — event processed (or already processed idempotently / ignored).
 *   401 — invalid HMAC signature.
 *   4xx — invalid payload.
 *   503 — temporary failure; RENOVAX Payments retries for about 3 days.
 */

use WHMCS\Database\Capsule;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

$gatewayModuleName = 'renovaxpayments';
$gatewayParams     = getGatewayVariables($gatewayModuleName);

if (!$gatewayParams['type']) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'gateway_not_active']);
    die();
}

$secret = trim($gatewayParams['webhook_secret'] ?? '');
if ($secret === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'webhook_secret_not_configured']);
    die();
}

// 1) Read raw body.
$payload = (string) file_get_contents('php://input');
if ($payload === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty_body']);
    die();
}

// 2) Verify HMAC-SHA256 — must happen before any processing.
$signatureHeader = $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] ?? '';
$providedSig     = str_replace('sha256=', '', $signatureHeader);
$expectedSig     = hash_hmac('sha256', $payload, $secret);

if ($providedSig === '' || !hash_equals($expectedSig, $providedSig)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_signature']);
    die();
}

// 3) Parse JSON.
$event = json_decode($payload, true);
if (!is_array($event)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    die();
}

// The signature covers the body, not the headers.
$eventId   = $event['event_id'] ?? ($_SERVER['HTTP_X_RENOVAX_EVENT_ID'] ?? '');
$eventType = $event['event_type'] ?? '';
$status    = $event['status']     ?? '';
$invoiceId = (int) ($event['metadata']['whmcs_invoiceid'] ?? 0);

if ($invoiceId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing_whmcs_invoiceid']);
    die();
}

// The merchant may serve other shops: an invoice number alone does not say that the payment is for this WHMCS.
$siteKey = function ($url) {
    return rtrim(preg_replace('#^https?://(www\.)?#i', '', strtolower(trim((string) $url))), '/');
};
$eventSite = $siteKey($event['metadata']['whmcs_systemurl'] ?? '');
$thisSite  = $siteKey($gatewayParams['systemurl'] ?? ($CONFIG['SystemURL'] ?? ''));
if ($eventSite !== '' && $thisSite !== '' && $eventSite !== $thisSite) {
    logTransaction($gatewayModuleName, $event, 'Ignored (another WHMCS installation)');
    echo json_encode(['ok' => true, 'ignored' => 'other_installation']);
    die();
}

// 4) Validate the WHMCS invoice exists. checkCbInvoiceID() dies with a logged
//    error if not found.
$invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);

// 5) Idempotency. checkCbTransID() dies silently if the transid was already
//    recorded — RENOVAX Payments can safely re-deliver the same event.
if ($eventId !== '') {
    checkCbTransID($eventId);
}

// 6) Map event_type → action.
$debug      = !empty($gatewayParams['debug']);
$amountFiat = (float) ($event['invoice_amount'] ?? 0);
$txHash     = (string) ($event['tx_hash'] ?? '');

switch ($eventType) {
    case 'invoice.paid':
    case 'invoice.overpaid':
        if ($status !== 'confirmed' || $amountFiat <= 0) {
            logTransaction($gatewayModuleName, $event, 'Skipped (not confirmed)');
            echo json_encode(['ok' => true, 'skipped' => true]);
            die();
        }

        $renovaxId = (string) ($event['invoice_id'] ?? '');
        if ($renovaxId === '') {
            http_response_code(400);
            exit;
        }
        try {
            // Two deliveries at once would both pass checkCbTransID(). MySQL frees the lock when the request ends.
            $lock = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 10) AS ok', ['renovax:' . $renovaxId]);
            if ((int) $lock->ok !== 1) {
                throw new RuntimeException('payment lock timeout');
            }
            checkCbTransID($renovaxId);

            // addInvoicePayment() expects the client's currency. They differ with "Convert To For Processing".
            $from    = strtoupper((string) ($event['invoice_currency'] ?? ''));
            $invoice = Capsule::table('tblinvoices')
                ->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
                ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
                ->where('tblinvoices.id', $invoiceId)
                ->first(['tblcurrencies.id', 'tblcurrencies.code', 'tblinvoices.total']);
            if (!$invoice) {
                throw new RuntimeException('client currency not found');
            }
            $credit = $amountFiat;
            if ($from !== strtoupper($invoice->code)) {
                $fromId = !empty($gatewayParams['convertto'])
                    ? Capsule::table('tblcurrencies')->where('id', $gatewayParams['convertto'])->where('code', $from)->value('id')
                    : null;
                if (!$fromId) {
                    logTransaction($gatewayModuleName, $event, 'Currency mismatch — manual review');
                    echo json_encode(['ok' => true, 'skipped' => 'currency_mismatch']);
                    die();
                }
                $credit = round((float) convertCurrency($amountFiat, $fromId, $invoice->id), 2);
                // Rounding and small rate changes must not leave a few cents unpaid.
                if (abs($credit - (float) $invoice->total) <= (float) $invoice->total * 0.01) {
                    $credit = (float) $invoice->total;
                }
            }
            // `fee` comes in the received currency (USDT, EUR...): keep its share of the payment.
            $received = (float) ($event['amount_received'] ?? 0);
            $feeFiat  = $received > 0 ? round((float) ($event['fee'] ?? 0) / $received * $credit, 2) : 0;

            if (addInvoicePayment($invoiceId, $renovaxId, $credit, $feeFiat, $gatewayModuleName) === false) {
                throw new RuntimeException('addInvoicePayment failed');
            }
        } catch (\Throwable $e) {
            logTransaction($gatewayModuleName, $event + ['error' => $e->getMessage()], 'Error — will be retried');
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => 'temporary_failure']);
            die();
        }
        try {
            // Read by renovaxpayments_refund() to know the currency that was received.
            Capsule::table('tblaccounts')->where('gateway', $gatewayModuleName)->where('transid', $renovaxId)
                ->update(['description' => sprintf('Invoice Payment (received %s %s for %s %s)',
                    $event['amount_received'] ?? '0', strtoupper((string) ($event['currency'] ?? '?')) ?: '?',
                    number_format($amountFiat, 2, '.', ''), $from)]);
        } catch (\Throwable $e) {
            logTransaction($gatewayModuleName, ['error' => $e->getMessage()], 'Received currency not saved');
        }

        $note = ($eventType === 'invoice.overpaid')
            ? sprintf('RENOVAX Payments OVERPAID: gross %s, net %s, fee %s, tx %s',
                $amountFiat, $event['amount_net_fiat'] ?? '', $feeFiat, $txHash ?: 'n/a')
            : sprintf('RENOVAX Payments paid: gross %s, net %s, fee %s, tx %s',
                $amountFiat, $event['amount_net_fiat'] ?? '', $feeFiat, $txHash ?: 'n/a');
        logTransaction($gatewayModuleName, $event + ['note' => $note], 'Successful');
        break;

    case 'invoice.partial':
    case 'invoice.partial_settled':
        logTransaction($gatewayModuleName, $event, 'Partial — manual review');
        break;

    case 'invoice.expired':
        logTransaction($gatewayModuleName, $event, 'Expired');
        break;

    default:
        if ($debug) {
            logTransaction($gatewayModuleName, $event, 'Unhandled: ' . $eventType);
        }
        echo json_encode(['ok' => true, 'ignored' => $eventType]);
        die();
}

http_response_code(200);
echo json_encode(['ok' => true, 'event' => $eventType, 'invoiceid' => $invoiceId]);

<?php
/**
 * RENOVAX Payments — WHMCS Gateway Module.
 *
 * Server path:
 *   /modules/gateways/renovaxpayments.php
 *
 * WHMCS Gateway Module API: https://developers.whmcs.com/payment-gateways/
 *
 * Implements:
 *   renovaxpayments_MetaData()  — module metadata
 *   renovaxpayments_config()    — admin configuration fields
 *   renovaxpayments_link()      — payment button (off-site redirect to RENOVAX Payments)
 *   renovaxpayments_refund()    — refund handler (admin-triggered)
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

// ---------------------------------------------------------------------------
// Module metadata.
// ---------------------------------------------------------------------------
function renovaxpayments_MetaData()
{
    return [
        'DisplayName'                 => 'RENOVAX Payments',
        'APIVersion'                  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage'            => false,
        'RefundSupported'             => true,
    ];
}

// ---------------------------------------------------------------------------
// Admin configuration fields.
// Rendered at: Setup -> Apps & Integrations -> Payment Gateways -> RENOVAX Payments.
// ---------------------------------------------------------------------------
function renovaxpayments_config()
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'RENOVAX Payments — Crypto, Stripe, PayPal & more',
        ],
        'api_base_url' => [
            'FriendlyName' => 'API Base URL',
            'Type'         => 'text',
            'Size'         => '60',
            'Default'      => 'https://payments.renovax.net',
            'Description'  => 'Multi-platform payment gateway. Single checkout with Crypto (USDT, USDC, EURC, DAI on BSC, Ethereum, Polygon, Arbitrum, Base, Optimism, Avalanche, Tron, Solana...), Stripe, PayPal and more. Leave the default in production.',
        ],
        'bearer_token' => [
            'FriendlyName' => 'Bearer Token',
            'Type'         => 'password',
            'Size'         => '80',
            'Description'  => 'Merchant token in RENOVAX Payments. Generate it at: Merchants -> Edit -> API Tokens -> Create. Shown only once — copy and paste here without spaces.',
        ],
        'webhook_secret' => [
            'FriendlyName' => 'Webhook Secret',
            'Type'         => 'password',
            'Size'         => '80',
            'Description'  => 'Merchant HMAC secret (visible on the merchant edit page in RENOVAX Payments). Validates the X-Renovax-Signature header on incoming webhooks. Also register the webhook URL pointing to: https://YOUR-WHMCS/modules/gateways/callback/renovaxpayments.php',
        ],
        'invoice_ttl_minutes' => [
            'FriendlyName' => 'Invoice TTL (minutes)',
            'Type'         => 'text',
            'Size'         => '6',
            'Default'      => '15',
            'Description'  => 'How long the invoice stays valid before expiring if the customer does not pay. Recommended: 15. Range: 1-1440.',
        ],
        'debug' => [
            'FriendlyName' => 'Debug log',
            'Type'         => 'yesno',
            'Description'  => 'Tick to log API requests and webhook events to: Utilities -> Logs -> Gateway Log.',
        ],
    ];
}

// ---------------------------------------------------------------------------
// Internal: render a user-facing error and log via WHMCS logTransaction().
// ---------------------------------------------------------------------------
function _renovaxpayments_error($message, array $context = [])
{
    if (function_exists('logTransaction')) {
        logTransaction('renovaxpayments', $context + ['error' => $message], 'Error');
    }
    return '<p class="text-danger">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
}

// ---------------------------------------------------------------------------
// Internal: HTTP POST to the RENOVAX Payments merchant API. Returns decoded array
// or a string error message ready to render.
// ---------------------------------------------------------------------------
function _renovaxpayments_http_post($url, $payload, $token, $invoiceId)
{
    $jsonPayload = json_encode($payload);
    if ($jsonPayload === false) {
        return _renovaxpayments_error(
            'RENOVAX Payments internal error: could not encode the request payload.',
            ['json_error' => json_last_error_msg(), 'invoiceid' => $invoiceId]
        );
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return _renovaxpayments_error(
            'RENOVAX Payments internal error: could not initialise cURL. Please contact the server administrator.'
        );
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_POSTFIELDS     => $jsonPayload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: RenovaxWHMCS/1.0',
        ],
    ]);

    $body       = curl_exec($ch);
    $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErrno  = curl_errno($ch);
    $curlErr    = curl_error($ch);
    curl_close($ch);

    if ($body === false || $curlErrno !== 0) {
        $userMsg = ($curlErrno === CURLE_OPERATION_TIMEOUTED)
            ? 'RENOVAX Payments did not respond in time. Please try again.'
            : 'RENOVAX Payments could not be reached. Please try again later or contact support.';
        return _renovaxpayments_error($userMsg, [
            'curl_errno' => $curlErrno,
            'curl_error' => $curlErr,
            'invoiceid'  => $invoiceId,
        ]);
    }

    if ($httpStatus === 401 || $httpStatus === 403) {
        return _renovaxpayments_error(
            'RENOVAX Payments authentication failed. Please verify the Bearer Token in Payment Gateways settings.',
            ['http_status' => $httpStatus, 'invoiceid' => $invoiceId]
        );
    }

    if ($httpStatus === 422) {
        $data = json_decode($body, true);
        $apiMsg = is_array($data) && !empty($data['message'] ?? $data['error'] ?? '') ? ($data['message'] ?? $data['error']) : 'Unprocessable request.';
        return _renovaxpayments_error(
            'RENOVAX Payments rejected the request: ' . $apiMsg,
            ['http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body]
        );
    }

    if ($httpStatus < 200 || $httpStatus >= 300) {
        return _renovaxpayments_error(
            'RENOVAX Payments returned an unexpected error. Please try again later or contact support.',
            ['http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body]
        );
    }

    $data = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        return _renovaxpayments_error(
            'RENOVAX Payments returned an invalid response. Please try again later.',
            ['json_error' => json_last_error_msg(), 'body' => substr($body, 0, 500)]
        );
    }

    return $data;
}

// ---------------------------------------------------------------------------
// Payment link.
// WHMCS calls this to render the payment button on the invoice page.
// $params provided by WHMCS includes: amount, currency, invoiceid, returnurl,
// systemurl, clientdetails[], plus the keys defined in renovaxpayments_config().
// ---------------------------------------------------------------------------
function renovaxpayments_link($params)
{
    // WHMCS stores client data with HTML entities (O&#039;Brien).
    $client      = array_map(function ($value) {
        return is_string($value) ? html_entity_decode($value, ENT_QUOTES, 'UTF-8') : $value;
    }, $params['clientdetails'] ?? []);
    $apiBase     = rtrim($params['api_base_url'] ?: 'https://payments.renovax.net', '/');
    $token       = trim($params['bearer_token'] ?? '');
    $ttl         = (int) (($params['invoice_ttl_minutes'] ?? '') ?: 15);
    $invoiceId   = $params['invoiceid'] ?? '';
    $amount      = $params['amount'] ?? 0;
    $currency    = $params['currency'] ?? '';
    $returnUrl   = $params['returnurl'] ?? ($params['systemurl'] ?? '');
    $clientEmail = $client['email'] ?? '';

    if ($token === '') {
        return _renovaxpayments_error(
            'RENOVAX Payments is not configured: Bearer Token is missing. Please set it in Payment Gateways settings.'
        );
    }
    if ($invoiceId === '') {
        return _renovaxpayments_error(
            'RENOVAX Payments could not process the payment: invoice ID is empty.'
        );
    }
    if (!filter_var($apiBase, FILTER_VALIDATE_URL)) {
        return _renovaxpayments_error(
            'RENOVAX Payments is not configured: API Base URL is not a valid URL.',
            ['api_base_url' => $apiBase]
        );
    }
    if ($ttl < 1 || $ttl > 1440) {
        return _renovaxpayments_error(
            'RENOVAX Payments is not configured: Invoice TTL must be between 1 and 1440 minutes.',
            ['invoice_ttl_minutes' => $ttl]
        );
    }

    $payload = [
        'amount'             => number_format((float) $amount, 2, '.', ''),
        'currency'           => $currency,
        'client_remote_id'   => (string) $invoiceId,
        'success_url'        => $returnUrl,
        'cancel_url'         => $returnUrl,
        'order_url'          => $returnUrl,
        'expires_in_minutes' => $ttl,
        'metadata'           => [
            'whmcs_invoiceid' => (string) $invoiceId,
            'whmcs_email'     => $clientEmail,
            'whmcs_systemurl' => $params['systemurl'] ?? '',
        ],
    ] + _renovaxpayments_buyer_fields($clientEmail, [
        'first_name'    => $client['firstname'] ?? '',
        'last_name'     => $client['lastname'] ?? '',
        'phone'         => $client['phonenumber'] ?? '',
        'address_line1' => $client['address1'] ?? '',
        'address_line2' => $client['address2'] ?? '',
        'city'          => $client['city'] ?? '',
        'state'         => $client['state'] ?? '',
        'postal_code'   => $client['postcode'] ?? '',
        'country'       => $client['country'] ?? '',
    ]);

    // The API always answers with the first invoice of a client_remote_id, even if it expired or the amount
    // changed, so a new id is derived from it. WHMCS runs this on every view of the invoice: the derived ids
    // are predictable, so the views share one payable invoice.
    for ($try = 0; $try < 40; $try++) {
        $result = _renovaxpayments_http_post($apiBase . '/api/v1/merchant/invoices', $payload, $token, $invoiceId);
        if (is_string($result)) {
            // Already-rendered error HTML.
            return $result;
        }
        if (empty($result['id']) || empty($result['pay_url'])) {
            return _renovaxpayments_error(
                'RENOVAX Payments returned an incomplete response (missing pay_url). Please try again later.',
                ['invoiceid' => $invoiceId, 'response' => $result]
            );
        }
        if (_renovaxpayments_is_reusable($result, $payload)) {
            break;
        }
        $payload['client_remote_id'] = $invoiceId . '-' . gmdate('Ymd')
            . ($try === 0 ? '' : '-' . substr(hash('sha256', $result['id'] . '|' . $payload['amount']), 0, 16));
    }
    if ($try === 40) {
        return _renovaxpayments_error(
            'RENOVAX Payments could not prepare the payment. Please try again later or contact support.',
            ['invoiceid' => $invoiceId, 'reason' => 'too many expired invoices']
        );
    }

    if (!empty($params['debug'])) {
        logTransaction('renovaxpayments', [
            'invoiceid'   => $invoiceId,
            'renovax_id'  => $result['id'] ?? '',
            'pay_url'     => $result['pay_url'],
        ], 'Invoice Created');
    }

    $payUrl = htmlspecialchars($result['pay_url'], ENT_QUOTES, 'UTF-8');
    $label  = is_callable(['Lang', 'trans'])
        ? \Lang::trans('invoicespaynow')
        : 'Pay Now';

    return '<a class="btn btn-success btn-lg" style="background-color:#198754;border-color:#198754;color:#fff;width:100%;" href="' . $payUrl . '">'
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' &middot; RENOVAX Payments'
         . '</a>';
}

/** Same rules as RenovaxPaymentsClient::isReusable() in the other integrations. */
function _renovaxpayments_is_reusable(array $invoice, array $payload)
{
    $status = (string) ($invoice['status'] ?? 'pending');
    $same   = abs((float) ($invoice['amount'] ?? $payload['amount']) - (float) $payload['amount']) < 0.005
        && strtoupper($invoice['currency'] ?? $payload['currency']) === strtoupper($payload['currency']);
    if ($status === 'pending') {
        return $same && (empty($invoice['expires_at']) || strtotime($invoice['expires_at']) > time());
    }
    if ($status === 'confirmed') {
        return $same; // already paid: its page says so, and a second charge is avoided
    }

    return in_array($status, ['partially_paid', 'authorized', 'under_review', 'receipt_review', 'held'], true);
}

/**
 * Buyer data for the invoice, limited to what the API accepts: a value it rejects would block the payment.
 * Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
 */
function _renovaxpayments_buyer_fields($email, array $billing, array $shipping = array())
{
    $limits = array(
        'first_name' => 80, 'last_name' => 80, 'phone' => 30, 'address_line1' => 200, 'address_line2' => 200,
        'city' => 100, 'state' => 100, 'postal_code' => 20, 'country' => 2,
    );
    $fields = array();
    foreach (array('billing' => $billing, 'shipping' => $shipping) as $type => $address) {
        $address['country'] = preg_match('/^[a-z]{2}$/iD', trim((string) ($address['country'] ?? '')))
            ? strtoupper(trim($address['country'])) : '';
        $clean = array();
        foreach ($limits as $key => $max) {
            if (preg_match('/^.{1,' . $max . '}/us', trim((string) ($address[$key] ?? '')), $match)) {
                $clean[$key] = $match[0];
            }
        }
        if (!isset($clean['address_line1'], $clean['city'], $clean['postal_code'], $clean['country'])) {
            $clean = array_intersect_key($clean, array('first_name' => 1, 'last_name' => 1, 'phone' => 1));
        }
        if ($clean) {
            $fields[$type] = $clean;
        }
    }
    $name = trim(($fields['billing']['first_name'] ?? '') . ' ' . ($fields['billing']['last_name'] ?? ''));
    if ($name !== '') {
        $fields['customer_name'] = preg_match('/^.{1,150}/us', $name, $match) ? $match[0] : '';
    }
    if (filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL)) {
        $fields['customer_email'] = trim((string) $email);
    }
    return $fields;
}

// ---------------------------------------------------------------------------
// Refund.
// WHMCS calls this when the admin clicks "Refund" on a transaction.
// $params['transid'] is the RENOVAX Payments invoice UUID stored at addInvoicePayment time.
// Must return an array with keys: status, rawdata, transid, fees.
// ---------------------------------------------------------------------------
function renovaxpayments_refund($params)
{
    $apiBase   = rtrim($params['api_base_url'] ?: 'https://payments.renovax.net', '/');
    $token     = trim($params['bearer_token'] ?? '');
    $invoiceId = trim($params['transid'] ?? '');
    $amount    = $params['amount'] ?? 0;

    if ($token === '' || $invoiceId === '') {
        return [
            'status'  => 'declined',
            'rawdata' => 'Missing bearer_token or transid.',
            'transid' => $invoiceId,
            'fees'    => 0,
        ];
    }

    $url     = $apiBase . '/api/v1/merchant/invoices/' . rawurlencode($invoiceId) . '/refund';
    // The API refunds in the currency that was received (USDT, EUR...), which may not be the one of the
    // invoice. A full refund sends no amount; a partial one is only possible if both currencies match.
    $paid = \WHMCS\Database\Capsule::table('tblaccounts')
        ->where('gateway', 'renovaxpayments')->where('transid', $invoiceId)->where('amountin', '>', 0)
        ->first(['amountin', 'description']);
    // Written by the callback: "received <amount> <currency> for <amount> <currency>".
    preg_match('/received [\d.]+ (\S+) for ([\d.]+) (\S+?)\)/', $paid->description ?? '', $note);
    $currency = strtoupper($params['currency'] ?? '');
    $isFull   = $paid && (abs((float) $amount - (float) $paid->amountin) < 0.005
        || ($note && $note[3] === $currency && abs((float) $amount - (float) $note[2]) < 0.005));

    if (!$isFull && (!$note || $note[1] !== $currency)) {
        return [
            'status'  => 'declined',
            'rawdata' => 'Partial refund not sent: the payment was received in ' . ($note[1] ?? 'an unknown currency')
                . ' and the refund is in ' . $currency . '. Refund the full amount here, or do the partial refund'
                . ' in the RENOVAX Payments dashboard.',
            'transid' => $invoiceId,
            'fees'    => 0,
        ];
    }
    $payload = $isFull ? new stdClass() : ['amount' => number_format((float) $amount, 2, '.', '')];

    $result = _renovaxpayments_http_post($url, $payload, $token, $invoiceId);
    if (is_array($result) && ($result['status'] ?? '') !== 'success') {
        $result = 'RENOVAX Payments refund failed: ' . ($result['message'] ?? 'unknown error');
    }

    if (is_string($result)) {
        return [
            'status'  => 'declined',
            'rawdata' => strip_tags($result),
            'transid' => $invoiceId,
            'fees'    => 0,
        ];
    }

    return [
        'status'  => 'success',
        'rawdata' => $result,
        'transid' => $result['provider_refund_id'] ?? $invoiceId,
        'fees'    => 0,
    ];
}

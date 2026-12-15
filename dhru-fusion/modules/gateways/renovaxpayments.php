<?php
/**
 * RenovaxPayments — DHRU Fusion Gateway Module
 *
 * Server path:
 *   /modules/gateways/renovaxpayments.php
 *
 * DHRU Fusion auto-loads this file and calls renovaxpayments_config() when the
 * gateway is listed/enabled, and renovaxpayments_link($params) when the
 * customer proceeds to pay.
 *
 * No `defined('DHRU')` guard is used because DHRU Fusion does not define a
 * consistent constant when loading modules (it varies between versions).
 * This file only declares functions, so direct access does nothing.
 */

// ---------------------------------------------------------------------------
// Gateway configuration: fields shown in DHRU admin → Payment Gateways
// ---------------------------------------------------------------------------
function renovaxpayments_config()
{
    return array(
        'name' => array(
            'Type'  => 'System',
            'Value' => 'RENOVAX Payments — Crypto, Stripe, PayPal & more',
        ),
        'api_base_url' => array(
            'Name'        => 'API Base URL',
            'Type'        => 'text',
            'Size'        => '60',
            'Value'       => 'https://payments.renovax.net',
            'Description' => 'Your RENOVAX Payments API URL. Default: https://payments.renovax.net -- change only if self-hosting.'
        ),
        'bearer_token' => array(
            'Name'        => 'Bearer Token',
            'Type'        => 'text',
            'Size'        => '80',
            'Description' => 'Paste your merchant API token here. Get it at: RENOVAX Payments → Merchants → Edit → API Tokens → Create. Shown only ONCE -- copy it before closing the modal.'
        ),
        'webhook_secret' => array(
            'Name'        => 'Webhook Secret',
            'Type'        => 'text',
            'Size'        => '80',
            'Description' => 'Paste your webhook secret here. Find it at: RENOVAX Payments → Merchants → Edit. Webhook URL: https://' . $_SERVER['HTTP_HOST'] . '/renovaxpaymentscallback.php'
        ),
        'fiat_enabled' => array(
            'Name'        => 'Allow fiat methods',
            'Type'        => 'dropdown',
            'Options'     => 'on,off',
            'Value'       => 'on',
            'Description' => 'On = crypto + fiat (Stripe, PayPal, etc). Off = crypto only.'
        ),
        'remote_namespace' => array(
            'Name'        => 'Invoice Reference Prefix',
            'Type'        => 'text',
            'Size'        => '30',
            'Description' => 'Optional. Prevents collisions if you switch platforms. Default empty = auto-detect from the panel URL. Example: dhru1, shopify-store. Keep empty unless migrating.'
        ),
	        'pass_billing' => array(
	            'Name'        => 'Send billing address',
	            'Type'        => 'dropdown',
	            'Options'     => 'on,off',
	            'Value'       => 'off',
	            'Description' => 'On = customer name, email, address and phone are sent to RENOVAX Payments for anti-fraud checks.'
	        ),
	        'telegram_bot_token' => array(
	            'Name'        => 'Telegram Bot Token',
	            'Type'        => 'text',
	            'Size'        => '80',
	            'Description' => 'Optional. Create a bot with @BotFather and paste the token here. Used with Chat ID below to receive instant payment notifications.'
	        ),
	        'telegram_chat_id' => array(
	            'Name'        => 'Telegram Chat ID',
	            'Type'        => 'text',
	            'Size'        => '30',
	            'Description' => 'Optional. Your Telegram chat ID. Send /start to @userinfobot to get it. Both Bot Token and Chat ID must be set.'
	        ),
	    );
	}

// ---------------------------------------------------------------------------
// Internal helper: render a user-facing error message and log the details.
// ---------------------------------------------------------------------------
function _renovaxpayments_error($message, $context = array())
{
    $logParts = array("[renovaxpayments] {$message}");
    foreach ($context as $key => $value) {
        $logParts[] = "{$key}=" . (is_scalar($value) ? $value : json_encode($value));
    }
    error_log(implode(' ', $logParts));

    return '<p style="color:red">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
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
// Payment link: DHRU calls this function to get the HTML (button/form) that
// redirects the customer to the gateway.
//
// Typical $params delivered by DHRU:
//   systemurl    — DHRU panel base URL, e.g. "https://your-dhru.com/"
//   invoiceid    — invoice/transaction id in DHRU
//   amount       — total amount
//   currency     — currency code
//   clientdetails.email — customer's email
//   Plus the keys from renovaxpayments_config(): api_base_url, bearer_token,
//   webhook_secret, invoice_ttl_minutes.
// ---------------------------------------------------------------------------
function renovaxpayments_link($params)
{
    // DHRU Fusion does not apply the config `Value` default if the admin leaves
    // the field blank (it stores ""). That's why we use `?:` which also falls
    // back to the default when the value is an empty string.
    $apiBase     = rtrim(($params['api_base_url'] ?? '') ?: 'https://payments.renovax.net', '/');
    $token       = trim($params['bearer_token'] ?? '');
    $fiatEnabled = strtolower(trim($params['fiat_enabled'] ?? 'on')) !== 'off';
    $passBilling = strtolower(trim($params['pass_billing'] ?? 'off')) === 'on';
    $systemUrl   = rtrim($params['systemurl'] ?? '', '/') . '/';
    $invoiceId   = $params['invoiceid'] ?? '';
    $amount      = $params['amount'] ?? 0;
    $client      = $params['clientdetails'] ?? array();

    // --- Configuration validation -------------------------------------------
    if ($token === '') {
        return _renovaxpayments_error(
            'RenovaxPayments is not configured: Bearer Token is missing. Please set it in Payment Gateways settings.'
        );
    }

    if ($invoiceId === '') {
        return _renovaxpayments_error(
            'RenovaxPayments could not process the payment: invoice ID is empty.',
            array('params_keys' => array_keys($params))
        );
    }

    if (!filter_var($apiBase, FILTER_VALIDATE_URL)) {
        return _renovaxpayments_error(
            'RenovaxPayments is not configured: API Base URL is not a valid URL.',
            array('api_base_url' => $apiBase)
        );
    }

    // DHRU Fusion uses `/viewinvoice/id/{md5(invoiceid)}` (path, not query string).
    $viewInvoiceUrl = $systemUrl . 'viewinvoice/id/' . md5((string) $invoiceId);

    $metadata = array(
        'dhru_invoiceid' => (string) $invoiceId,
        'dhru_systemurl' => $systemUrl,
    );

    $payload = array(
        'amount'             => number_format((float) $amount, 2, '.', ''),
        // currency intentionally omitted — inherited from the merchant's default_currency.
        'client_remote_id'   => (string) $invoiceId,
        'success_url'        => $viewInvoiceUrl,
        'cancel_url'         => $viewInvoiceUrl,
        'order_url'          => $viewInvoiceUrl,
        'fiat_enabled'       => $fiatEnabled,
    );

    // Optional namespace: explícito por config o auto-detectado del success_url.
    $namespace = trim($params['remote_namespace'] ?? '') ?: null;
    if ($namespace) {
        $payload['remote_namespace'] = $namespace;
    }

    // Name and email are always sent; the address and phone only with "Send billing address".
    // DHRU sells digital services, so there is no shipping address.
    $buyer = _renovaxpayments_buyer_fields($client['email'] ?? '', array(
        'first_name'    => $client['firstname'] ?? '',
        'last_name'     => $client['lastname'] ?? '',
        'phone'         => $client['phonenumber'] ?? '',
        'address_line1' => $client['address1'] ?? '',
        'address_line2' => $client['address2'] ?? '',
        'city'          => $client['city'] ?? '',
        'state'         => $client['state'] ?? '',
        'postal_code'   => $client['zip'] ?? '',
        'country'       => $client['country'] ?? '',
    ));
    if (!$passBilling) {
        unset($buyer['billing']);
    }
    $payload += $buyer;

    $payload['metadata'] = $metadata;

    // The API answers with the first invoice of a client_remote_id, even if it expired or the DHRU
    // invoice changed since then. The derived ids are stable, so reloading the page reuses the invoice.
    for ($try = 0; ; $try++) {
        $jsonPayload = json_encode($payload);
        if ($jsonPayload === false) {
            return _renovaxpayments_error(
                'RenovaxPayments internal error: could not encode the request payload.',
                array('json_error' => json_last_error_msg())
            );
        }

        // --- HTTP request --------------------------------------------------------
        $ch = curl_init($apiBase . '/api/merchant/invoices');
        if ($ch === false) {
            return _renovaxpayments_error(
                'RenovaxPayments internal error: could not initialise cURL. Please contact the server administrator.'
            );
        }

        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POSTFIELDS     => $jsonPayload,
            CURLOPT_HTTPHEADER     => array(
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'Accept: application/json',
            ),
        ));

        $body       = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno  = curl_errno($ch);
        $curlErr    = curl_error($ch);
        curl_close($ch);

        // --- cURL-level errors (network, timeout, TLS) --------------------------
        if ($body === false || $curlErrno !== 0) {
            $userMsg = ($curlErrno === CURLE_OPERATION_TIMEOUTED)
                ? 'RenovaxPayments did not respond in time. Please try again.'
                : 'RenovaxPayments could not be reached. Please try again later or contact support.';

            return _renovaxpayments_error($userMsg, array(
                'curl_errno'  => $curlErrno,
                'curl_error'  => $curlErr,
                'invoiceid'   => $invoiceId,
            ));
        }

        // --- HTTP-level errors --------------------------------------------------
        if ($httpStatus === 401) {
            return _renovaxpayments_error(
                'RenovaxPayments authentication failed. Please verify the Bearer Token in Payment Gateways settings.',
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId)
            );
        }

        if ($httpStatus === 402) {
            $data  = json_decode($body, true);
            $apiMsg = is_array($data) && !empty($data['message']) ? $data['message'] : 'Insufficient balance.';
            return _renovaxpayments_error(
                'RenovaxPayments: ' . $apiMsg,
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        if ($httpStatus === 403) {
            $data  = json_decode($body, true);
            $apiMsg = is_array($data) && !empty($data['message']) ? $data['message'] : 'Merchant disabled.';
            return _renovaxpayments_error(
                'RenovaxPayments: ' . $apiMsg,
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        if ($httpStatus === 409) {
            $data  = json_decode($body, true);
            $apiMsg = is_array($data) && !empty($data['message']) ? $data['message'] : 'Duplicate amount.';
            return _renovaxpayments_error(
                'RenovaxPayments: ' . $apiMsg,
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        if ($httpStatus === 422) {
            $data = json_decode($body, true);
            $apiMsg = is_array($data) && !empty($data['message']) ? $data['message'] : 'Unprocessable request.';
            return _renovaxpayments_error(
                'RenovaxPayments rejected the request: ' . $apiMsg,
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            return _renovaxpayments_error(
                'RenovaxPayments returned an unexpected error. Please try again later or contact support.',
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        // --- Response parsing ---------------------------------------------------
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return _renovaxpayments_error(
                'RenovaxPayments returned an invalid response. Please try again later.',
                array('json_error' => json_last_error_msg(), 'body' => substr($body, 0, 500))
            );
        }

        if (!is_array($data) || empty($data['pay_url'])) {
            return _renovaxpayments_error(
                'RenovaxPayments returned an incomplete response (missing pay_url). Please try again later.',
                array('http_status' => $httpStatus, 'invoiceid' => $invoiceId, 'body' => $body)
            );
        }

        if (_renovaxpayments_is_payable($data, $payload['amount'])) {
            break;
        }
        if ($try >= 40 || empty($data['id'])) {
            return _renovaxpayments_error(
                'RenovaxPayments could not create a new payment link. Please contact support.',
                array('invoiceid' => $invoiceId)
            );
        }
        $payload['client_remote_id'] = $invoiceId . '-' . gmdate('Ymd')
            . ($try === 0 ? '' : '-' . substr(hash('sha256', $data['id'] . '|' . $payload['amount']), 0, 16));
    }

    // --- Render payment button ----------------------------------------------
    $payUrl = htmlspecialchars($data['pay_url'], ENT_QUOTES, 'UTF-8');

    // Use DHRU's native translation for "Pay Now" if available; fall back to plain text otherwise.
    global $lng_languag;
    $payNow = isset($lng_languag['invoicespaynow']) ? $lng_languag['invoicespaynow'] : 'Pay Now';

    return '<a class="btn btn-success pt-3 pb-3" style="width:100%;background-color:#198754!important;color:#fff!important;" href="' . $payUrl . '">'
         . $payNow . ' · RENOVAX Payments'
         . '</a>';
}

/** Whether the customer can still use this invoice to pay $amount (or has already paid it). */
function _renovaxpayments_is_payable($invoice, $amount)
{
    $status = isset($invoice['status']) ? $invoice['status'] : 'pending';
    $same   = !isset($invoice['amount']) || abs((float) $invoice['amount'] - (float) $amount) < 0.005;
    if ($status === 'pending') {
        return $same && (empty($invoice['expires_at']) || strtotime($invoice['expires_at']) > time());
    }
    if ($status === 'confirmed') {
        return $same;
    }
    return in_array($status, array('partially_paid', 'authorized', 'under_review', 'receipt_review', 'held'), true);
}

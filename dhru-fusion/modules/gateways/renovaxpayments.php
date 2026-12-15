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

    // --- Billing: name + email always sent if available --------------------
    $custName = trim(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? ''));
    if ($custName !== '') {
        $payload['customer_name'] = $custName;
    }
    $custEmail = trim($client['email'] ?? '');
    if ($custEmail !== '') {
        $payload['customer_email'] = $custEmail;
    }

    // --- Full billing address (AVS / anti-fraud) ---------------------------
    // DHRU field names: address1, city, state, zip, country, phonenumber.
    if ($passBilling) {
        $address1 = trim($client['address1'] ?? '');
        $zip      = trim($client['zip']      ?? '');
        $city     = trim($client['city']     ?? '');
        $country  = trim($client['country']  ?? '');

        // API requires address_line1 + city + postal_code + country together.
        // Skip the whole address block if any required field is missing.
        $hasFullAddress = $address1 !== '' && $zip !== '' && $city !== '' && $country !== '';

        $billing = array();
        foreach (array(
            'first_name'   => 'firstname',
            'last_name'    => 'lastname',
            'address_line1'=> 'address1',
            'city'         => 'city',
            'state'        => 'state',
            'postal_code'  => 'zip',
            'country'      => 'country',
            'phone'        => 'phonenumber',
        ) as $apiKey => $dhruKey) {
            $val = trim($client[$dhruKey] ?? '');
            if ($val === '') continue;

            // Skip address-related fields if the full address is incomplete.
            if (!$hasFullAddress && in_array($apiKey, ['address_line1', 'city', 'state', 'postal_code', 'country'], true)) {
                continue;
            }
            $billing[$apiKey] = $val;
        }
        if (!empty($billing)) {
            $payload['billing'] = $billing;
        }
    }

    $payload['metadata'] = $metadata;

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
    if ($httpStatus === 401 || $httpStatus === 403) {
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

    // --- Render payment button ----------------------------------------------
    $payUrl = htmlspecialchars($data['pay_url'], ENT_QUOTES, 'UTF-8');

    // Use DHRU's native translation for "Pay Now" if available; fall back to plain text otherwise.
    global $lng_languag;
    $payNow = isset($lng_languag['invoicespaynow']) ? $lng_languag['invoicespaynow'] : 'Pay Now';

    return '<a class="btn btn-success pt-3 pb-3" style="width:100%;background-color:#198754!important;color:#fff!important;" href="' . $payUrl . '">'
         . $payNow . ' · RENOVAX Payments'
         . '</a>';
}

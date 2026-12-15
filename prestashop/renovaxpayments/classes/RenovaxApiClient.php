<?php
/**
 * RENOVAX Payments — REST API client.
 *
 * cURL wrapper targeting payments.renovax.net merchant API. Mirrors the
 * auth/error patterns used by the WooCommerce and DHRU Fusion integrations:
 *
 *   POST /api/v1/merchant/invoices            — create invoice
 *   GET  /api/v1/merchant/invoices/{id}       — fetch invoice
 *   POST /api/v1/merchant/invoices/{id}/refund — refund
 *
 * Errors raise RenovaxApiException with a stable code so the caller can
 * branch (renovax_auth, renovax_validation, renovax_http, renovax_json,
 * renovax_transport, renovax_no_token).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxApiException extends Exception
{
    public $renovaxCode;
    public $httpStatus;
    public $apiData;

    public function __construct($renovaxCode, $message, $httpStatus = 0, $apiData = null)
    {
        parent::__construct($message);
        $this->renovaxCode = (string) $renovaxCode;
        $this->httpStatus  = (int) $httpStatus;
        $this->apiData     = $apiData;
    }
}

class RenovaxApiClient
{
    private $apiBase;
    private $token;

    public function __construct($apiBase = null, $token = null)
    {
        $this->apiBase = rtrim((string) ($apiBase !== null ? $apiBase : Configuration::get('RENOVAX_API_BASE_URL')), '/');
        if ($this->apiBase === '') {
            $this->apiBase = 'https://payments.renovax.net';
        }
        $this->token = trim((string) ($token !== null ? $token : Configuration::get('RENOVAX_BEARER_TOKEN')));
    }

    public function createInvoice(array $payload)
    {
        return $this->request('POST', '/api/v1/merchant/invoices', $payload);
    }

    public function getInvoice($invoiceId)
    {
        return $this->request('GET', '/api/v1/merchant/invoices/' . rawurlencode((string) $invoiceId));
    }

    public function refundInvoice($invoiceId, $amount = null, $reason = null)
    {
        $body = array();
        if ($amount !== null && (float) $amount > 0) {
            $body['amount'] = (string) $amount;
        }
        if ($reason !== null && $reason !== '') {
            $body['reason'] = (string) $reason;
        }
        return $this->request('POST', '/api/v1/merchant/invoices/' . rawurlencode((string) $invoiceId) . '/refund', $body);
    }

    private function request($method, $path, ?array $body = null)
    {
        if ($this->token === '') {
            throw new RenovaxApiException(
                'renovax_no_token',
                'Bearer Token is not configured.'
            );
        }

        $url    = $this->apiBase . $path;
        $shop   = Tools::getShopDomainSsl(true, true);
        $userAg = 'RenovaxPS/1.2.1; ' . $shop;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RenovaxApiException('renovax_transport', 'Could not initialise cURL.');
        }

        $headers = array(
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: ' . $userAg,
        );

        $opts = array(
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        );

        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
        }

        curl_setopt_array($ch, $opts);

        $raw       = curl_exec($ch);
        $code      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);
        $curlErr   = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $curlErrno !== 0) {
            RenovaxLogger::error('transport error: ' . $curlErr . ' (errno=' . $curlErrno . ') url=' . $url);
            throw new RenovaxApiException(
                'renovax_transport',
                'RENOVAX Payments could not be reached. Please try again later.'
            );
        }

        $data = json_decode((string) $raw, true);

        if ($code === 401 || $code === 403) {
            RenovaxLogger::error('auth failed: code=' . $code . ' body=' . Tools::substr((string) $raw, 0, 500));
            throw new RenovaxApiException(
                'renovax_auth',
                'RENOVAX Payments authentication failed. Verify the Bearer Token.',
                $code,
                $data
            );
        }

        if ($code === 422) {
            $msg = is_array($data) && !empty($data['message']) ? (string) $data['message'] : 'Unprocessable request.';
            RenovaxLogger::warning('validation rejected: ' . $msg);
            throw new RenovaxApiException('renovax_validation', $msg, $code, $data);
        }

        if ($code < 200 || $code >= 300) {
            RenovaxLogger::error('unexpected status: code=' . $code . ' body=' . Tools::substr((string) $raw, 0, 500));
            throw new RenovaxApiException(
                'renovax_http',
                'RENOVAX Payments returned an unexpected error. Please try again later.',
                $code,
                $data
            );
        }

        if (!is_array($data)) {
            RenovaxLogger::error('invalid JSON response: ' . Tools::substr((string) $raw, 0, 500));
            throw new RenovaxApiException(
                'renovax_json',
                'RENOVAX Payments returned an invalid response.',
                $code
            );
        }

        return $data;
    }

    /**
     * Buyer data for the invoice, limited to what the API accepts: a value it rejects would block the payment.
     * Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
     */
    public static function buyerFields($email, array $billing, array $shipping = array())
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
}

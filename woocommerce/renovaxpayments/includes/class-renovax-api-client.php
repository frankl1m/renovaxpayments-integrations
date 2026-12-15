<?php
/**
 * RENOVAX Payments — REST API client.
 *
 * Thin wrapper around wp_remote_* targeting payments.renovax.net merchant API.
 * Mirrors the auth/error patterns used by the Dhru Fusion integration.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Renovax_API_Client
{
    private $api_base;
    private $token;
    private $logger;

    public function __construct($api_base, $token, $logger = null)
    {
        $this->api_base = rtrim($api_base ?: 'https://payments.renovax.net', '/');
        $this->token    = trim((string) $token);
        $this->logger   = $logger;
    }

    public function create_invoice(array $payload)
    {
        return $this->request('POST', '/api/v1/merchant/invoices', $payload);
    }

    /**
     * Invoice the customer can pay now. The API always answers with the first invoice of a client_remote_id,
     * even if it expired or has another amount, so a new id is derived from it: a double click still gets a
     * single new invoice. Same algorithm as RenovaxPaymentsClient::payableInvoice in the other integrations.
     */
    public function payable_invoice(array $payload)
    {
        $base = $payload['client_remote_id'];
        for ($try = 0; $try < 40; $try++) {
            $invoice = $this->create_invoice($payload);
            if (is_wp_error($invoice) || empty($invoice['id']) || self::is_reusable($invoice, $payload)) {
                return $invoice;
            }
            // Starting again each day keeps the search short for an order that stays unpaid for months.
            $payload['client_remote_id'] = $base . '-' . gmdate('Ymd')
                . ($try === 0 ? '' : '-' . substr(hash('sha256', $invoice['id'] . '|' . $payload['amount']), 0, 16));
        }
        return new WP_Error('renovax_http', __('RENOVAX Payments returned an unexpected error. Please try again later.', 'renovaxpayments'));
    }

    public static function is_reusable(array $invoice, array $payload)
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

    public function get_invoice($invoice_id)
    {
        return $this->request('GET', '/api/v1/merchant/invoices/' . rawurlencode($invoice_id));
    }

    /** $amount is in the currency that was received, which may not be the order currency; null refunds everything. */
    public function refund_invoice($invoice_id, $amount = null)
    {
        $result = $this->request(
            'POST',
            '/api/v1/merchant/invoices/' . rawurlencode($invoice_id) . '/refund',
            $amount === null ? [] : ['amount' => (string) $amount]
        );
        if (!is_wp_error($result) && ($result['status'] ?? '') !== 'success') {
            return new WP_Error('renovax_refund', sprintf(
                /* translators: %s: reason given by the API */
                __('RENOVAX Payments did not accept the refund: %s', 'renovaxpayments'),
                $result['message'] ?? $result['status'] ?? '-'
            ));
        }
        return $result;
    }

    private function request($method, $path, ?array $body = null)
    {
        if ($this->token === '') {
            return new WP_Error('renovax_no_token', __('Bearer Token is not configured.', 'renovaxpayments'));
        }

        $args = [
            'method'  => $method,
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
                'User-Agent'    => 'RenovaxWC/' . RENOVAXPAYMENTS_VERSION . '; ' . home_url('/'),
            ],
        ];

        if ($body !== null) {
            $args['body'] = wp_json_encode((object) $body);
        }

        $url      = $this->api_base . $path;
        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $this->log('error', 'HTTP transport error', [
                'url'   => $url,
                'error' => $response->get_error_message(),
            ]);
            return new WP_Error(
                'renovax_transport',
                __('RENOVAX Payments could not be reached. Please try again later.', 'renovaxpayments')
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw  = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);

        if ($code === 401 || $code === 403) {
            $this->log('error', 'Auth failed', ['code' => $code, 'body' => $raw]);
            return new WP_Error(
                'renovax_auth',
                __('RENOVAX Payments authentication failed. Verify the Bearer Token.', 'renovaxpayments'),
                ['status' => $code]
            );
        }

        if ($code === 422) {
            $msg = is_array($data) && !empty($data['message'])
                ? $data['message']
                : __('Unprocessable request.', 'renovaxpayments');
            $this->log('warning', 'Validation rejected', ['code' => $code, 'body' => $raw]);
            return new WP_Error('renovax_validation', $msg, ['status' => $code, 'data' => $data]);
        }

        if ($code < 200 || $code >= 300) {
            $this->log('error', 'Unexpected status', ['code' => $code, 'body' => $raw]);
            return new WP_Error(
                'renovax_http',
                __('RENOVAX Payments returned an unexpected error. Please try again later.', 'renovaxpayments'),
                ['status' => $code]
            );
        }

        if (!is_array($data)) {
            $this->log('error', 'Invalid JSON response', ['body' => substr($raw, 0, 500)]);
            return new WP_Error(
                'renovax_json',
                __('RENOVAX Payments returned an invalid response.', 'renovaxpayments')
            );
        }

        return $data;
    }

    private function log($level, $message, array $context = [])
    {
        if ($this->logger && method_exists($this->logger, $level)) {
            $this->logger->{$level}('[renovax] ' . $message . ' ' . wp_json_encode($context), ['source' => 'renovaxpayments']);
        }
    }

    /**
     * Buyer data for the invoice, limited to what the API accepts: a value it rejects would block the payment.
     * Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
     */
    public static function buyer_fields($email, array $billing, array $shipping = array())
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

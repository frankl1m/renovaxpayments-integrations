<?php
/**
 * RENOVAX Payments API client.
 *
 * The same file ships with several integrations: edit smm-panel/renovax/lib/RenovaxPaymentsClient.php
 * and copy it over the others (php tests/client.php checks that they match).
 */

if (!class_exists('RenovaxPaymentsClient', false)) {

class RenovaxPaymentsClient
{
    private $apiBase;
    private $token;
    private $userAgent;

    public function __construct($apiBase, $token, $userAgent = 'RenovaxPHP/1.0')
    {
        $this->apiBase   = rtrim(trim((string) $apiBase), '/') ?: 'https://payments.renovax.net';
        $this->token     = trim((string) $token);
        $this->userAgent = $userAgent;
    }

    /**
     * Invoice the customer can pay now. $payload needs amount, client_remote_id and, if known, currency.
     * The API always answers with the first invoice of a client_remote_id, even if it expired or has
     * another amount, so a new id is derived from it: a double click still gets a single new invoice.
     */
    public function payableInvoice(array $payload)
    {
        $base = $payload['client_remote_id'];
        for ($try = 0; $try < 40; $try++) {
            $invoice = $this->request('POST', '/api/v1/merchant/invoices', $payload);
            if (empty($invoice['id']) || empty($invoice['pay_url'])) {
                throw new RuntimeException('RENOVAX Payments returned an incomplete response.');
            }
            if (self::isReusable($invoice, $payload)) {
                return $invoice;
            }
            // Starting again each day keeps the search short for an invoice that stays unpaid for months.
            $payload['client_remote_id'] = $base . '-' . gmdate('Ymd')
                . ($try === 0 ? '' : '-' . substr(hash('sha256', $invoice['id'] . '|' . $payload['amount']), 0, 16));
        }
        throw new RuntimeException('Too many expired invoices for ' . $base);
    }

    public static function isReusable(array $invoice, array $payload)
    {
        $status = (string) ($invoice['status'] ?? 'pending');
        $same   = abs((float) ($invoice['amount'] ?? $payload['amount']) - (float) $payload['amount']) < 0.005
            && (empty($payload['currency']) || strtoupper($invoice['currency'] ?? $payload['currency']) === strtoupper($payload['currency']));
        if ($status === 'pending') {
            return $same && (empty($invoice['expires_at']) || strtotime($invoice['expires_at']) > time());
        }
        if ($status === 'confirmed') {
            return $same; // already paid: its page says so, and a second charge is avoided
        }

        return in_array($status, array('partially_paid', 'authorized', 'under_review', 'receipt_review', 'held'), true);
    }

    /** $amount is in the currency that was received, which may not be the order currency; null refunds everything. */
    public function refund($invoiceId, $amount = null)
    {
        $result = $this->request('POST', '/api/v1/merchant/invoices/' . rawurlencode((string) $invoiceId) . '/refund',
            $amount === null ? array() : array('amount' => (string) $amount));
        if (($result['status'] ?? '') !== 'success') {
            throw new RuntimeException('RENOVAX Payments refund failed: ' . ($result['message'] ?? 'unknown error'));
        }

        return $result;
    }

    /** @return array|null the event, or null if the signature is not valid */
    public static function verifyWebhook($rawBody, $signatureHeader, $secret)
    {
        $secret   = trim((string) $secret);
        $provided = preg_replace('/^sha256=/', '', trim((string) $signatureHeader));
        if ($secret === '' || !hash_equals(hash_hmac('sha256', (string) $rawBody, $secret), $provided)) {
            return null;
        }
        $event = json_decode((string) $rawBody, true);

        return is_array($event) ? $event : null;
    }

    /** Whether a verified event says the invoice was paid in full. */
    public static function isPaid(array $event)
    {
        return in_array($event['event_type'] ?? '', array('invoice.paid', 'invoice.overpaid'), true)
            && ($event['status'] ?? '') === 'confirmed'
            && !empty($event['invoice_id']);
    }

    /** Whether the paid invoice covers $amount: the order may have changed after the invoice was created. */
    public static function covers(array $event, $amount, $currency)
    {
        return strtoupper((string) ($event['invoice_currency'] ?? '')) === strtoupper((string) $currency)
            && (float) ($event['invoice_amount'] ?? 0) > (float) $amount - 0.005;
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

    private function request($method, $path, array $body)
    {
        if ($this->token === '') {
            throw new RuntimeException('RENOVAX Payments: the Bearer Token is not configured.');
        }
        $ch = curl_init($this->apiBase . $path);
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POSTFIELDS     => json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER     => array(
                'Authorization: Bearer ' . $this->token,
                'Accept: application/json',
                'Content-Type: application/json',
                'User-Agent: ' . $this->userAgent,
            ),
        ));
        $raw   = curl_exec($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($raw === false) {
            throw new RuntimeException('RENOVAX Payments could not be reached: ' . $error);
        }
        $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = is_array($data) ? ($data['message'] ?? $data['error'] ?? '') : '';
            throw new RuntimeException('RENOVAX Payments error (HTTP ' . $code . ')' . ($message !== '' ? ': ' . $message : ''));
        }

        return $data;
    }
}

}

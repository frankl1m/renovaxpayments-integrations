<?php
declare(strict_types=1);

namespace Renovax\Payments\Model\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\Curl;

/**
 * RENOVAX Payments — minimal API client.
 * Mirrors the auth/error pattern used by the Dhru and WooCommerce integrations.
 */
class Client
{
    private string $apiBase;
    private string $token;

    public function __construct(string $apiBase, string $token)
    {
        $this->apiBase = rtrim($apiBase ?: 'https://payments.renovax.net', '/');
        $this->token   = trim($token);
    }

    public function createInvoice(array $payload): array
    {
        return $this->request('POST', '/api/v1/merchant/invoices', $payload);
    }

    public function getInvoice(string $id): array
    {
        return $this->request('GET', '/api/v1/merchant/invoices/' . rawurlencode($id));
    }

    public function refundInvoice(string $id, ?float $amount = null, ?string $reason = null): array
    {
        $body = [];
        if ($amount !== null) {
            $body['amount'] = number_format($amount, 2, '.', '');
        }
        if ($reason !== null && $reason !== '') {
            $body['reason'] = $reason;
        }
        return $this->request('POST', '/api/v1/merchant/invoices/' . rawurlencode($id) . '/refund', $body);
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        if ($this->token === '') {
            throw new LocalizedException(__('RENOVAX Payments bearer token is not configured.'));
        }

        $curl = new Curl();
        $curl->setOption(CURLOPT_TIMEOUT, 15);
        $curl->setOption(CURLOPT_CUSTOMREQUEST, $method);
        $curl->addHeader('Authorization', 'Bearer ' . $this->token);
        $curl->addHeader('Accept', 'application/json');
        $curl->addHeader('Content-Type', 'application/json');
        $curl->addHeader('User-Agent', 'RenovaxMagento/1.0');

        $url = $this->apiBase . $path;

        if ($body !== null) {
            $curl->post($url, json_encode($body, JSON_UNESCAPED_SLASHES));
        } else {
            $curl->get($url);
        }

        $status = (int) $curl->getStatus();
        $raw    = (string) $curl->getBody();
        $data   = json_decode($raw, true);

        if ($status === 401 || $status === 403) {
            throw new LocalizedException(__('RENOVAX Payments authentication failed. Verify the Bearer Token.'));
        }
        if ($status === 422) {
            $msg = is_array($data) && !empty($data['message']) ? $data['message'] : 'Unprocessable request';
            throw new LocalizedException(__('RENOVAX Payments rejected the request: %1', $msg));
        }
        if ($status < 200 || $status >= 300) {
            throw new LocalizedException(__('RENOVAX Payments returned an unexpected error (%1).', $status));
        }
        if (!is_array($data)) {
            throw new LocalizedException(__('RENOVAX Payments returned an invalid response.'));
        }
        return $data;
    }

    /**
     * Buyer data for the invoice, limited to what the API accepts: a value it rejects would block the payment.
     * Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
     */
    public static function buyerFields(?string $email, array $billing, array $shipping = []): array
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

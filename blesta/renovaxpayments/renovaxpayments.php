<?php
/**
 * RENOVAX Payments gateway for Blesta.
 */
class Renovaxpayments extends NonmerchantGateway
{
    /**
     * @var array The settings of this gateway
     */
    private $meta;

    public function __construct()
    {
        Loader::load(dirname(__FILE__) . DS . 'lib' . DS . 'RenovaxPaymentsClient.php');
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');
        Loader::loadComponents($this, ['Input', 'Record']);
        Loader::loadModels($this, ['Invoices']);
        Language::loadLang('renovaxpayments', null, dirname(__FILE__) . DS . 'language' . DS);
    }

    public function setCurrency($currency)
    {
        $this->currency = $currency;
    }

    public function setMeta(?array $meta = null)
    {
        $this->meta = $meta;
    }

    public function encryptableFields()
    {
        return ['bearer_token', 'webhook_secret'];
    }

    public function getSettings(?array $meta = null)
    {
        $this->view = $this->makeView('settings', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Form', 'Html']);
        $this->view->set('meta', $meta);
        $this->view->set('webhook_url', Configure::get('Blesta.gw_callback_url') . Configure::get('Blesta.company_id') . '/renovaxpayments/');

        return $this->view->fetch();
    }

    public function editSettings(array $meta)
    {
        $rules = [];
        foreach (['bearer_token', 'webhook_secret'] as $field) {
            $rules[$field] = [
                'empty' => [
                    'rule' => 'isEmpty',
                    'negate' => true,
                    'message' => Language::_('Renovaxpayments.!error.' . $field . '.empty', true)
                ]
            ];
        }
        $this->Input->setRules($rules);
        $this->Input->validates($meta);

        return $meta;
    }

    public function buildProcess(array $contact_info, $amount, ?array $invoice_amounts = null, ?array $options = null)
    {
        $client_id = (string) ($contact_info['client_id'] ?? '');
        $return_url = $options['return_url'] ?? '';

        // What is already paid is part of the id: two equal partial payments of an invoice are two payments.
        $paid = [];
        foreach ($invoice_amounts ?? [] as $invoice) {
            $paid[] = $this->Invoices->get($invoice['id'])->paid ?? 0;
        }
        $invoices = $this->serializeInvoices($invoice_amounts ?? []);
        // A deposit has no invoice to tell it from the next one.
        $key = $invoices === '' ? uniqid('', true) : $invoices . '|' . implode('|', $paid);

        $payload = [
            'amount' => number_format((float) $amount, 2, '.', ''),
            'currency' => $this->currency,
            // The merchant may serve other shops: the hash keeps their numbers apart.
            'client_remote_id' => 'blesta-' . $client_id . '-' . substr(hash('sha256', $this->installation() . $client_id . $key), 0, 24),
            'success_url' => $return_url,
            'cancel_url' => $return_url,
            'metadata' => [
                'blesta_installation' => $this->installation(),
                'blesta_client_id' => $client_id,
                'blesta_invoices' => $invoices
            ]
        ] + RenovaxPaymentsClient::buyerFields($this->clientEmail($contact_info), [
            'first_name' => $contact_info['first_name'] ?? '',
            'last_name' => $contact_info['last_name'] ?? '',
            'address_line1' => $contact_info['address1'] ?? '',
            'address_line2' => $contact_info['address2'] ?? '',
            'city' => $contact_info['city'] ?? '',
            'state' => $contact_info['state']['code'] ?? '',
            'postal_code' => $contact_info['zip'] ?? '',
            'country' => $contact_info['country']['alpha2'] ?? ''
        ]);
        if (($order_url = $this->orderUrl($return_url)) !== null) {
            $payload['order_url'] = $order_url;
        }

        $this->log('buildProcess', json_encode($payload), 'input', true);
        try {
            $payment = $this->client()->payableInvoice($payload);
        } catch (RuntimeException $e) {
            $this->log('buildProcess', $e->getMessage(), 'output', false);
            $this->Input->setErrors(['api' => ['response' => Language::_('Renovaxpayments.!error.api', true)]]);

            return null;
        }
        $this->log('buildProcess', json_encode(['id' => $payment['id'], 'status' => $payment['status'] ?? '']), 'output', true);

        $this->view = $this->makeView('process', 'default', str_replace(ROOTWEBDIR, '', dirname(__FILE__) . DS));
        Loader::loadHelpers($this, ['Html']);
        $this->view->set('pay_url', $payment['pay_url']);

        return $this->view->fetch();
    }

    public function validate(array $get, array $post)
    {
        $event = RenovaxPaymentsClient::verifyWebhook(
            $this->rawBody(),
            $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] ?? '',
            $this->meta['webhook_secret'] ?? ''
        );
        if ($event === null) {
            return $this->reject(401, 'signature');
        }
        $this->log('validate', json_encode($event), 'input', true);

        $meta = $event['metadata'] ?? [];
        if (($meta['blesta_installation'] ?? '') !== $this->installation() || !RenovaxPaymentsClient::isPaid($event)) {
            return $this->reject(200, 'ignored');
        }

        $currency = strtoupper((string) ($event['invoice_currency'] ?? ''));
        $invoices = $this->unserializeInvoices((string) ($meta['blesta_invoices'] ?? ''));
        try {
            // Blesta finds repeated transactions after this call: the lock, held until the request ends, makes it safe.
            $lock = $this->Record->query('SELECT GET_LOCK(?, 10) AS `ok`', 'renovax:' . $event['invoice_id'])->fetch();
            if ((int) ($lock->ok ?? 0) !== 1) {
                return $this->reject(503, 'lock');
            }
            foreach ($invoices as $invoice) {
                $row = $this->Invoices->get($invoice['id']);
                if (!$row || strtoupper($row->currency) !== $currency || (string) $row->client_id !== (string) $meta['blesta_client_id']) {
                    return $this->reject(200, 'mismatch');
                }
            }
        } catch (Throwable $e) {
            $this->log('validate', $e->getMessage(), 'output', false);

            return $this->reject(503, 'lock');
        }

        return [
            'client_id' => $meta['blesta_client_id'],
            'amount' => $event['invoice_amount'],
            'currency' => $currency,
            'invoices' => $invoices,
            'status' => 'approved',
            // refund() needs to know the amount and both currencies.
            'reference_id' => $event['invoice_amount'] . ' ' . $currency . ' ' . strtoupper((string) ($event['currency'] ?? '')),
            'transaction_id' => $event['invoice_id'],
            'parent_transaction_id' => null
        ];
    }

    /**
     * The client is back from the checkout. Only the webhook records the payment.
     */
    public function success(array $get, array $post)
    {
        return [
            'client_id' => $get['client_id'] ?? null,
            'amount' => null,
            'currency' => null,
            'invoices' => null,
            'status' => 'pending',
            'transaction_id' => null,
            'parent_transaction_id' => null
        ];
    }

    public function refund($reference_id, $transaction_id, $amount, $notes = null)
    {
        [$total, $currency, $received] = explode(' ', (string) $reference_id) + ['', '', ''];
        $is_full = $total !== '' && abs((float) $total - (float) $amount) < 0.005;
        // The API refunds in the received currency (USDT, EUR...).
        if (!$is_full && ($received === '' || $received !== $currency)) {
            $this->Input->setErrors(['refund' => ['currency' => Language::_('Renovaxpayments.!error.refund.currency', true, $received)]]);

            return;
        }

        try {
            $result = $this->client()->refund($transaction_id, $is_full ? null : number_format((float) $amount, 2, '.', ''));
        } catch (RuntimeException $e) {
            $this->log('refund', $e->getMessage(), 'output', false);
            $this->Input->setErrors(['refund' => ['response' => $e->getMessage()]]);

            return;
        }
        $this->log('refund', json_encode($result), 'output', true);

        return ['status' => 'refunded', 'reference_id' => $reference_id, 'transaction_id' => $transaction_id];
    }

    public function void($reference_id, $transaction_id, $notes = null)
    {
        $this->Input->setErrors($this->getCommonError('unsupported'));
    }

    protected function rawBody()
    {
        return file_get_contents('php://input');
    }

    /**
     * Ends validate(): Blesta records nothing. RENOVAX Payments only retries a 503 for days.
     */
    private function reject($status, $reason)
    {
        http_response_code($status);
        $this->log('validate', $reason, 'output', $status === 200);
        $this->Input->setErrors(['webhook' => [$reason => Language::_('Renovaxpayments.!error.webhook.' . $reason, true)]]);

        return null;
    }

    /**
     * Identifies this company of this Blesta. The URL would not do: it depends on the domain of each request.
     */
    private function installation()
    {
        return substr(hash('sha256', Configure::get('Blesta.system_key') . '|' . Configure::get('Blesta.company_id')), 0, 16);
    }

    private function clientEmail(array $contact_info)
    {
        if (!empty($contact_info['email'])) {
            return $contact_info['email'];
        }
        Loader::loadModels($this, ['Clients']);

        return $this->Clients->get($contact_info['client_id'] ?? 0)->email ?? '';
    }

    /**
     * Invoice list of the client area. $return_url is https://host/[index.php/]client/pay/received/...
     */
    private function orderUrl($return_url)
    {
        return preg_match('#^(https?://.+?)/pay/#', $return_url, $match) ? $match[1] . '/invoices/' : null;
    }

    private function client()
    {
        return new RenovaxPaymentsClient(
            $this->meta['api_base_url'] ?? '',
            $this->meta['bearer_token'] ?? '',
            'RenovaxBlesta/1.0'
        );
    }

    private function serializeInvoices(array $invoices)
    {
        return implode('|', array_map(function ($invoice) {
            return $invoice['id'] . '=' . $invoice['amount'];
        }, $invoices));
    }

    private function unserializeInvoices($str)
    {
        $invoices = [];
        foreach (array_filter(explode('|', $str)) as $pair) {
            [$id, $amount] = explode('=', $pair, 2) + ['', 0];
            $invoices[] = ['id' => $id, 'amount' => $amount];
        }

        return $invoices;
    }
}

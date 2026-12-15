<?php

/**
 * RENOVAX Payments for FOSSBilling 0.8.x.
 */
require_once __DIR__ . '/lib/RenovaxPaymentsClient.php';

class Payment_Adapter_RenovaxPayments
{
    protected ?Pimple\Container $di = null;

    public function __construct(private $config)
    {
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Crypto, cards, PayPal and more in a single checkout. Copy the IPN Callback URL of this page to the webhook URL of your merchant in RENOVAX Payments.',
            'logo' => [
                'logo' => 'RenovaxPayments/renovaxpayments.png',
                'height' => '30px',
                'width' => '30px',
            ],
            'form' => [
                'api_base_url' => ['text', ['label' => 'API Base URL (empty = https://payments.renovax.net):', 'required' => false]],
                'bearer_token' => ['password', ['label' => 'Bearer Token:', 'secret' => true]],
                'webhook_secret' => ['password', ['label' => 'Webhook Secret:', 'secret' => true]],
            ],
        ];
    }

    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoice_id);
        $amount = $this->di['mod_service']('Invoice')->getTotalWithTax($invoice);

        try {
            $client = new RenovaxPaymentsClient($this->config['api_base_url'] ?? '', $this->config['bearer_token'] ?? '', 'RenovaxFOSSBilling/1.0');
            $payment = $client->payableInvoice([
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => $invoice->currency,
                // The merchant may serve other shops: the hash keeps their invoice numbers apart.
                'client_remote_id' => 'fossbilling-' . substr(md5(INSTANCE_ID), 0, 12) . '-' . $invoice->id,
                'success_url' => $this->config['return_url'],
                'cancel_url' => $this->config['cancel_url'],
                'order_url' => $this->config['invoice_url'] ?? $this->config['cancel_url'],
                'metadata' => [
                    'fossbilling_invoice_id' => (string) $invoice->id,
                    'fossbilling_instance' => INSTANCE_ID,
                ],
            ] + RenovaxPaymentsClient::buyerFields($invoice->buyer_email, [
                'first_name' => $invoice->buyer_first_name,
                'last_name' => $invoice->buyer_last_name,
                'phone' => ltrim($invoice->buyer_phone_cc . ' ' . $invoice->buyer_phone),
                'address_line1' => $invoice->buyer_address,
                'city' => $invoice->buyer_city,
                'state' => $invoice->buyer_state,
                'postal_code' => $invoice->buyer_zip,
                'country' => $invoice->buyer_country,
            ]));
        } catch (RuntimeException $e) {
            $this->di['logger']->error('RENOVAX Payments: %s', $e->getMessage());

            throw new FOSSBilling\Exception('RENOVAX Payments is not available right now. Please try again later.');
        }

        $url = htmlspecialchars($payment['pay_url'], ENT_QUOTES, 'UTF-8');
        $html = '<a class="btn btn-primary" id="renovax_pay" href="' . $url . '">' . __trans('Pay now') . ' &middot; RENOVAX Payments</a>';
        if (!empty($this->config['auto_redirect'])) {
            $html .= '<script>location.href = document.getElementById("renovax_pay").href;</script>';
        }

        return $html;
    }

    /** An exception leaves the transaction in "error", so it can be processed again. */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $event = RenovaxPaymentsClient::verifyWebhook(
            $data['http_raw_post_data'] ?? '',
            $data['server']['HTTP_X_RENOVAX_SIGNATURE'] ?? '',
            $this->config['webhook_secret'] ?? ''
        );
        if ($event === null) {
            throw new FOSSBilling\Exception('RENOVAX Payments: invalid webhook signature', null, 401);
        }

        $renovaxId = (string) ($event['invoice_id'] ?? '');
        if (($event['metadata']['fossbilling_instance'] ?? '') !== INSTANCE_ID || !RenovaxPaymentsClient::isPaid($event)) {
            $this->finish($id, $event, 'Nothing to credit');

            return;
        }

        $lock = ['name' => 'fb:renovax:' . $renovaxId];
        if ((int) $this->di['dbal']->fetchOne('SELECT GET_LOCK(:name, 10)', $lock) !== 1) {
            throw new FOSSBilling\Exception('RENOVAX Payments: timed out waiting for the payment lock', null, 503);
        }
        try {
            $this->credit((int) $id, $event, $renovaxId);
        } catch (FOSSBilling\InformationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // FOSSBilling answers 200 to an error without an HTTP code, and then nobody sends the webhook again.
            throw new FOSSBilling\Exception('RENOVAX Payments: ' . $e->getMessage(), null, 503);
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(:name)', $lock);
        }
    }

    private function credit(int $id, array $event, string $renovaxId): void
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) ($event['metadata']['fossbilling_invoice_id'] ?? 0), 'Invoice not found');
        $client = $this->di['db']->getExistingModelById('Client', $invoice->client_id, 'Client not found');
        $amount = (float) ($event['invoice_amount'] ?? 0);
        $currency = strtoupper((string) ($event['invoice_currency'] ?? ''));
        // Funds are kept in the currency of the client.
        if ($amount <= 0 || $currency !== strtoupper((string) $invoice->currency) || $currency !== strtoupper((string) $client->currency)) {
            throw new FOSSBilling\InformationException('RENOVAX Payments: the payment is in another currency, review it by hand');
        }

        // The funds carry the RENOVAX id, so a repeated or half-processed webhook never adds them twice.
        $description = 'RENOVAX Payments ' . $renovaxId;
        $isCredited = $this->di['dbal']->fetchOne(
            'SELECT id FROM client_balance WHERE client_id = :client AND description = :description',
            ['client' => $client->id, 'description' => $description]
        );
        if (!$isCredited) {
            $this->di['mod_service']('Client')->addFunds($client, $amount, $description, ['type' => 'transaction', 'rel_id' => $id]);
        }

        $invoices = $this->di['mod_service']('Invoice');
        if ($invoices->isInvoiceTypeDeposit($invoice)) {
            $invoices->markAsPaid($invoice);
        } else {
            if (!$invoice->approved) {
                $invoices->approveInvoice($invoice, ['use_credits' => false]);
            }
            $invoices->payInvoiceWithCredits($invoice);
        }

        $this->finish($id, $event, $isCredited ? 'Already credited' : 'Credited', $isCredited ? 0 : $amount, $invoice->id);
    }

    private function finish($id, array $event, string $note, float $amount = 0, $invoiceId = null): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        $tx->invoice_id = $invoiceId ?? $tx->invoice_id;
        $tx->txn_id = $event['invoice_id'] ?? null;
        $tx->txn_status = $event['status'] ?? null;
        $tx->type = 'payment';
        $tx->amount = $amount;
        $tx->currency = $event['invoice_currency'] ?? null;
        $tx->note = $note . ' (' . ($event['event_type'] ?? '') . ')';
        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->error = null;
        $tx->error_code = null;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }
}

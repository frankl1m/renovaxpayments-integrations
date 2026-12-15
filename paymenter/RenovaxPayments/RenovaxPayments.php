<?php

namespace Paymenter\Extensions\Gateways\RenovaxPayments;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RenovaxPaymentsClient;

require_once __DIR__ . '/lib/RenovaxPaymentsClient.php';

#[ExtensionMeta(
    name: 'RENOVAX Payments',
    description: 'Crypto, cards, PayPal and more in a single checkout.',
    version: '1.0.0',
    author: 'RENOVAX',
    url: 'https://payments.renovax.net'
)]
class RenovaxPayments extends Gateway
{
    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'api_base_url',
                'label' => 'API Base URL',
                'type' => 'text',
                'default' => 'https://payments.renovax.net',
                'required' => true,
            ],
            [
                'name' => 'bearer_token',
                'label' => 'Bearer Token',
                'type' => 'text',
                'encrypted' => true,
                'description' => 'RENOVAX Payments: Merchants > Edit > API Tokens.',
                'required' => true,
            ],
            [
                'name' => 'webhook_secret',
                'label' => 'Webhook Secret',
                'type' => 'text',
                'encrypted' => true,
                'description' => 'Set this webhook URL in your merchant: ' . url('/extensions/renovaxpayments/webhook'),
                'required' => true,
            ],
        ];
    }

    public function pay(Invoice $invoice, $total)
    {
        $user = $invoice->user;
        $data = $user->properties()->pluck('value', 'key');
        $page = route('invoices.show', $invoice);

        return $this->client()->payableInvoice([
            'amount' => number_format((float) $total, 2, '.', ''),
            'currency' => $invoice->currency_code,
            'client_remote_id' => 'paymenter-' . $this->installation() . '-' . $invoice->id,
            'success_url' => $page . '?checkPayment=true',
            'cancel_url' => $page,
            'order_url' => $page,
            'metadata' => [
                'paymenter_invoice_id' => (string) $invoice->id,
                'paymenter_installation' => $this->installation(),
            ],
        ] + RenovaxPaymentsClient::buyerFields($user->email, [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'phone' => $data['phone'] ?? '',
            'address_line1' => $data['address'] ?? '',
            'address_line2' => $data['address2'] ?? '',
            'city' => $data['city'] ?? '',
            'state' => $data['state'] ?? '',
            'postal_code' => $data['zip'] ?? '',
            // Paymenter stores the name of the country.
            'country' => array_search($data['country'] ?? '', config('app.countries', []), true) ?: ($data['country'] ?? ''),
        ]))['pay_url'];
    }

    public function webhook(Request $request)
    {
        try {
            $event = RenovaxPaymentsClient::verifyWebhook(
                $request->getContent(),
                $request->header('X-Renovax-Signature'),
                $this->config('webhook_secret')
            );
            if ($event === null) {
                return response()->json(['error' => 'invalid_signature'], 401);
            }
            if (($event['metadata']['paymenter_installation'] ?? '') !== $this->installation() || !RenovaxPaymentsClient::isPaid($event)) {
                return response()->json(['ignored' => true]);
            }

            $invoice = Invoice::find($event['metadata']['paymenter_invoice_id'] ?? 0);
            $currency = strtoupper((string) ($event['invoice_currency'] ?? ''));
            $amount = (float) ($event['invoice_amount'] ?? 0);
            if (!$invoice || $currency !== strtoupper($invoice->currency_code) || $amount <= 0) {
                Log::error('RENOVAX Payments: paid but not credited, review it by hand', ['event' => $event]);

                return response()->json(['ignored' => 'invoice_mismatch']);
            }

            // refund() needs the received currency: it goes next to the id when it is not the one of the invoice.
            $received = strtoupper((string) ($event['currency'] ?? '')) ?: $currency;
            $transactionId = $event['invoice_id'] . ($received === $currency ? '' : ' ' . $received);
            // The fee comes in the received currency: keep its share of the payment.
            $gross = (float) ($event['amount_received'] ?? 0);
            $fee = $gross > 0 ? round((float) ($event['fee'] ?? 0) / $gross * $amount, 2) : null;

            // addPayment() locks the invoice and does not repeat a transaction id.
            ExtensionHelper::addPayment($invoice, 'RenovaxPayments', $amount, $fee, $transactionId);

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            report($e);

            // RENOVAX Payments retries a 503 for about 3 days, and a 500 only 3 times.
            return response()->json(['error' => 'temporary_failure'], 503);
        }
    }

    public function supportsRefunds(): bool
    {
        return true;
    }

    public function refund(InvoiceTransaction $transaction, $amount): bool
    {
        [$id, $received] = explode(' ', (string) $transaction->transaction_id, 2) + ['', null];
        $isFull = (float) $transaction->refunded_amount == 0 && abs((float) $transaction->amount - (float) $amount) < 0.005;
        if (!$isFull && $received) {
            throw new Exception("The payment was received in $received: refund the full amount here, or do the partial refund in the RENOVAX Payments dashboard.");
        }

        $this->client()->refund($id, $isFull ? null : number_format((float) $amount, 2, '.', ''));

        return true;
    }

    /** The merchant may serve other shops: this keeps their invoice numbers apart, whatever the domain is. */
    private function installation(): string
    {
        return substr(hash('sha256', 'renovaxpayments' . config('app.key')), 0, 12);
    }

    private function client(): RenovaxPaymentsClient
    {
        return new RenovaxPaymentsClient($this->config('api_base_url'), $this->config('bearer_token'), 'RenovaxPaymenter/1.0');
    }
}

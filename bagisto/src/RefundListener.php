<?php

namespace Renovax\Bagisto;

use Illuminate\Http\Exceptions\HttpResponseException;
use RuntimeException;

/** Runs inside the transaction that records the refund: if the money is not returned, nothing is recorded. */
class RefundListener
{
    public function __construct(protected Renovax $renovax) {}

    public function handle($refund): void
    {
        $order = $refund->order;
        if ($order->payment->method !== 'renovax' || ! $this->renovax->getConfigData('auto_refund')) {
            return;
        }
        $invoice  = (string) ($order->payment->additional['renovax_invoice_id'] ?? '');
        $received = strtoupper($order->payment->additional['renovax_currency'] ?? '');
        $full     = $refund->base_grand_total > $order->base_grand_total - 0.005;

        try {
            if (! $full && $received !== strtoupper($order->order_currency_code)) {
                throw new RuntimeException(trans('renovax::app.refund-currency', ['received' => $received, 'currency' => $order->order_currency_code]));
            }
            $this->renovax->client()->refund($invoice, $full ? null : number_format((float) $refund->grand_total, 2, '.', ''));
        } catch (RuntimeException $e) {
            session()->flash('error', trans('renovax::app.refund-failed', ['error' => $e->getMessage()]));

            throw new HttpResponseException(redirect()->back());
        }
        Renovax::note($order, trans('renovax::app.refunded', [
            'amount'  => number_format((float) $refund->grand_total, 2, '.', '').' '.$order->order_currency_code,
            'invoice' => $invoice,
        ]));
    }
}

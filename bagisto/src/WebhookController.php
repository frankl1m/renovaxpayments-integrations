<?php

namespace Renovax\Bagisto;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RenovaxPaymentsClient;
use Throwable;
use Webkul\Checkout\Repositories\CartRepository;
use Webkul\Sales\Contracts\Order;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Repositories\OrderTransactionRepository;

class WebhookController
{
    public function __construct(
        protected OrderRepository $orders,
        protected InvoiceRepository $invoices,
        protected OrderTransactionRepository $transactions,
        protected CartRepository $carts,
        protected Renovax $renovax,
    ) {}

    public function __invoke(Request $request)
    {
        $event = RenovaxPaymentsClient::verifyWebhook(
            $request->getContent(), $request->header('X-Renovax-Signature'), $this->renovax->getConfigData('webhook_secret')
        );
        if ($event === null) {
            return response()->json(['result' => 'invalid_signature'], 401);
        }
        $id  = (string) ($event['metadata']['bagisto_order_id'] ?? '');
        $key = (string) ($event['metadata']['bagisto_order_key'] ?? '');
        if ($id === '' || ! hash_equals(Renovax::key($id), $key)) {
            return response()->json(['result' => 'not_an_order_of_this_shop']);
        }

        try {
            $result = Cache::lock('renovax.order.'.$id, 60)->block(10, fn () => DB::transaction(
                fn () => $this->apply($this->orders->findOrFail((int) $id), $event)
            ));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['result' => 'temporary_error'], 503); // it will be sent again
        }

        return response()->json(['result' => $result]);
    }

    private function apply(Order $order, array $event): string
    {
        $type    = (string) ($event['event_type'] ?? '');
        $invoice = (string) ($event['invoice_id'] ?? '');
        $waiting = $order->status === 'pending_payment';

        if ($type === 'invoice.expired') {
            if ($waiting && $invoice === ($order->payment->additional['renovax_invoice_id'] ?? null)) {
                $this->orders->cancel($order);

                return 'canceled';
            }

            return 'ignored';
        }
        if (! in_array($type, ['invoice.paid', 'invoice.overpaid', 'invoice.partial', 'invoice.partial_settled'], true)) {
            return 'ignored';
        }

        $data = [
            'received' => isset($event['amount_received_fiat'])
                ? $event['amount_received_fiat'].' '.($event['invoice_currency'] ?? '')
                : ($event['amount_received'] ?? '?').' '.($event['currency'] ?? ''),
            'invoice'  => $invoice,
            'tx'       => $event['tx_hash'] ?? '-',
        ];
        $paid = $this->transactions->findOneWhere(['order_id' => $order->id, 'payment_method' => 'renovax']);
        if ($paid) {
            if ($paid->transaction_id === $invoice) {
                return 'duplicate';
            }
            Renovax::note($order, trans('renovax::app.second', $data));

            return 'second_payment';
        }
        // "pending" is an order under review: its invoice was short, or it was changed by hand.
        if (! in_array($order->status, ['pending_payment', 'pending'], true)) {
            Renovax::note($order, trans('renovax::app.not-payable', $data));

            return 'review';
        }
        $this->carts->update(['is_active' => false], $order->cart_id);
        if (! RenovaxPaymentsClient::isPaid($event)
            || ! RenovaxPaymentsClient::covers($event, round((float) $order->grand_total, 2), $order->order_currency_code)) {
            if ($waiting) {
                $this->orders->updateOrderStatus($order, 'pending');
            }
            Renovax::note($order, trans('renovax::app.review', $data));

            return 'review';
        }

        // The refund goes to the invoice that has the money, which may not be the last one.
        $order->payment->update(['additional' => [
            'renovax_invoice_id' => $invoice,
            'renovax_currency'   => (string) ($event['currency'] ?? ''),
        ]]);
        $shopInvoice = $this->invoices->create([
            'order_id' => $order->id,
            'invoice'  => ['items' => $order->items->pluck('qty_to_invoice', 'id')->all()],
        ]);
        $this->transactions->create([
            'transaction_id' => $invoice,
            'status'         => 'paid',
            'type'           => 'renovax',
            'payment_method' => 'renovax',
            'order_id'       => $order->id,
            'invoice_id'     => $shopInvoice->id,
            'amount'         => $order->base_grand_total,
            'data'           => json_encode(array_intersect_key($event, array_flip(
                ['invoice_id', 'amount_received', 'currency', 'amount_received_fiat', 'invoice_amount', 'invoice_currency', 'driver', 'tx_hash']
            ))),
        ]);
        Renovax::note($order, trans('renovax::app.'.($type === 'invoice.overpaid' ? 'overpaid' : 'paid'), $data));

        return 'paid';
    }
}

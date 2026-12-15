<?php

namespace Renovax\Lunar;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Lunar\Base\DataTransferObjects\PaymentAuthorize;
use Lunar\Events\PaymentAttemptEvent;
use Lunar\Facades\DB;
use Lunar\Models\Contracts\Order as OrderContract;
use Lunar\Models\Order;
use RenovaxPaymentsClient;
use Throwable;

class WebhookController
{
    public function __invoke(Request $request)
    {
        $event = RenovaxPaymentsClient::verifyWebhook(
            $request->getContent(), $request->header('X-Renovax-Signature'), config('renovax.webhook_secret')
        );
        if ($event === null) {
            return response()->json(['result' => 'invalid_signature'], 401);
        }
        $id  = (string) ($event['metadata']['lunar_order_id'] ?? '');
        $key = (string) ($event['metadata']['lunar_order_key'] ?? '');
        if ($id === '' || ! hash_equals(RenovaxPayment::key($id), $key)) {
            return response()->json(['result' => 'not_an_order_of_this_shop']);
        }

        try {
            $cartId = Order::modelClass()::findOrFail((int) $id)->cart_id;
            $result = Cache::lock(RenovaxPayment::lockName($cartId), 60)->block(10, fn () => DB::transaction(
                fn () => $this->apply(Order::modelClass()::findOrFail((int) $id), $event)
            ));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['result' => 'temporary_error'], 503); // it will be sent again
        }
        if ($result === 'paid') {
            rescue(fn () => PaymentAttemptEvent::dispatch(new PaymentAuthorize(true, null, (int) $id, 'renovax')));
        }

        return response()->json(['result' => $result]);
    }

    private function apply(OrderContract $order, array $event): string
    {
        // An expired invoice changes nothing: the order is still a draft, and paying again gives it a new invoice.
        if (! in_array($event['event_type'] ?? '', ['invoice.paid', 'invoice.overpaid', 'invoice.partial', 'invoice.partial_settled'], true)) {
            return 'ignored';
        }
        $invoice = (string) ($event['invoice_id'] ?? '');
        $data    = [
            'received' => isset($event['amount_received_fiat'])
                ? $event['amount_received_fiat'].' '.($event['invoice_currency'] ?? '')
                : ($event['amount_received'] ?? '?').' '.($event['currency'] ?? ''),
            'invoice'  => $invoice,
            'tx'       => $event['tx_hash'] ?? '-',
        ];

        $paid = $order->captures()->where(['driver' => 'renovax', 'success' => true])->first();
        if ($paid) {
            return $paid->reference === $invoice ? 'duplicate' : $this->note($order, 'second', $data, 'second_payment');
        }
        if ($order->isPlaced() && $order->status !== config('renovax.review_status')) {
            return $this->note($order, 'not-payable', $data, 'review');
        }
        if (! RenovaxPaymentsClient::isPaid($event)
            || ! RenovaxPaymentsClient::covers($event, RenovaxPayment::amount($order), $order->currency_code)) {
            // Placed, so that the customer cannot change an order that already has money.
            $order->update(['status' => config('renovax.review_status'), 'placed_at' => $order->placed_at ?? now()]);

            return $this->note($order, 'review', $data, 'review');
        }

        $order->transactions()->create([
            'success'     => true,
            'type'        => 'capture',
            'driver'      => 'renovax',
            'amount'      => $order->total->value,
            'reference'   => $invoice,
            'status'      => 'paid',
            'card_type'   => 'renovax',
            'captured_at' => now(),
            'meta'        => array_intersect_key($event, array_flip(
                ['amount_received', 'currency', 'amount_received_fiat', 'invoice_amount', 'invoice_currency', 'driver', 'tx_hash']
            )),
        ]);
        $order->update(['status' => config('renovax.paid_status'), 'placed_at' => $order->placed_at ?? now()]);

        return $this->note($order, $event['event_type'] === 'invoice.overpaid' ? 'overpaid' : 'paid', $data, 'paid');
    }

    /** Comment in the timeline of the order, once even if the event is repeated. */
    private function note(OrderContract $order, string $message, array $data, string $result): string
    {
        $text = __('renovax::messages.'.$message, $data);
        if (! $order->activities()->where('event', 'comment')->get()->contains(fn ($log) => ($log->properties['content'] ?? '') === $text)) {
            activity()->useLog('lunarpanel')->performedOn($order)->event('comment')->withProperties(['content' => $text])->log('comment');
        }

        return $result;
    }
}

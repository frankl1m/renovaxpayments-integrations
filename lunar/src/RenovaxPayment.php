<?php

namespace Renovax\Lunar;

use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Lunar\Base\DataTransferObjects\PaymentAuthorize;
use Lunar\Base\DataTransferObjects\PaymentCapture;
use Lunar\Base\DataTransferObjects\PaymentRefund;
use Lunar\Models\Contracts\Cart;
use Lunar\Models\Contracts\Order;
use Lunar\Models\Contracts\Transaction;
use Lunar\PaymentTypes\AbstractPayment;
use RenovaxPaymentsClient;
use RuntimeException;

class RenovaxPayment extends AbstractPayment
{
    /**
     * Page where the customer pays this cart. Its draft order is updated if the cart changed, and is
     * placed when the payment arrives. Throws CartException if the cart is not ready to be ordered.
     */
    public function payUrl(Cart $cart): string
    {
        return Cache::lock(self::lockName($cart->id), 60)->block(20, function () use ($cart) {
            $order   = $cart->createOrder();
            $payload = [
                'amount'             => self::amount($order),
                'currency'           => $order->currency_code,
                'client_remote_id'   => 'lunar-'.$order->id,
                'success_url'        => route('renovax.return', [$order->id, self::key($order->id)]),
                'cancel_url'         => url(config('renovax.cancel_url')),
                'expires_in_minutes' => max(1, min(1440, (int) config('renovax.ttl') ?: 15)),
                'metadata'           => ['lunar_order_id' => (string) $order->id, 'lunar_order_key' => self::key($order->id)],
            ];
            if ($order->user_id && config('renovax.order_url')) {
                $payload['order_url'] = url(str_replace('{order}', $order->id, config('renovax.order_url')));
            }

            return $this->client()->payableInvoice($payload + RenovaxPaymentsClient::buyerFields(
                $order->billingAddress?->contact_email ?: ($order->shippingAddress?->contact_email ?: $order->user?->email),
                $this->address($order->billingAddress),
                $this->address($order->shippingAddress)
            ))['pay_url'];
        });
    }

    /** Only says whether the order is paid: the webhook is what records the payment. */
    public function authorize(): ?PaymentAuthorize
    {
        $order = $this->order ?? $this->cart?->completedOrder()->first() ?? $this->cart?->draftOrder()->first();
        $paid  = (bool) $order?->captures()->where(['driver' => 'renovax', 'success' => true])->exists();

        return new PaymentAuthorize($paid, $paid ? null : __('renovax::messages.not-paid'), $order?->id, 'renovax');
    }

    /** RENOVAX Payments charges at once, there is nothing to capture later. */
    public function capture(Transaction $transaction, $amount = 0): PaymentCapture
    {
        return new PaymentCapture(true);
    }

    /** $amount is in the smallest unit of the order currency. */
    public function refund(Transaction $transaction, int $amount = 0, $notes = null): PaymentRefund
    {
        $order    = $transaction->order;
        $received = (string) ($transaction->meta['currency'] ?? '');
        $full     = $amount >= $transaction->amount->value;

        if (! $full && strtoupper($received) !== strtoupper($order->currency_code)) {
            return $this->refused(__('renovax::messages.refund-currency', ['received' => $received, 'currency' => $order->currency_code]));
        }
        try {
            $result = $this->client()->refund(
                $transaction->reference,
                $full ? null : number_format($amount / $order->currency->factor, 2, '.', '')
            );
        } catch (RuntimeException $e) {
            return $this->refused(__('renovax::messages.refund-failed', ['error' => $e->getMessage()]));
        }
        $order->transactions()->create([
            'parent_transaction_id' => $transaction->id,
            'success'               => true,
            'type'                  => 'refund',
            'driver'                => 'renovax',
            'amount'                => $amount,
            'reference'             => $result['provider_refund_id'] ?? $transaction->reference,
            'status'                => 'refunded',
            'notes'                 => $notes,
            'card_type'             => 'renovax',
        ]);

        return new PaymentRefund(true);
    }

    /** The order page of Lunar 1.5 stops before showing why a refund failed, so it is shown from here. */
    private function refused(string $message): PaymentRefund
    {
        if (class_exists(Filament::class) && Filament::auth()->check()) {
            Notification::make()->danger()->persistent()->title($message)->send();
        }

        return new PaymentRefund(false, $message);
    }

    /** Proves that an order number comes from this store: other stores of the same merchant repeat the numbers. */
    public static function key($orderId): string
    {
        return hash_hmac('sha256', 'renovax-order-'.$orderId, config('app.key'));
    }

    /** One lock for both sides: the cart must not rewrite the order while its payment is being recorded. */
    public static function lockName($cartId): string
    {
        return 'renovax.cart.'.$cartId;
    }

    public static function amount(Order $order): string
    {
        return number_format($order->total->value / $order->currency->factor, 2, '.', '');
    }

    private function client(): RenovaxPaymentsClient
    {
        return new RenovaxPaymentsClient(config('renovax.api_base'), config('renovax.token'), 'RenovaxLunar/1.0.0');
    }

    private function address($address): array
    {
        return $address ? [
            'first_name'    => $address->first_name,
            'last_name'     => $address->last_name,
            'phone'         => $address->contact_phone,
            'address_line1' => $address->line_one,
            'address_line2' => trim($address->line_two.' '.$address->line_three),
            'city'          => $address->city,
            'state'         => $address->state,
            'postal_code'   => $address->postcode,
            'country'       => $address->country?->iso2,
        ] : [];
    }
}

<?php

namespace Renovax\Bagisto;

use Illuminate\Support\Facades\Cache;
use RenovaxPaymentsClient;
use Throwable;
use Webkul\Checkout\Facades\Cart;
use Webkul\Sales\Contracts\Order;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;
use Webkul\Shop\Http\Controllers\Controller;

class CheckoutController extends Controller
{
    public function __construct(protected OrderRepository $orders, protected Renovax $renovax) {}

    /** Creates the order, or takes the one still unpaid for this cart, and sends the customer to pay it. */
    public function redirect()
    {
        $cart = Cart::getCart();
        if (! $cart || $cart->payment?->method !== 'renovax' || ! $this->renovax->isAvailable()) {
            return redirect()->route('shop.checkout.cart.index');
        }
        if (Cart::requiresSignInToCheckout()) {
            return redirect()->route('shop.checkout.onepage.index', request()->only('buy_now'));
        }
        Cart::collectTotals();

        try {
            return Cache::lock('renovax.cart.'.$cart->id, 60)->block(20, function () use ($cart) {
                $order = $this->orderOf(Cart::getCart() ?? $cart);

                return $order ? redirect($this->invoice($order)['pay_url']) : redirect()->route('shop.checkout.cart.index');
            });
        } catch (Throwable $e) {
            report($e);
            session()->flash('error', trans('renovax::app.error'));

            return redirect()->route('shop.checkout.cart.index');
        }
    }

    /** Back from the payment page. The webhook, not this page, says whether the order is paid. */
    public function return(int $order, string $key)
    {
        $order = $this->orders->find($order);
        if (! $order || ! hash_equals(Renovax::key($order->id), $key)) {
            return redirect()->route('shop.checkout.cart.index');
        }
        if (Cart::getCart()?->id === $order->cart_id) {
            Cart::deActivateCart();
        }
        session()->flash('order_id', $order->id);

        return redirect()->route('shop.checkout.onepage.success');
    }

    /** The cart stays open until the payment arrives, so a customer who comes back can change it and try again. */
    private function orderOf($cart): ?Order
    {
        $unpaid = $this->orders->findWhere(['cart_id' => $cart->id, 'status' => 'pending_payment'])
            ->filter(fn ($order) => $order->payment->method === 'renovax');
        foreach ($unpaid as $order) {
            if ($this->sameOrder($order, $cart)) {
                return $order;
            }
            $this->orders->cancel($order);
        }

        if (Cart::hasError()) {
            return null;
        }
        $order = $this->orders->create((new OrderResource($cart))->jsonSerialize());
        $this->orders->updateOrderStatus($order, 'pending_payment');

        return $order;
    }

    private function sameOrder(Order $order, $cart): bool
    {
        $items   = $order->items->values();
        $same    = $items->count() === $cart->items->count() && $cart->items->values()->every(
            // The order keeps the chosen options and adds data of its own.
            fn ($item, $i) => $items[$i]->product_id == $item->product_id && $items[$i]->qty_ordered == $item->quantity
                && array_intersect_key((array) $items[$i]->additional, (array) $item->additional) == (array) $item->additional
        );
        $address = fn ($address) => collect($address?->only(['first_name', 'last_name', 'address', 'city', 'state', 'country', 'postcode', 'phone', 'email']))->toJson();

        return $same
            && $order->order_currency_code === $cart->cart_currency_code
            && abs($order->grand_total - $cart->grand_total) < 0.005
            && $order->shipping_method == ($cart->haveStockableItems() ? $cart->shipping_method : null)
            && $address($order->billing_address) === $address($cart->billing_address)
            && $address($order->shipping_address) === $address($cart->haveStockableItems() ? $cart->shipping_address : null);
    }

    private function invoice(Order $order): array
    {
        $payload = [
            'amount'             => number_format((float) $order->grand_total, 2, '.', ''),
            'currency'           => $order->order_currency_code,
            'client_remote_id'   => 'bagisto-'.$order->id,
            'success_url'        => route('renovax.return', [$order->id, Renovax::key($order->id)]),
            'cancel_url'         => route('shop.checkout.cart.index'),
            'expires_in_minutes' => max(1, min(1440, (int) $this->renovax->getConfigData('ttl') ?: 15)),
            'metadata'           => ['bagisto_order_id' => (string) $order->id, 'bagisto_order_key' => Renovax::key($order->id)],
        ];
        if (! $order->is_guest) {
            $payload['order_url'] = route('shop.customers.account.orders.view', $order->id);
        }
        $invoice = $this->renovax->client()->payableInvoice($payload + RenovaxPaymentsClient::buyerFields(
            $order->customer_email,
            $this->address($order->billing_address),
            $this->address($order->shipping_address)
        ));
        $order->payment->update(['additional' => ['renovax_invoice_id' => $invoice['id']]]);

        return $invoice;
    }

    private function address($address): array
    {
        $lines = explode("\n", (string) $address?->address, 2);

        return $address ? [
            'first_name'    => $address->first_name,
            'last_name'     => $address->last_name,
            'phone'         => $address->phone,
            'address_line1' => $lines[0],
            'address_line2' => str_replace("\n", ', ', $lines[1] ?? ''),
            'city'          => $address->city,
            'state'         => $address->state,
            'postal_code'   => $address->postcode,
            'country'       => $address->country,
        ] : [];
    }
}

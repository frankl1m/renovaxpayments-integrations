<?php

namespace Renovax\Lunar;

use Lunar\Exceptions\Carts\CartException;
use Lunar\Facades\CartSession;
use Lunar\Facades\Payments;
use Lunar\Models\Order;
use Throwable;

class CheckoutController
{
    /** Sends the customer to pay the cart of the session. */
    public function pay()
    {
        $cart = CartSession::current();
        if (! $cart || $cart->lines->isEmpty()) {
            return redirect(url(config('renovax.cancel_url')));
        }
        try {
            return redirect()->away(Payments::driver('renovax')->payUrl($cart));
        } catch (CartException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $error = __('renovax::messages.error');
        }

        return redirect(url(config('renovax.cancel_url')))->with('error', $error);
    }

    /** Back from the payment page. The webhook, not this page, says whether the order is paid. */
    public function return(int $id, string $key)
    {
        $order = Order::modelClass()::find($id);
        if (! $order || ! hash_equals(RenovaxPayment::key($order->id), $key)) {
            return redirect(url(config('renovax.cancel_url')));
        }
        if ($order->cart_id && (int) session(CartSession::getSessionKey()) === (int) $order->cart_id) {
            CartSession::forget(delete: false);
        }

        return redirect(url(config('renovax.success_url')))->with('renovax_order_id', $order->id);
    }
}

# RENOVAX Payments — Lunar

[Español](./README.md)

Payments for stores built with **Lunar 1.5** (Laravel): crypto, card, PayPal and more on a single payment page.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and unzip it.
2. Copy the `lunar` folder to `packages/renovax/lunar` in your project.
3. In your project folder, run:

   ```bash
   composer config repositories.renovax-lunar path packages/renovax/lunar
   composer require renovax/lunar-payments
   php artisan optimize:clear
   ```
4. Add to your `.env` the data of your merchant at [payments.renovax.net](https://payments.renovax.net) and the pages of your store:

   ```ini
   RENOVAX_TOKEN=
   RENOVAX_WEBHOOK_SECRET=
   RENOVAX_SUCCESS_URL=/checkout/success
   RENOVAX_CANCEL_URL=/checkout
   RENOVAX_ORDER_URL=/account/orders/{order}
   ```

   `RENOVAX_ORDER_URL` is optional: leave it out if your store has no order page.

5. Put the payment button in your checkout, after the addresses and the shipping option are saved in the cart:

   ```blade
   <a href="{{ route('renovax.pay') }}">Pay with RENOVAX Payments</a>
   ```

6. Copy `https://YOUR-STORE/renovax/webhook` into the merchant's `webhook_url` field.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.

## The pages of your store

- **Success page**: it gets the order number in `session('renovax_order_id')`. Coming back to it does not prove the payment: the order
  is paid when `$order->placed_at` has a date and its status is `payment-received`. The cart is already out of the session, so do not
  use `CartSession` to find the order.
- **Cancel page**: if the cart is not ready (a missing address, for example), the reason is in `session('error')`.
- If you prefer your own button, `Payments::driver('renovax')->payUrl($cart)` returns the address of the payment page.

The minutes to pay (`RENOVAX_TTL`) and the order statuses can be changed in `config/renovax.php`:
`php artisan vendor:publish --tag=renovax-config`.

## How it works

| Case | What happens in Lunar |
| --- | --- |
| The customer goes to pay | The order is created as a draft, or updated if the cart changed |
| Full payment or more | The order is placed as **Payment Received** and the transaction is recorded |
| Partial payment, lower amount or another currency | The order is placed as **Payment to review**, with a comment |
| The charge expired | Nothing: the order stays a draft and the customer can pay again |
| Second payment, or payment of an order already placed another way | Only a comment is added for you to review |

**Refunds**: in the order, **Refund** button of the admin panel. A full refund always works, if the payment provider allows it. A partial
one only works if the payment was received in the order currency; otherwise (for example, USDT) make it in the RENOVAX Payments
panel. If it fails, the reason is shown and Lunar records nothing.

The **Order details** button opens `RENOVAX_ORDER_URL`. It is only shown if the customer bought with an account.

The buyer data (name, email, phone, billing and shipping address) is sent when the charge is created. RENOVAX Payments compares it with the person who pays: if it
does not match, the payment may be held for review. Mention it in your privacy policy.

If you change the store's `APP_KEY`, charges created before are not credited automatically.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

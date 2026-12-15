# RENOVAX Payments — Bagisto

[Español](./README.md)

Payment method for **Bagisto 2.5**: crypto, card, PayPal and more on a single payment page.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and unzip it.
2. Copy the `bagisto` folder to `packages/renovax/bagisto` in your project.
3. In your project folder, run:

   ```bash
   composer config repositories.renovax-bagisto path packages/renovax/bagisto
   composer require renovax/bagisto-payments
   php artisan optimize:clear
   ```
4. In the admin panel, open **Configuration → Sales → Payment Methods → RENOVAX Payments**.
5. Paste the **Bearer Token** and the **Webhook Secret** of your merchant at [payments.renovax.net](https://payments.renovax.net) and enable the method.
6. Copy `https://YOUR-STORE/renovax/webhook` into the merchant's `webhook_url` field.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.

## How it works

| Case | What happens in Bagisto |
| --- | --- |
| The customer goes to pay | The order is created as **Pending Payment**; the cart stays open |
| Full payment or more | The invoice is created and the order moves to **Processing** |
| Partial payment, lower amount or another currency | The order stays **Pending** with the comment **REVIEW BEFORE SHIPPING** |
| The charge expired | The order is canceled; the customer keeps the cart and can pay again |
| The customer changes the cart before paying | The previous order is canceled and a new one is created |
| Second payment, or payment of a canceled order | Only a comment is added for you to review |

Bagisto sends the confirmation email when the order is created, before it is paid.

**Refunds**: in **Sales → Orders → the order → Refund**. The money is returned when you save. A full refund always works, if the
payment provider allows it. A partial one only works if the payment was received in the order currency; otherwise (for example,
USDT) make it in the RENOVAX Payments panel. If it fails, the reason is shown and Bagisto records nothing. To record a refund
already made in RENOVAX Payments, first turn off **Return the money when a refund is created**.

The **Order details** button opens the order in the customer's account. It is not shown for guest orders.

The buyer data (name, email, phone, billing and shipping address) is sent when the charge is created. RENOVAX Payments compares it with the person who pays: if it
does not match, the payment may be held for review. Mention it in your privacy policy.

If you change the store's `APP_KEY`, charges created before are not credited automatically.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

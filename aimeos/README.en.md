# RENOVAX Payments — Aimeos

[Español](./README.md)

Payment service for **Aimeos on Laravel 2025.10 or later**: crypto, card, PayPal and more on a single payment page.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and unzip it.
2. Copy the `aimeos` folder to `packages/renovax/aimeos` in your project.
3. In your project folder, run:

   ```bash
   composer config repositories.renovax-aimeos path packages/renovax/aimeos
   composer require renovax/aimeos-payments
   php artisan optimize:clear
   ```
4. In the Aimeos admin panel, open **Services** and create one of type **payment** with the provider `Renovax`.
5. Add these configuration options with the data of your merchant at [payments.renovax.net](https://payments.renovax.net):

   | Option | Value |
   | --- | --- |
   | `renovax.token` | Bearer Token |
   | `renovax.webhook_secret` | Webhook Secret |
   | `renovax.ttl` | Minutes to pay (optional, 15 by default) |

6. Copy `https://YOUR-STORE/renovax/webhook` into the merchant's `webhook_url` field.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.
If you change the code of the service, charges created before are not credited automatically.

## How it works

| Case | What happens in Aimeos |
| --- | --- |
| Full payment or more | The order payment changes to **Received** |
| Partial payment, lower amount or another currency | The payment stays **Pending** with the note `REVIEW-BEFORE-SHIPPING` |
| The charge expired | The payment changes to **Canceled**, unless it was already paid |
| Second payment, or payment of a canceled order | Only a note is added (`SECOND-PAYMENT` or `REVIEW`) |

The notes are in the data of the payment service, inside the order, and only in English. If you save the order in the admin
panel, Aimeos changes their type and the customer might be able to see them.

**Refunds**: in the order, **Transactions → Refund** tab. A full refund always works, if the payment provider allows it. A partial
one only works if the payment was received in the order currency; otherwise (for example, USDT) make it in the RENOVAX Payments
panel. If it fails, the reason is shown and Aimeos records nothing.

The **Order details** button opens the customer's account. It is only shown if the customer bought with an account.

The buyer data (name, email, phone, billing and shipping address) is sent when the charge is created. RENOVAX Payments compares it with the person who pays: if it
does not match, the payment may be held for review. Mention it in your privacy policy.

If you change the store's `APP_KEY`, charges created before are not credited automatically.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

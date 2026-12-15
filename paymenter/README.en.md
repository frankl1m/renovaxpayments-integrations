# RENOVAX Payments — Paymenter

[Español](./README.md)

Payment extension for **Paymenter 1.6+**: crypto, cards, PayPal and more in a single checkout.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and extract it.
2. Upload the `paymenter/RenovaxPayments` folder to `extensions/Gateways/` in your Paymenter.
3. In the admin panel, open **Gateways → New gateway** and choose **RenovaxPayments**.
4. Paste the **Bearer Token** and **Webhook Secret** of your merchant in [payments.renovax.net](https://payments.renovax.net).
5. Copy `https://YOUR-DOMAIN/extensions/renovaxpayments/webhook` to the `webhook_url` field of the merchant.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.

## How it works

| Case | What happens in Paymenter |
| --- | --- |
| Paid in full or overpaid | The payment is added to the invoice, for the amount charged |
| Partial payment | Not added: review it in RENOVAX Payments |
| The payment expired or the amount changed | A new payment is created when the client pays again |
| Another currency | Not added; it stays in the Paymenter log |

**Refunds**: from the transaction in Paymenter. A full refund always works if the payment provider allows it. A partial one only
works if the payment was received in the invoice currency; otherwise (USDT, for example) do it in the RENOVAX Payments dashboard.

The **Order details** button opens the invoice.

The buyer's data (name, email and billing address) is sent when the payment is created. RENOVAX Payments compares it
with the payer: a mismatch can hold the payment for review. Mention it in your privacy policy.

If you change the Paymenter `APP_KEY`, payments created before the change are not credited automatically.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

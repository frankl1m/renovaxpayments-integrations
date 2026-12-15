# RENOVAX Payments — Blesta

[Español](./README.md)

Gateway for **Blesta 5.x** (PHP 7.4+ with `curl`): crypto, cards, PayPal and more in a single checkout.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and extract it.
2. Upload the `blesta/renovaxpayments` folder to `components/gateways/nonmerchant/` in your Blesta.
3. In **Settings → Company → Payment Gateways → Available**, install **RENOVAX Payments**.
4. Click **Manage**, paste the **Bearer Token** and **Webhook Secret** of your merchant in [payments.renovax.net](https://payments.renovax.net) and tick your currencies.
5. Copy the webhook address shown on that screen to the `webhook_url` field of the merchant.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.

## How it works

| Case | What happens in Blesta |
| --- | --- |
| Paid in full or overpaid | The transaction is recorded and applied to the invoices, for the amount charged |
| Partial payment | Not recorded: review it in RENOVAX Payments |
| The payment expired or the amount changed | A new payment is created when the client pays again |
| Another currency or client | Not recorded; it stays in **Tools → Logs → Gateway** |

**Refunds**: from the transaction in Blesta. A full refund always works if the payment provider allows it. A partial one only
works if the payment was received in the invoice currency; otherwise (USDT, for example) do it in the RENOVAX Payments dashboard.

The **Order details** button opens the client's invoice list.

The buyer's data (name, email and billing address) is sent when the payment is created. RENOVAX Payments compares it
with the payer: a mismatch can hold the payment for review. Mention it in your privacy policy.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

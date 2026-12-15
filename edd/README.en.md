# RENOVAX Payments — Easy Digital Downloads

Charge in **Easy Digital Downloads 3.x** with RENOVAX Payments (crypto, cards,
PayPal, PIX, Mercado Pago, etc.). The customer pays on the RENOVAX Payments
page and a signed webhook completes the order.

## Requirements

WordPress 6.2+, Easy Digital Downloads 3.1+, PHP 7.4+ with `curl`, and HTTPS.

## Installation

1. Zip the `renovaxpayments-edd/` folder and upload it in **Plugins → Add New →
   Upload Plugin**, or copy it to `wp-content/plugins/`. Activate it.
2. In **Downloads → Settings → Payments → RENOVAX Payments** enter the
   **Bearer Token** and the **Webhook Secret** (in RENOVAX Payments: **Merchants
   → Edit**).
3. Copy the **Webhook URL** shown there to the `webhook_url` of the merchant:
   `https://YOUR-STORE.com/wp-json/renovax-edd/v1/webhook`
4. Enable **RENOVAX Payments** in the list of active gateways.

## How it works

| Event | Order in EDD |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | `complete` + note |
| Paid, but the invoice does not cover the order | `processing` + note, for manual review |
| `invoice.partial` | `processing` + note, for manual review |
| `invoice.expired` | `abandoned`, only if still `pending` |

- If the customer tries again after the invoice expired, the same order gets a
  new invoice. A late payment of the old one is also accepted.
- The invoice includes the name and email of the buyer, and the billing address
  if your checkout asks for it.

## Refunds

When you refund the order in EDD, tick **Refund the payment in RENOVAX
Payments**. A partial refund works only if the customer paid in the currency of
the order. If they paid in another one (e.g. USDT), make it in the RENOVAX
Payments panel.

**Check the order notes afterwards**: EDD records the refund even if RENOVAX
Payments rejects it. In that case the note says `FAILED`.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| The gateway does not appear at checkout | It is not enabled in the list of active gateways |
| "The payment could not be started" | Missing or wrong token. See **Downloads → Tools → Logs → Gateway Errors** |
| The order stays `pending` after paying | Webhook URL not registered, wrong secret (`401`), or a firewall blocking it |

Support: [payments.renovax.net/support](https://payments.renovax.net/support)

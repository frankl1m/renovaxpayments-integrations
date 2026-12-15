# RENOVAX Payments — Smartstore

Get paid in **Smartstore** with RENOVAX Payments (crypto, cards, PayPal, PIX, Mercado
Pago, etc.). The customer pays on the RENOVAX Payments page and a signed webhook
marks the order as paid.

## Requirements

Smartstore 7.0.0, its source code, the .NET 11.0 SDK to build, and HTTPS.

## Build

The plugin is built inside the source code of the **same version** of Smartstore
your shop runs:

1. Copy the `Smartstore.Renovax/` folder to `src/Smartstore.Modules/`.
2. From the root of the source code:
   `dotnet build src/Smartstore.Modules/Smartstore.Renovax/Smartstore.Renovax.csproj -c Release`
3. The result is in `src/Smartstore.Web/Modules/Smartstore.Renovax/`.

## Installation

1. Copy that folder to `Modules/Smartstore.Renovax/` in your shop.
2. Restart the application and install **RENOVAX Payments** in **Plugins → Manage plugins**.
3. In **Configuration → Payment methods** activate RENOVAX Payments and open its configuration.
   Set the **Bearer Token** and the **Webhook Secret** (in RENOVAX Payments:
   **Merchants → Edit**).
4. Copy the webhook URL shown there to your merchant in RENOVAX Payments:
   `https://YOUR-SHOP.com/renovax/webhook/`

Spanish texts are installed if the shop already has that language. If you add it later, update the plugin texts from the plugin list.

## How it works

| Event | Order in Smartstore |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Paid + note |
| Paid, but the amount or the currency does not cover the order | Stays pending + note, to review it |
| `invoice.partial` | Stays pending + note, to review it |
| `invoice.expired` | Stays pending + note: the customer can retry |
| Another payment for a paid order | Note: check if you must return it |

- The invoice is created in the **primary currency**, the one Smartstore keeps the total in, even if the customer sees prices in another one.
- If the invoice expired or the total changed, the button to retry the payment on
  the order page creates a new one. The payment of an older one is also accepted
  if it covers the order.
- The plugin **does not cancel** unpaid orders.
- The invoice carries the name, email, billing and shipping addresses of the
  buyer, and a link to the page of their order.

## Refunds

Make them in **Sales → Orders → the order → Refund** or **Partial refund**.
A full refund always works. A partial one only works if the customer paid in the
order currency: if they paid in another one (e.g. USDT), make it in the RENOVAX
Payments panel.

If RENOVAX Payments refuses the refund, the reason is kept in the order notes.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| "The payment could not be started" | Missing or wrong token. Check the error log of the shop |
| The order stays pending after paying | Webhook not registered, wrong secret (`401`), not configured (`503`) or a firewall blocking it |

Support: [payments.renovax.net/support](https://payments.renovax.net/support)

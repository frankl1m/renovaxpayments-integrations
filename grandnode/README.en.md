# RENOVAX Payments — GrandNode

Get paid in **GrandNode** with RENOVAX Payments (crypto, cards, PayPal, PIX, Mercado
Pago, etc.). The customer pays on the RENOVAX Payments page and a signed webhook
marks the order as paid.

## Requirements

GrandNode 2.4, its source code, the .NET 10.0 SDK to build, and HTTPS.

## Build

The plugin is built inside the source code of the **same version** of GrandNode
your shop runs:

1. Copy the `Payments.Renovax/` folder to `src/Plugins/`.
2. From the root of the source code:
   `dotnet build src/Plugins/Payments.Renovax/Payments.Renovax.csproj -c Release`
3. The result is in `src/Web/Grand.Web/Plugins/Payments.Renovax/`.

## Installation

1. Copy that folder to `Plugins/Payments.Renovax/` in your shop.
2. Restart the application and install **RENOVAX Payments** in the plugin list of the admin panel (`/Admin/Plugin/List`). The application stops when installing: your server must start it again.
3. Activate RENOVAX Payments in the payment methods (`/Admin/Payment/Methods`) and open its configuration (`/Admin/Renovax/Configure`).
   Set the **Bearer Token** and the **Webhook Secret** (in RENOVAX Payments:
   **Merchants → Edit**).
4. Copy the webhook URL shown there to your merchant in RENOVAX Payments:
   `https://YOUR-SHOP.com/Plugins/Renovax/Webhook`

Spanish texts are installed if the shop already has that language. If you add it later, reinstall the plugin (its configuration is lost).

## How it works

| Event | Order in GrandNode |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Paid + note |
| Paid, but the amount or the currency does not cover the order | Stays pending + note, to review it |
| `invoice.partial` | Stays pending + note, to review it |
| `invoice.expired` | Stays pending + note: the customer can retry |
| Another payment for a paid order | Note: check if you must return it |

- The invoice is created in the **order currency**, the one the customer chose, which GrandNode keeps the total in.
- If the invoice expired or the total changed, the button to retry the payment on
  the order page creates a new one. The payment of an older one is also accepted
  if it covers the order.
- The plugin **does not cancel** unpaid orders.
- The invoice carries the name, email, billing and shipping addresses of the
  buyer, and a link to the page of their order.

## Refunds

Make them in the **payment transaction** of the order in the admin panel (**Refund** or **Partial refund**).
A full refund always works. A partial one only works if the customer paid in the
order currency: if they paid in another one (e.g. USDT), make it in the RENOVAX
Payments panel.

If RENOVAX Payments refuses the refund, the reason is kept in the order notes with `refund FAILED`: the partial refund window of GrandNode does not show it. After a partial refund GrandNode only changes the transaction: the order stays as paid.

If the shop runs on **several servers**, two notices of the same order could be processed at once: the lock only works inside each server.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| "The payment could not be started" | Missing or wrong token. Check the error log of the shop |
| The order stays pending after paying | Webhook not registered, wrong secret (`401`), not configured (`503`) or a firewall blocking it |

Support: [payments.renovax.net/support](https://payments.renovax.net/support)

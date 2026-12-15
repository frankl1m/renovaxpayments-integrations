# RENOVAX Payments — nopCommerce

Get paid in **nopCommerce** with RENOVAX Payments (crypto, cards, PayPal, PIX, Mercado
Pago, etc.). The customer pays on the RENOVAX Payments page and a signed webhook
marks the order as paid.

## Requirements

nopCommerce 5.00, its source code, the .NET 10.0 SDK to build, and HTTPS.

## Build

The plugin is built inside the source code of the **same version** of nopCommerce
your shop runs:

1. Copy the `Nop.Plugin.Payments.Renovax/` folder to `src/Plugins/`.
2. From the root of the source code:
   `dotnet build src/Plugins/Nop.Plugin.Payments.Renovax/Nop.Plugin.Payments.Renovax.csproj -c Release`
3. The result is in `src/Presentation/Nop.Web/Plugins/Payments.Renovax/`.

## Installation

1. Copy that folder to `Plugins/Payments.Renovax/` in your shop.
2. In **Configuration → Local plugins** click **Reload list of plugins**, install **RENOVAX Payments** and restart the application if asked.
3. In **Configuration → Payment methods** activate RENOVAX Payments and click **Configure**.
   Set the **Bearer Token** and the **Webhook Secret** (in RENOVAX Payments:
   **Merchants → Edit**).
4. Copy the webhook URL shown there to your merchant in RENOVAX Payments:
   `https://YOUR-SHOP.com/Plugins/Renovax/Webhook`

Spanish texts are installed if the shop already has that language. If you add it later, reinstall the plugin (its configuration is lost).

## How it works

| Event | Order in nopCommerce |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Paid + note |
| Paid, but the amount or the currency does not cover the order | Stays pending + note, to review it |
| `invoice.partial` | Stays pending + note, to review it |
| `invoice.expired` | Stays pending + note: the customer can retry |
| Another payment for a paid order | Note: check if you must return it |

- The invoice is created in the **primary store currency**, the one nopCommerce keeps the total in, even if the customer sees prices in another one.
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

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| "The payment could not be started" | Missing or wrong token. Check the error log of the shop |
| The order stays pending after paying | Webhook not registered, wrong secret (`401`), not configured (`503`) or a firewall blocking it |

Support: [payments.renovax.net/support](https://payments.renovax.net/support)

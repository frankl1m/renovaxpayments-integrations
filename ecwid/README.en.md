# RENOVAX Payments — Ecwid by Lightspeed

Node.js service that adds **RENOVAX Payments** as a payment method in an Ecwid store, using the [store's own custom app](https://docs.ecwid.com/guides/payments).

Each deployment serves a single store and a single RENOVAX Payments merchant.

> **Before you start:** the Ecwid API requires a paid plan, and the Ecwid team has to set the payment address (`paymentUrl`) in your app. The method does not appear without that step.

## Requirements

- Node.js 18 or later.
- A public HTTPS address for the service.
- A disk that keeps its files after a restart.

## Installation

1. In RENOVAX Payments, under **Merchants → Edit**, create a **Bearer Token** and copy the **Webhook Secret**.
2. In Ecwid open [your apps](https://my.ecwid.com/#develop-apps) and create a custom app. Copy its **client secret** and its **secret token**.
3. Deploy the service:

   ```bash
   cd ecwid
   cp .env.example .env   # fill it in
   npm install
   npm start
   ```

4. [Contact Ecwid API support](https://docs.ecwid.com/contact-ecwid-api-support-team) and ask for your app to have:
   - `paymentUrl`: `https://YOUR-SERVICE/pay`
   - Scopes: `add_payment_method`, `read_store_profile`, `read_orders` and `update_orders`
5. Install or update the app in the store and enable the method under **Payments**.
6. In RENOVAX Payments set the webhook to `https://YOUR-SERVICE/webhooks/renovax`.
7. Place a small order and check that it becomes paid.

## What each payment does

| Event | Order in Ecwid |
| --- | --- |
| Paid or overpaid | `PAID` |
| Partial, or does not cover the order | `AWAITING_PAYMENT`, with a private note |
| Expired or failed | No change: it stays incomplete and the customer can pay again |
| Second payment of the same order | Private note on the order |

**Refunds:** make them in RENOVAX Payments and change the order status in Ecwid by hand.

**Buyer data:** name, email, phone, and the billing and shipping addresses are sent. If the order has no billing address, the shipping one is used.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| The method is missing under Payments | Ecwid has not set `paymentUrl` yet, or scopes are missing |
| "Invalid request" when paying | `ECWID_CLIENT_SECRET` or `ECWID_STORE_ID` does not match |
| Webhook 401 | `RENOVAX_WEBHOOK_SECRET` does not match, or a proxy changed the body |
| Webhook 503 | Ecwid rejected the change: check `ECWID_ACCESS_TOKEN` (the secret one, not the public one) and the scopes |

# RENOVAX Payments — Jumpseller

Node.js service that adds **RENOVAX Payments** to a Jumpseller store as an [external payment gateway](https://jumpseller.com/support/external-payment-gateways/). Nothing is installed in the store and no approval from Jumpseller is needed.

Each deployment uses a single RENOVAX Payments merchant.

## Requirements

- Node.js 18 or later.
- A public HTTPS address for the service.
- A disk that keeps its files after a restart.

## Installation

1. In RENOVAX Payments, under **Merchants → Edit**, create a **Bearer Token** and copy the **Webhook Secret**.
2. Deploy the service:

   ```bash
   cd jumpseller
   cp .env.example .env   # fill it in
   npm install
   npm start
   ```

   Make up `JUMPSELLER_KEY` and `JUMPSELLER_SECRET` (for example, with `openssl rand -hex 32`).
3. In the Jumpseller admin create an external payment method with:

   | Field | Value |
   | --- | --- |
   | Payment Method URL | `https://YOUR-SERVICE/pay` |
   | Payment Method Key | `JUMPSELLER_KEY` |
   | Payment Method Secret | `JUMPSELLER_SECRET` |

4. In RENOVAX Payments set the webhook to `https://YOUR-SERVICE/webhooks/renovax`.
5. Place a small order and check that it becomes **Paid**.

## What each payment does

| Event | Order in Jumpseller |
| --- | --- |
| Paid or overpaid | **Paid** |
| Partial, or an amount that differs from the order | Stays in **Pending Payment**, with a message to review it |
| Expired or failed | No change: the customer can pay with a new invoice |
| Second payment of the same order | Jumpseller ignores it. The service log shows `SECOND payment` |

**Refunds:** Jumpseller does not send them to external gateways. Make them in RENOVAX Payments and change the order status by hand.

**Buyer data:** name, email, phone, and the billing and shipping addresses are sent.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| "Invalid request" when paying | The key or secret does not match the one in Jumpseller |
| Webhook 401 | `RENOVAX_WEBHOOK_SECRET` does not match, or a proxy changed the body |
| Webhook 503 | Jumpseller did not accept the notification. RENOVAX Payments sends it again |
| "Order not found" on return | The `DATA_FILE` file was lost. The webhook still confirms the payment |

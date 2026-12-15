# RENOVAX Payments — Tiendanube / Nuvemshop app

Node service that adds **RENOVAX Payments** (crypto, card, PayPal, PIX, etc.) as a
payment method in the **Tiendanube / Nuvemshop** checkout.

> ⚠️ **Not yet tested in a real store.** Tiendanube must approve the app and enable
> its payment permissions before it can be used, and parts of their documentation are
> ambiguous. Read section 5 before offering it to your customers.

---

## 1. Files included

| File | Purpose |
| --- | --- |
| `server.js` | Installation, payments, refunds and webhooks |
| `lib/tiendanube.js` | Tiendanube API client and signature checks |
| `lib/renovax.js` | RENOVAX Payments API client |
| `lib/store.js` | File that keeps the store tokens |
| `static/checkout.js` | Payment option loaded by the checkout |

Each deployment collects into **a single RENOVAX Payments merchant**. Only the stores
listed in `TIENDANUBE_STORES` can install the app.

---

## 2. Requirements

| Requirement | Detail |
| --- | --- |
| Node.js | 18+ |
| Public HTTPS | Required |
| Persistent disk | For `DATA_FILE`. It holds tokens: keep it private. Single instance |
| Tiendanube | Partner account and an app with `read_payments`, `write_payments`, `read_orders` and `write_orders` |
| RENOVAX Payments | Active merchant at [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Installation

1. Create the app in the Partners panel and ask support for the payment permissions.
2. Set these URLs in the app:

| Field | URL |
| --- | --- |
| Redirect after installing | `https://YOUR-SERVICE.com/oauth/callback` |
| `store/redact` | `https://YOUR-SERVICE.com/webhooks/tiendanube/store-redact` |
| `customers/redact` | `https://YOUR-SERVICE.com/webhooks/tiendanube/customers-redact` |
| `customers/data_request` | `https://YOUR-SERVICE.com/webhooks/tiendanube/customers-data-request` |

3. Ask support to configure the app's **Process Payment API** with
   `POST https://YOUR-SERVICE.com/payments`.
4. Download Tiendanube's public key, linked in the
   [payment provider guide](https://tiendanube.github.io/api-documentation/guides/payment-provider)
   (*Request Validation* section), and save it as `payments-public-key.pem`.
5. Deploy the service:

```bash
cd tiendanube
cp .env.example .env   # fill in the values
npm install
npm start
```

6. Open `https://YOUR-SERVICE.com/install` while signed in to the store, and accept.
7. In your RENOVAX Payments merchant, set:

```text
webhook_url: https://YOUR-SERVICE.com/webhooks/renovax
```

---

## 4. Payment flow

1. The customer chooses **RENOVAX Payments** and Tiendanube sends the cart and its
   total to `/payments`, signed with RSA. The amount is never taken from the browser.
2. The service creates the invoice, returns `redirect_url` and registers a pending
   transaction.
3. The customer pays and the RENOVAX Payments webhook updates the transaction.

| RENOVAX Payments event | Tiendanube transaction |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | `sale` / `success` |
| `invoice.partial` | Stays pending. Review it in the RENOVAX Payments dashboard |
| `invoice.expired`, `failed`, `voided` | `sale` / `failure`. After a partial payment, it stays pending |
| `invoice.refunded` | `refund` / `success` |

**Refunds**: full refunds, from the order in Tiendanube. Partial refunds are made from
the RENOVAX Payments dashboard and are not shown in Tiendanube.

The service stores no personal data: the buyer and their addresses are only sent to
RENOVAX Payments for the invoice.

---

## 5. To be confirmed with Tiendanube

The documentation (version `2025-03`) does not settle these points. Check them in a
test store:

| Point | What the app assumes |
| --- | --- |
| Order of the transaction | The `cartId` in the payment request is the order id |
| `/payments` signature | The exact public URL is signed and the timestamp is in milliseconds, as in their Node sample |
| `/payments` answer | `201` with `redirect_url`, as in their JavaScript sample |
| Return URLs | Read from `Checkout.getData('callbackUrls')`. If missing, the customer is not sent back to the store |
| `refund_url` | Accepts query parameters. No signature is documented, so the app adds a secret key per invoice |
| Transactions | No way to avoid duplicates is documented. The app tracks them in `DATA_FILE`: do not delete it |
| Webhook signature | HMAC-SHA256 in hexadecimal |
| Error codes | `payment_processing_error` is also valid as a `failure_code` |
| Buyer addresses | If a field arrives under another name it is left out, and the payment continues |

---

## 6. Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| `401` on `/payments` | `APP_URL` is not exactly the registered URL, the public key is another one, or the clock is off |
| `403` when installing | The store id is not in `TIENDANUBE_STORES` |
| `401` on `/webhooks/renovax` | `RENOVAX_WEBHOOK_SECRET` does not match or the proxy modifies the body |
| `503` on `/webhooks/renovax` | Tiendanube rejected the transaction: check the log. RENOVAX Payments retries it |

Tests: `npm test`

---

## 7. Support

[payments.renovax.net/support](https://payments.renovax.net/support)

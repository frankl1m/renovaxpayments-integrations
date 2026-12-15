# RENOVAX Payments — OpenCart 4.1 extension

Charge the orders of your **OpenCart** shop through **RENOVAX Payments** (crypto, PayPal, Stripe, PIX,
Mercado Pago, etc.). The customer pays on the RENOVAX Payments page and a signed webhook marks the
order as paid.

---

## 1. Requirements

| Requirement | Detail |
| --- | --- |
| OpenCart | 4.1.x (tested with 4.1.0.4). **OpenCart 3 is not supported**, and OpenCart 4.0 has not been tested |
| PHP | The one OpenCart 4.1 needs, with the `curl` extension |
| Database | MySQL or MariaDB |
| HTTPS | Required: RENOVAX Payments only delivers webhooks to `https://` URLs |
| RENOVAX Payments account | Active merchant at [payments.renovax.net](https://payments.renovax.net) with at least one payment method |

---

## 2. Installation

1. Build the package. The file **must** be named `renovaxpayments.ocmod.zip` (OpenCart names the folder
   after it) and `install.json` must be at its root:

   ```bash
   cd opencart/renovaxpayments && zip -r ../renovaxpayments.ocmod.zip .
   ```

2. In the admin: **Extensions → Installer**, upload the file and press **Install**.
3. **Extensions → Extensions → Payments → RENOVAX Payments → Install**, then **Edit**.
4. Fill in the settings and turn **Status** on:

| Field | Value |
| --- | --- |
| **Bearer Token** and **Webhook Secret** | In RENOVAX Payments: **Merchants → (your merchant) → Edit → API Tokens** |
| **API Base URL** | `https://payments.renovax.net` |
| **Invoice expiry** | Minutes the invoice is valid, from 1 to 1440 (15 by default) |
| **Paid order status** | Status of a paid order (*Processing* by default) |
| **Manual review order status** | Status for partial or mismatched payments (*Pending* by default). It must differ from the previous one |
| **Geo Zone** | Only applies if the shop asks for the billing address |

5. Copy the **Webhook URL** shown on that screen to the settings of the merchant in RENOVAX Payments:

   ```text
   https://YOUR-SHOP.com/index.php?route=extension/renovaxpayments/payment/renovaxpayments.webhook
   ```

The method is not shown at checkout while the token or the secret is missing, nor for carts with subscriptions.

---

## 3. Payment flow

1. The customer chooses RENOVAX Payments and presses **Confirm Order**. An invoice is created for the
   order total, in the order currency.
2. Until a payment arrives, the order has no status (**Sales → Orders**, *Missing Orders* filter): it
   does not take stock or send e-mails. If the invoice expires, the customer can confirm again and gets
   a new one.
3. When the payment is confirmed, the webhook changes the order status.

| Event | Action in OpenCart |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Order paid, with the invoice and the transaction in its history |
| Same, but the amount or currency does not cover the order | Review status and a *REVIEW BEFORE SHIPPING* note |
| Same, but the order was already paid or closed | Only a note; the status does not change |
| `invoice.partial`, `invoice.partial_settled` | Review status and a *PARTIAL PAYMENT* note |
| `invoice.expired` and the rest | Nothing |

The review notes are not sent to the customer.

**Buyer data**: the name, e-mail, phone and the billing and shipping addresses of the order are sent.
OpenCart does not ask for the billing address by default.

**Order details**: the button on the payment page opens a page of the shop with the products and totals,
without personal data and through a signed link.

**Refunds**: made from RENOVAX Payments; change the order status in OpenCart afterwards.

---

## 4. Webhook

The body is signed with HMAC-SHA256: exclude the URL from any WAF rule, CAPTCHA or proxy that changes
the request, and let the `X-Renovax-*` headers through.

| Answer | Meaning |
| --- | --- |
| `200` | Saved, repeated or ignored |
| `401` | The signature is not valid: check the **Webhook Secret** |
| `500` | The **Webhook Secret** is missing |
| `503` | It could not be saved, the order does not exist or belongs to another shop. RENOVAX Payments tries again |

In maintenance mode OpenCart answers `503`: payments are recorded when they are retried. Errors are in
**System → Maintenance → Error Logs**, with the text `RENOVAX Payments`.

---

## 5. Support

[payments.renovax.net/support](https://payments.renovax.net/support)

# RENOVAX Payments — HikaShop plugin (Joomla)

Charge the orders of your **HikaShop** shop through **RENOVAX Payments** (crypto, PayPal, Stripe, PIX,
Mercado Pago, etc.). The customer pays on the RENOVAX Payments page and a signed webhook marks the
order as paid.

---

## 1. Requirements

| Requirement | Detail |
| --- | --- |
| HikaShop | Tested with HikaShop Starter 6.8.4 on Joomla 6.2.2. Other versions have not been tested |
| PHP | 7.4+ with the `curl` extension |
| Database | MySQL or MariaDB |
| HTTPS | Required: RENOVAX Payments only delivers webhooks to `https://` URLs |
| RENOVAX Payments account | Active merchant at [payments.renovax.net](https://payments.renovax.net) with at least one payment method |

---

## 2. Installation

1. Build the package, with `renovaxpayments.xml` at its root:

   ```bash
   cd hikashop/renovaxpayments && zip -r ../plg_hikashoppayment_renovaxpayments.zip .
   ```

2. In Joomla: **System → Install → Extensions**, upload the file.
3. In HikaShop: **System → Payment methods → New → RENOVAX Payments**.
4. Fill in the settings, publish the method and save:

| Field | Value |
| --- | --- |
| **Bearer Token** and **Webhook Secret** | In RENOVAX Payments: **Merchants → (your merchant) → Edit → API Tokens** |
| **API Base URL** | `https://payments.renovax.net` |
| **Invoice expiry** | Minutes the invoice is valid, from 1 to 1440 (15 by default) |
| **Paid order status** | Status of a paid order (*confirmed* by default) |

5. Copy the **Webhook URL** shown on that screen to the settings of the merchant in RENOVAX Payments:

   ```text
   https://YOUR-SITE.com/index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=renovaxpayments&tmpl=component
   ```

The method is not shown at checkout while the token or the secret is missing.

---

## 3. Payment flow

1. The customer confirms the order. HikaShop saves it as *created* and the plugin creates an invoice for
   its total, in its currency, and takes the customer to the payment page.
2. If the invoice expires and the customer reloads the confirmation page, they get a new one for the same
   order. If they go back to the checkout and change something, HikaShop creates another order.
3. When the payment is confirmed, the webhook changes the order status.

| Event | Action in HikaShop |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Order paid, with the invoice and the transaction in its history |
| Same, but the amount or currency does not cover the order | *REVIEW BEFORE SHIPPING* note; the status does not change |
| Same, but the order was already paid, cancelled or closed | Only a note; the status does not change |
| `invoice.partial`, `invoice.partial_settled` | *PARTIAL PAYMENT* note; the status does not change |
| `invoice.expired` and the rest | Nothing |

Each payment and each note is also sent to HikaShop's payment notifications e-mail address.

**Buyer data**: the name, e-mail, phone and the billing and shipping addresses of the order are sent.

**Order details**: the button on the payment page opens the order in HikaShop. Guests get in with the
link; registered customers have to log in.

**Refunds**: made from RENOVAX Payments; change the order status in HikaShop afterwards.

---

## 4. Webhook

The body is signed with HMAC-SHA256: exclude the URL from any WAF rule, CAPTCHA or proxy that changes
the request, and let the `X-Renovax-*` headers through.

| Answer | Meaning |
| --- | --- |
| `200` | Saved, repeated or ignored |
| `401` | The signature is not valid: check the **Webhook Secret** |
| `500` | No RENOVAX Payments method has a **Webhook Secret** |
| `503` | It could not be saved, the order does not exist or belongs to another site. RENOVAX Payments tries again |

Errors are in HikaShop's log, with the source `renovaxpayments`. Do not change `$secret` in Joomla's
`configuration.php` while payments are pending: it identifies the invoices of your site.

---

## 5. Support

[payments.renovax.net/support](https://payments.renovax.net/support)

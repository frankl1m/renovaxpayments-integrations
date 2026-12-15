# RENOVAX Payments — Odoo module

Payment provider for **Odoo 19.0** (Community and Enterprise). The customer pays on
the hosted **RENOVAX Payments** checkout (crypto, card, PayPal, PIX, etc.) and a
signed webhook confirms the transaction for the online store, quotations and
invoices.

> It only works on **19.0**. Odoo changed its internal payment API in that version:
> do not install it on 18.0 or earlier.

---

## 1. Files included

| Path | Purpose |
| --- | --- |
| `payment_renovax/models/` | Credentials, invoice creation, states and refunds |
| `payment_renovax/controllers/` | Customer return and signed webhook |
| `payment_renovax/data/`, `views/` | Provider, payment method and form |
| `payment_renovax/tests/` | Module tests |

---

## 2. Requirements

| Requirement | Detail |
| --- | --- |
| Odoo | 19.0 on your own server or Odoo.sh. Odoo Online does not accept external modules |
| HTTPS | Required to receive the webhook |
| Outgoing HTTPS | TCP 443 to `payments.renovax.net` |
| RENOVAX Payments account | Active merchant at [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Installation

1. In RENOVAX Payments, **Merchants → (your merchant) → Edit → API Tokens**: create a
   **Bearer Token** and copy the **Webhook Secret**.
2. Copy `payment_renovax/` to your addons folder and restart Odoo.
3. Turn on developer mode, open **Apps → Update Apps List** and install
   **Payment Provider: RENOVAX Payments**.
4. In **Accounting or Website → Configuration → Payment Providers → RENOVAX
   Payments**, paste the credentials, set the state to **Enabled** and publish it.
5. In your RENOVAX Payments merchant, set:

```text
webhook_url: https://YOUR-ODOO.com/payment/renovax/webhook
```

> Odoo's **Test Mode** is not a sandbox: it uses the same credentials and the
> payments are real.

If your server has several databases, set `dbfilter` so the webhook reaches the
right one.

---

## 4. Payment flow

1. The customer chooses **RENOVAX Payments** and Odoo creates an invoice with the
   amount, the currency, the buyer data and, if there is an order, its shipping
   address and the link to its portal page.
2. The customer pays on RENOVAX Payments and returns to `/payment/status`.
3. The webhook confirms the transaction if the signature, amount and currency match.

| RENOVAX Payments status | Odoo transaction |
| --- | --- |
| Paid or overpaid | **Done** |
| Partial payment | **Pending**, with a notice to review it |
| Expired, failed or voided | **Canceled**. If the money arrives later, it becomes **Done** |
| Full refund from the RENOVAX dashboard | Creates the refund in Odoo |

**Refunds**: from the payment in Accounting, full or partial. A partial refund is
only possible if the customer paid in the order currency; if they paid in another
one (for example USDT), use the RENOVAX Payments dashboard.

---

## 5. Webhook filters

Do not modify the body or the `X-Renovax-*` headers of `/payment/renovax/webhook`,
and exclude it from CAPTCHA and anti-bot rules.

---

## 6. Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| Webhook returns `403` | The **Webhook Secret** does not match or the proxy changes the body |
| Webhook returns `503` | The transaction is not in that database: check `dbfilter` |
| Webhook returns `404` | The module is not installed in that database |
| Not shown at checkout | The provider is not enabled or published, or the payment method is inactive |

Tests: `odoo -d TEST_DATABASE -i payment_renovax --test-tags /payment_renovax --stop-after-init`

---

## 7. Support

[payments.renovax.net/support](https://payments.renovax.net/support)

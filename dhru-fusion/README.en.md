# RENOVAX Payments — Gateway para DHRU Fusion

Integración for your **DHRU Fusion** accept payments with **RENOVAX Payments**
(crypto, Stripe, PayPal and 20+ methods). When payment is confirmed,
RENOVAX Payments sends a signed webhook and the invoice is credited automatically.

---

## 1. Included Files

| Archivo | Copy to (en tu servidor DHRU) |
| --- | --- |
| `modules/gateways/renovaxpayments.php` | `modules/gateways/renovaxpayments.php` |
| `renovaxpaymentscallback.php` | `renovaxpaymentscallback.php` (public root) |

Only **2 archivos**. No database changes required en la base de datos.

---

## 2. Requirements

| Requisito | Detail |
| --- | --- |
| DHRU Fusion | Any version |
| PHP | 7.4+ con `curl` y `hash` |
| HTTPS | Required for webhooks |
| RENOVAX Payments Account | Active merchant en [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Installation

### Paso 1 — Get credentials

In RENOVAX Payments: **Merchants → your merchant → Edit → API Tokens**:

1. Create a **Bearer Token** (shown only once — copialo).
2. Copy the **Webhook Secret** (same page).

### Paso 2 — Webhook URL

In RENOVAX Payments, set the merchant webhook URL:

```
https://TU-DOMINIO.com/renovaxpaymentscallback.php
```

### Paso 3 — Upload files

```bash
# Gateway
cp modules/gateways/renovaxpayments.php /ruta/dhru/modules/gateways/

# Callback (raíz de DHRU)
cp renovaxpaymentscallback.php /ruta/dhru/public_html/

chmod 644 /ruta/dhru/modules/gateways/renovaxpayments.php
chmod 644 /ruta/dhru/public_html/renovaxpaymentscallback.php
```

### Paso 4 — Activate in DHRU

**Configuration → Payment Gateways → RENOVAX Payments → Edit**:

| Campo | Valor |
| --- | --- |
| API Base URL | `https://payments.renovax.net` |
| Bearer Token | From Step 1 |
| Webhook Secret | From Step 1 |
| Allow fiat methods | `on` |
| Send billing address | `off` |
| Telegram Bot Token | *(optional)* |
| Telegram Chat ID | *(optional)* |
| Status | **Active** |

---

## 4. Cloudflare / WAF

If your DHRU is behind Cloudflare, creat a **Page Rule** to prevent WAF from blocking webhooks:

```
URL: *tudominio.com/renovaxpaymentscallback.php
Security Level: Essentially Off
Cache Level: Bypass
Bot Fight Mode: Off
```

If you have no server access, you can use a [Cloudflare Worker](https://workers.cloudflare.com/) as a relay:

```javascript
export default {
  async fetch(request) {
    if (request.method !== 'POST') {
      return new Response(null, { status: 405 });
    }
    return fetch('https://TU-DOMINIO.com' + new URL(request.url).pathname, {
      method: 'POST',
      headers: request.headers,
      body: request.body,
    });
  }
};
```

---

## 5. Headers that must pass through unmodified

| Header | Purpose |
| --- | --- |
| `X-Renovax-Signature` | HMAC-SHA256 del body |
| `X-Renovax-Event-Type` | Tipo de evento |
| `X-Renovax-Event-Id` | UUID único |
| `Content-Type` | `application/json` |

---

## 6. Support

[payments.renovax.net/support](https://payments.renovax.net/support)

## Partial payments and upgrades

For a 100 USD invoice, a cumulative 40 USD transfer remains pending. If it settles at 38 USD net, DHRU closes the invoice at 38 USD and records that amount once. Keep the bot token in the gateway settings. Rotate any token used with an older version and restrict access to historical transaction logs.

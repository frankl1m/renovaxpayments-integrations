# RENOVAX Payments — Gateway para DHRU Fusion

Integración para que tu panel **DHRU Fusion** cobre con **RENOVAX Payments**
(crypto, Stripe, PayPal y 20+ métodos). Cuando el pago se confirma,
RENOVAX Payments envía un webhook firmado y el invoice se acredita automáticamente.

---

## 1. Archivos incluidos

| Archivo | Cópialo a (en tu servidor DHRU) |
| --- | --- |
| `modules/gateways/renovaxpayments.php` | `modules/gateways/renovaxpayments.php` |
| `renovaxpaymentscallback.php` | `renovaxpaymentscallback.php` (raíz pública) |

Solo **2 archivos**. No se requieren cambios en la base de datos.

---

## 2. Requisitos

| Requisito | Detalle |
| --- | --- |
| DHRU Fusion | Cualquier versión |
| PHP | 7.4+ con `curl` y `hash` |
| HTTPS | Obligatorio para webhooks |
| Cuenta RENOVAX Payments | Merchant activo en [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Instalación

### Paso 1 — Obtener credenciales

En RENOVAX Payments: **Merchants → tu merchant → Edit → API Tokens**:

1. Creá un **Bearer Token** (se muestra una sola vez — copialo).
2. Copiá el **Webhook Secret** (misma página).

### Paso 2 — Webhook URL

En RENOVAX Payments, configurá el webhook URL del merchant:

```
https://TU-DOMINIO.com/renovaxpaymentscallback.php
```

### Paso 3 — Subir archivos

```bash
# Gateway
cp modules/gateways/renovaxpayments.php /ruta/dhru/modules/gateways/

# Callback (raíz de DHRU)
cp renovaxpaymentscallback.php /ruta/dhru/public_html/

chmod 644 /ruta/dhru/modules/gateways/renovaxpayments.php
chmod 644 /ruta/dhru/public_html/renovaxpaymentscallback.php
```

### Paso 4 — Activar en DHRU

**Configuration → Payment Gateways → RENOVAX Payments → Edit**:

| Campo | Valor |
| --- | --- |
| API Base URL | `https://payments.renovax.net` |
| Bearer Token | Del Paso 1 |
| Webhook Secret | Del Paso 1 |
| Allow fiat methods | `on` |
| Send billing address | `off` |
| Telegram Bot Token | *(opcional)* |
| Telegram Chat ID | *(opcional)* |
| Status | **Active** |

---

## 4. Cloudflare / WAF

Si tu DHRU está detrás de Cloudflare, creá un **Page Rule** para evitar que el WAF bloquee los webhooks:

```
URL: *tudominio.com/renovaxpaymentscallback.php
Security Level: Essentially Off
Cache Level: Bypass
Bot Fight Mode: Off
```

Si no tenés acceso al servidor, podés usar un [Cloudflare Worker](https://workers.cloudflare.com/) como relay:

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

## 5. Headers que deben pasar sin modificar

| Header | Propósito |
| --- | --- |
| `X-Renovax-Signature` | HMAC-SHA256 del body |
| `X-Renovax-Event-Type` | Tipo de evento |
| `X-Renovax-Event-Id` | UUID único |
| `Content-Type` | `application/json` |

---

## 6. Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

## Pagos parciales y actualización

Para una factura de 100 USD, un abono acumulado de 40 USD queda pendiente. Si se liquida por 38 USD netos, DHRU cierra la factura por 38 USD y registra ese importe una sola vez. Guarda el token del bot en la configuración de la pasarela. Rota los tokens usados con versiones anteriores y restringe el acceso a los registros históricos.

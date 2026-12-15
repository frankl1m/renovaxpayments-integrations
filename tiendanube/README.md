# RENOVAX Payments — App para Tiendanube / Nuvemshop

Servicio Node que añade **RENOVAX Payments** (crypto, tarjeta, PayPal, PIX, etc.)
como medio de pago en el checkout de **Tiendanube / Nuvemshop**.

> ⚠️ **Aún no está probada en una tienda real.** Tiendanube debe aprobar la app y
> activar los permisos de pago antes de que pueda usarse, y parte de su
> documentación es ambigua. Lee la sección 5 antes de ofrecerla a tus clientes.

---

## 1. Archivos incluidos

| Archivo | Propósito |
| --- | --- |
| `server.js` | Instalación, pagos, reembolsos y webhooks |
| `lib/tiendanube.js` | Cliente de la API de Tiendanube y verificación de firmas |
| `lib/renovax.js` | Cliente de la API de RENOVAX Payments |
| `lib/store.js` | Archivo donde se guardan los tokens de las tiendas |
| `static/checkout.js` | Opción de pago que carga el checkout |

Cada instalación del servicio cobra en **un solo merchant** de RENOVAX Payments. Solo
pueden instalar la app las tiendas que pongas en `TIENDANUBE_STORES`.

---

## 2. Requisitos

| Requisito | Detalle |
| --- | --- |
| Node.js | 18+ |
| HTTPS público | Obligatorio |
| Disco persistente | Para `DATA_FILE`. Contiene tokens: mantenlo privado. Una sola instancia |
| Tiendanube | Cuenta de Partner y app con `read_payments`, `write_payments`, `read_orders` y `write_orders` |
| RENOVAX Payments | Merchant activo en [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Instalación

1. Crea la app en el panel de Partners y pide a soporte los permisos de pago.
2. Configura estas URLs en la app:

| Campo | URL |
| --- | --- |
| Redirección tras instalar | `https://TU-SERVICIO.com/oauth/callback` |
| `store/redact` | `https://TU-SERVICIO.com/webhooks/tiendanube/store-redact` |
| `customers/redact` | `https://TU-SERVICIO.com/webhooks/tiendanube/customers-redact` |
| `customers/data_request` | `https://TU-SERVICIO.com/webhooks/tiendanube/customers-data-request` |

3. Pide a soporte que configure la **Process Payment API** de la app con
   `POST https://TU-SERVICIO.com/payments`.
4. Descarga la clave pública de Tiendanube enlazada en la
   [guía de proveedores de pago](https://tiendanube.github.io/api-documentation/guides/payment-provider)
   (sección *Request Validation*) y guárdala como `payments-public-key.pem`.
5. Despliega el servicio:

```bash
cd tiendanube
cp .env.example .env   # completa los valores
npm install
npm start
```

6. Abre `https://TU-SERVICIO.com/install` con la sesión de la tienda iniciada y acepta.
7. En el merchant de RENOVAX Payments configura:

```text
webhook_url: https://TU-SERVICIO.com/webhooks/renovax
```

---

## 4. Flujo de pago

1. El cliente elige **RENOVAX Payments** y Tiendanube envía a `/payments` el carrito
   con su total, firmado con RSA. El importe nunca se toma del navegador.
2. El servicio crea la factura, devuelve `redirect_url` y registra una transacción
   pendiente.
3. El cliente paga y el webhook de RENOVAX Payments actualiza la transacción.

| Evento de RENOVAX Payments | Transacción en Tiendanube |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | `sale` / `success` |
| `invoice.partial` | Sigue pendiente. Revísalo en el panel de RENOVAX Payments |
| `invoice.expired`, `failed`, `voided` | `sale` / `failure`. Si hubo pago parcial, sigue pendiente |
| `invoice.refunded` | `refund` / `success` |

**Reembolsos**: totales, desde el pedido en Tiendanube. Los parciales se hacen desde
el panel de RENOVAX Payments y no se reflejan en Tiendanube.

El servicio no guarda datos personales: el comprador y sus direcciones solo se envían
a RENOVAX Payments para la factura.

---

## 5. Pendiente de confirmar con Tiendanube

La documentación (versión `2025-03`) no aclara estos puntos. Compruébalos en una
tienda de prueba:

| Punto | Lo que asume la app |
| --- | --- |
| Pedido de la transacción | El `cartId` de la petición de pago es el id del pedido |
| Firma de `/payments` | Se firma la URL pública exacta y la fecha va en milisegundos, como en su ejemplo de Node |
| Respuesta de `/payments` | `201` con `redirect_url`, como en su ejemplo de JavaScript |
| URLs de regreso | Se leen de `Checkout.getData('callbackUrls')`. Si faltan, el cliente no vuelve solo a la tienda |
| `refund_url` | Admite parámetros en la URL. No documentan ninguna firma, así que la app incluye una clave secreta por factura |
| Transacciones | No documentan cómo evitar duplicados. La app lo controla con `DATA_FILE`: no lo borres |
| Firma de webhooks | HMAC-SHA256 en hexadecimal |
| Códigos de error | `payment_processing_error` también vale como `failure_code` |
| Direcciones del comprador | Si algún campo llega con otro nombre, se omite y el pago continúa |

---

## 6. Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| `401` en `/payments` | `APP_URL` no es exactamente la URL registrada, la clave pública es otra o el reloj está desfasado |
| `403` al instalar | El id de la tienda no está en `TIENDANUBE_STORES` |
| `401` en `/webhooks/renovax` | `RENOVAX_WEBHOOK_SECRET` no coincide o el proxy modifica el cuerpo |
| `503` en `/webhooks/renovax` | Tiendanube rechazó la transacción: mira el registro. RENOVAX Payments lo reintenta |

Pruebas: `npm test`

---

## 7. Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

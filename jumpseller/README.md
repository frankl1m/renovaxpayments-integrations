# RENOVAX Payments — Jumpseller

Servicio Node.js que añade **RENOVAX Payments** a una tienda Jumpseller como [pasarela de pago externa](https://jumpseller.com/support/external-payment-gateways/). No se instala nada en la tienda y no hace falta aprobación de Jumpseller.

Cada instalación usa un solo comercio de RENOVAX Payments.

## Requisitos

- Node.js 18 o superior.
- Una dirección HTTPS pública para el servicio.
- Un disco que conserve los archivos al reiniciar.

## Instalación

1. En RENOVAX Payments, en **Merchants → Editar**, crea un **Bearer Token** y copia el **Webhook Secret**.
2. Despliega el servicio:

   ```bash
   cd jumpseller
   cp .env.example .env   # complétalo
   npm install
   npm start
   ```

   Inventa `JUMPSELLER_KEY` y `JUMPSELLER_SECRET` (por ejemplo, con `openssl rand -hex 32`).
3. En el panel de Jumpseller crea un método de pago externo con:

   | Campo | Valor |
   | --- | --- |
   | URL del método de pago | `https://TU-SERVICIO/pay` |
   | Clave del método de pago | `JUMPSELLER_KEY` |
   | Secreto del método de pago | `JUMPSELLER_SECRET` |

4. En RENOVAX Payments pon como webhook `https://TU-SERVICIO/webhooks/renovax`.
5. Haz un pedido pequeño y comprueba que queda en **Paid**.

## Qué pasa con cada pago

| Evento | Pedido en Jumpseller |
| --- | --- |
| Pagado o pagado de más | **Paid** |
| Parcial, o importe distinto al del pedido | Sigue en **Pending Payment**, con un mensaje para revisarlo |
| Caducado o fallido | Sin cambio: el cliente puede pagar con una factura nueva |
| Segundo pago del mismo pedido | Jumpseller lo ignora. Queda en el registro del servicio como `SECOND payment` |

**Reembolsos:** Jumpseller no los envía a las pasarelas externas. Hazlos en RENOVAX Payments y cambia el estado del pedido a mano.

**Datos del comprador:** se envían nombre, correo, teléfono y las direcciones de facturación y envío.

## Problemas frecuentes

| Síntoma | Causa |
| --- | --- |
| «Solicitud no válida» al pagar | La clave o el secreto no coinciden con los de Jumpseller |
| Webhook 401 | `RENOVAX_WEBHOOK_SECRET` no coincide, o un proxy modificó el cuerpo |
| Webhook 503 | Jumpseller no aceptó el aviso. RENOVAX Payments lo repite |
| «Pedido no encontrado» al volver | Se perdió el archivo de `DATA_FILE`. El pago se confirma igual por el webhook |

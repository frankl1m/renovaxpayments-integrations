# RENOVAX Payments — Ecwid by Lightspeed

Servicio Node.js que añade **RENOVAX Payments** como método de pago en una tienda Ecwid, con una [app propia de la tienda](https://docs.ecwid.com/guides/payments).

Cada instalación sirve a una sola tienda y un solo comercio de RENOVAX Payments.

> **Antes de empezar:** la API de Ecwid exige un plan de pago, y el equipo de Ecwid tiene que configurar la dirección de pago (`paymentUrl`) en tu app. Sin ese paso el método no aparece.

## Requisitos

- Node.js 18 o superior.
- Una dirección HTTPS pública para el servicio.
- Un disco que conserve los archivos al reiniciar.

## Instalación

1. En RENOVAX Payments, en **Merchants → Editar**, crea un **Bearer Token** y copia el **Webhook Secret**.
2. En Ecwid abre [tus apps](https://my.ecwid.com/#develop-apps) y crea una app propia. Copia el **client secret** y el **token secreto**.
3. Despliega el servicio:

   ```bash
   cd ecwid
   cp .env.example .env   # complétalo
   npm install
   npm start
   ```

4. [Escribe al soporte de la API de Ecwid](https://docs.ecwid.com/contact-ecwid-api-support-team) y pide para tu app:
   - `paymentUrl`: `https://TU-SERVICIO/pay`
   - Permisos: `add_payment_method`, `read_store_profile`, `read_orders` y `update_orders`
5. Instala o actualiza la app en la tienda y activa el método en **Pagos**.
6. En RENOVAX Payments pon como webhook `https://TU-SERVICIO/webhooks/renovax`.
7. Haz un pedido pequeño y comprueba que queda pagado.

## Qué pasa con cada pago

| Evento | Pedido en Ecwid |
| --- | --- |
| Pagado o pagado de más | `PAID` |
| Parcial, o no cubre el pedido | `AWAITING_PAYMENT`, con una nota privada |
| Caducado o fallido | Sin cambio: sigue incompleto y el cliente puede volver a pagar |
| Segundo pago del mismo pedido | Nota privada en el pedido |

**Reembolsos:** hazlos en RENOVAX Payments y cambia el estado del pedido en Ecwid a mano.

**Datos del comprador:** se envían nombre, correo, teléfono y las direcciones de facturación y envío. Si el pedido no trae dirección de facturación, se usa la de envío.

## Problemas frecuentes

| Síntoma | Causa |
| --- | --- |
| El método no aparece en Pagos | Ecwid aún no configuró `paymentUrl` o faltan permisos |
| «Solicitud no válida» al pagar | `ECWID_CLIENT_SECRET` o `ECWID_STORE_ID` no coinciden |
| Webhook 401 | `RENOVAX_WEBHOOK_SECRET` no coincide, o un proxy modificó el cuerpo |
| Webhook 503 | Ecwid rechazó el cambio: revisa `ECWID_ACCESS_TOKEN` (el secreto, no el público) y los permisos |

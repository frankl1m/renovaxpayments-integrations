# RENOVAX Payments — Bagisto

[English](./README.en.md)

Método de pago para **Bagisto 2.5**: cripto, tarjeta, PayPal y más en una sola página de pago.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Copia la carpeta `bagisto` a `packages/renovax/bagisto` de tu proyecto.
3. En la carpeta de tu proyecto, ejecuta:

   ```bash
   composer config repositories.renovax-bagisto path packages/renovax/bagisto
   composer require renovax/bagisto-payments
   php artisan optimize:clear
   ```
4. En el panel, abre **Configuración → Ventas → Métodos de pago → RENOVAX Payments**.
5. Pega el **Bearer Token** y el **Webhook Secret** de tu merchant en [payments.renovax.net](https://payments.renovax.net) y activa el método.
6. Copia `https://TU-TIENDA/renovax/webhook` en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.

## Cómo funciona

| Caso | Qué pasa en Bagisto |
| --- | --- |
| El cliente va a pagar | Se crea el pedido en **Pago pendiente**; su carrito sigue abierto |
| Pago completo o de más | Se crea la factura y el pedido pasa a **Procesando** |
| Pago parcial, importe menor u otra moneda | El pedido queda en **Pendiente** con el comentario **REVISAR ANTES DE ENVIAR** |
| El cobro venció | El pedido se cancela; el cliente conserva el carrito y puede volver a pagar |
| El cliente cambia el carrito antes de pagar | Se cancela el pedido anterior y se crea otro |
| Segundo pago, o pago de un pedido cancelado | Solo se añade un comentario para que lo revises |

Bagisto envía el email de confirmación al crear el pedido, antes de que se pague.

**Reembolsos**: en **Ventas → Pedidos → el pedido → Reembolsar**. El dinero se devuelve al guardar. El total siempre funciona, si
el proveedor del pago lo permite. El parcial solo si el pago se recibió en la misma moneda del pedido; si no (por ejemplo, USDT),
hazlo en el panel de RENOVAX Payments. Si falla, se muestra el motivo y Bagisto no registra nada. Para anotar un reembolso ya
hecho en RENOVAX Payments, desactiva antes **Devolver el dinero al crear un reembolso**.

El botón **Detalles de la orden** abre el pedido en la cuenta del cliente. No aparece en las compras como invitado.

Al crear el cobro se envían los datos del comprador (nombre, email, teléfono, dirección de facturación y de envío). RENOVAX Payments los compara con quien paga: si no
coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

Si cambias el `APP_KEY` de la tienda, los cobros creados antes no se acreditan solos.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

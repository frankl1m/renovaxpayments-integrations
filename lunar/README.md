# RENOVAX Payments — Lunar

[English](./README.en.md)

Pago para tiendas hechas con **Lunar 1.5** (Laravel): cripto, tarjeta, PayPal y más en una sola página de pago.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Copia la carpeta `lunar` a `packages/renovax/lunar` de tu proyecto.
3. En la carpeta de tu proyecto, ejecuta:

   ```bash
   composer config repositories.renovax-lunar path packages/renovax/lunar
   composer require renovax/lunar-payments
   php artisan optimize:clear
   ```
4. Añade a tu `.env` los datos de tu merchant en [payments.renovax.net](https://payments.renovax.net) y las páginas de tu tienda:

   ```ini
   RENOVAX_TOKEN=
   RENOVAX_WEBHOOK_SECRET=
   RENOVAX_SUCCESS_URL=/checkout/gracias
   RENOVAX_CANCEL_URL=/checkout
   RENOVAX_ORDER_URL=/account/orders/{order}
   ```

   `RENOVAX_ORDER_URL` es opcional: déjala fuera si tu tienda no tiene una página de pedido.

5. Pon el botón de pago en tu checkout, después de guardar las direcciones y el envío en el carrito:

   ```blade
   <a href="{{ route('renovax.pay') }}">Pagar con RENOVAX Payments</a>
   ```

6. Copia `https://TU-TIENDA/renovax/webhook` en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.

## Las páginas de tu tienda

- **Página de éxito**: recibe el número del pedido en `session('renovax_order_id')`. Volver a ella no prueba el pago: el pedido está
  pagado cuando `$order->placed_at` tiene fecha y su estado es `payment-received`. El carrito ya se ha quitado de la sesión, así que no
  uses `CartSession` para buscar el pedido.
- **Página de cancelación**: si el carrito no está listo (falta la dirección, por ejemplo), el motivo llega en `session('error')`.
- Si prefieres tu propio botón, `Payments::driver('renovax')->payUrl($cart)` devuelve la dirección de la página de pago.

Los minutos para pagar (`RENOVAX_TTL`) y los estados del pedido se cambian en `config/renovax.php`:
`php artisan vendor:publish --tag=renovax-config`.

## Cómo funciona

| Caso | Qué pasa en Lunar |
| --- | --- |
| El cliente va a pagar | Se crea el pedido como borrador, o se actualiza si cambió el carrito |
| Pago completo o de más | El pedido se confirma como **Payment Received** y se registra la transacción |
| Pago parcial, importe menor u otra moneda | El pedido se confirma como **Pago por revisar**, con un comentario |
| El cobro venció | Nada: el pedido sigue como borrador y el cliente puede volver a pagar |
| Segundo pago, o pago de un pedido ya confirmado por otra vía | Solo se añade un comentario para que lo revises |

**Reembolsos**: en el pedido, botón **Refund** del panel. El total siempre funciona, si el proveedor del pago lo permite. El parcial solo
si el pago se recibió en la misma moneda del pedido; si no (por ejemplo, USDT), hazlo en el panel de RENOVAX Payments. Si falla, se
muestra el motivo y Lunar no registra nada.

El botón **Detalles de la orden** abre `RENOVAX_ORDER_URL`. Solo aparece si el cliente compró con su cuenta.

Al crear el cobro se envían los datos del comprador (nombre, email, teléfono, dirección de facturación y de envío). RENOVAX Payments los compara con quien paga: si no
coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

Si cambias el `APP_KEY` de la tienda, los cobros creados antes no se acreditan solos.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

# RENOVAX Payments — Aimeos

[English](./README.en.md)

Servicio de pago para **Aimeos en Laravel 2025.10 o posterior**: cripto, tarjeta, PayPal y más en una sola página de pago.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Copia la carpeta `aimeos` a `packages/renovax/aimeos` de tu proyecto.
3. En la carpeta de tu proyecto, ejecuta:

   ```bash
   composer config repositories.renovax-aimeos path packages/renovax/aimeos
   composer require renovax/aimeos-payments
   php artisan optimize:clear
   ```
4. En el panel de Aimeos, abre **Servicios** y crea uno de tipo **payment** con el proveedor `Renovax`.
5. Añade estas opciones de configuración con los datos de tu merchant en [payments.renovax.net](https://payments.renovax.net):

   | Opción | Valor |
   | --- | --- |
   | `renovax.token` | Bearer Token |
   | `renovax.webhook_secret` | Webhook Secret |
   | `renovax.ttl` | Minutos para pagar (opcional, 15 por defecto) |

6. Copia `https://TU-TIENDA/renovax/webhook` en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.
Si cambias el código del servicio, los cobros creados antes no se acreditan solos.

## Cómo funciona

| Caso | Qué pasa en Aimeos |
| --- | --- |
| Pago completo o de más | El pago del pedido pasa a **Recibido** |
| Pago parcial, importe menor u otra moneda | El pago queda en **Pendiente** con la nota `REVIEW-BEFORE-SHIPPING` |
| El cobro venció | El pago pasa a **Cancelado**, si nadie lo pagó antes |
| Segundo pago, o pago de un pedido cancelado | Solo se añade una nota (`SECOND-PAYMENT` o `REVIEW`) |

Las notas están en los datos del servicio de pago, dentro del pedido, y solo en inglés. Si guardas el pedido desde el panel,
Aimeos cambia su tipo y el cliente podría llegar a verlas.

**Reembolsos**: en el pedido, pestaña **Transacciones → Reembolsar**. El total siempre funciona, si el proveedor del pago lo
permite. El parcial solo si el pago se recibió en la misma moneda del pedido; si no (por ejemplo, USDT), hazlo en el panel de
RENOVAX Payments. Si falla, se muestra el motivo y Aimeos no registra nada.

El botón **Detalles de la orden** abre la cuenta del cliente. Solo aparece si compró con su cuenta.

Al crear el cobro se envían los datos del comprador (nombre, email, teléfono, dirección de facturación y de envío). RENOVAX Payments los compara con quien paga: si no
coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

Si cambias el `APP_KEY` de la tienda, los cobros creados antes no se acreditan solos.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

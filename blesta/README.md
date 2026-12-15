# RENOVAX Payments — Blesta

[English](./README.en.md)

Pasarela para **Blesta 5.x** (PHP 7.4+ con `curl`): cripto, tarjeta, PayPal y más en una sola página de pago.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Sube la carpeta `blesta/renovaxpayments` a `components/gateways/nonmerchant/` de tu Blesta.
3. En **Settings → Company → Payment Gateways → Available**, instala **RENOVAX Payments**.
4. Pulsa **Manage**, pega el **Bearer Token** y el **Webhook Secret** de tu merchant en [payments.renovax.net](https://payments.renovax.net) y marca tus monedas.
5. Copia la dirección de webhook que muestra esa pantalla en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.

## Cómo funciona

| Caso | Qué pasa en Blesta |
| --- | --- |
| Pago completo o de más | Se registra la transacción y se aplica a las facturas, por el importe cobrado |
| Pago parcial | No se registra: revísalo en RENOVAX Payments |
| El cobro venció o cambió el importe | Se crea un cobro nuevo al volver a pagar |
| Otra moneda u otro cliente | No se registra; queda en **Tools → Logs → Gateway** |

**Reembolsos**: desde la transacción en Blesta. El total siempre funciona, si el proveedor del pago lo permite. El parcial solo
si el pago se recibió en la misma moneda de la factura; si no (por ejemplo, USDT), hazlo en el panel de RENOVAX Payments.

El botón **Detalles de la orden** abre la lista de facturas del cliente.

Al crear el cobro se envían los datos del comprador (nombre, email y dirección de facturación). RENOVAX Payments los
compara con quien paga: si no coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

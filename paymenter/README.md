# RENOVAX Payments — Paymenter

[English](./README.en.md)

Extensión de pago para **Paymenter 1.6+**: cripto, tarjeta, PayPal y más en una sola página de pago.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Sube la carpeta `paymenter/RenovaxPayments` a `extensions/Gateways/` de tu Paymenter.
3. En el panel de administración, abre **Gateways → New gateway** y elige **RenovaxPayments**.
4. Pega el **Bearer Token** y el **Webhook Secret** de tu merchant en [payments.renovax.net](https://payments.renovax.net).
5. Copia `https://TU-DOMINIO/extensions/renovaxpayments/webhook` en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.

## Cómo funciona

| Caso | Qué pasa en Paymenter |
| --- | --- |
| Pago completo o de más | Se añade el pago a la factura, por el importe cobrado |
| Pago parcial | No se añade: revísalo en RENOVAX Payments |
| El cobro venció o cambió el importe | Se crea un cobro nuevo al volver a pagar |
| Otra moneda | No se añade; queda en el log de Paymenter |

**Reembolsos**: desde la transacción en Paymenter. El total siempre funciona, si el proveedor del pago lo permite. El parcial solo
si el pago se recibió en la misma moneda de la factura; si no (por ejemplo, USDT), hazlo en el panel de RENOVAX Payments.

El botón **Detalles de la orden** abre la factura.

Al crear el cobro se envían los datos del comprador (nombre, email y dirección de facturación). RENOVAX Payments los
compara con quien paga: si no coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

Si cambias el `APP_KEY` de Paymenter, los cobros creados antes no se acreditan solos.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

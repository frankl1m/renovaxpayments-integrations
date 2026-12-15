# RENOVAX Payments — FOSSBilling

[English](./README.en.md)

Adaptador de pago para **FOSSBilling 0.8.x**: cripto, tarjeta, PayPal y más en una sola página de pago.
Las versiones siguientes cambian la forma de los adaptadores: no actualices FOSSBilling sin comprobar antes que hay una versión compatible.

## Instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Sube la carpeta `fossbilling/RenovaxPayments` a `library/Payment/Adapter/` de tu FOSSBilling.
3. En **System → Payment gateways → New payment gateway**, instala **RenovaxPayments**.
4. Edítalo, actívalo y pega el **Bearer Token** y el **Webhook Secret** de tu merchant en [payments.renovax.net](https://payments.renovax.net).
5. Copia la **IPN Callback URL** de esa pantalla (`https://TU-DOMINIO/ipn.php?gateway_id=N`) en el campo `webhook_url` del merchant.

La dirección del webhook debe ser `https://`. Cada merchant tiene una sola: usa un merchant distinto para cada instalación.

## Cómo funciona

| Caso | Qué pasa en FOSSBilling |
| --- | --- |
| Pago completo o de más | El importe cobrado entra en el saldo del cliente y con él se paga la factura |
| Pago parcial | Solo se anota en **Transactions**: revísalo en RENOVAX Payments |
| El cobro venció o cambió el importe | Se crea un cobro nuevo al volver a pagar |
| Otra moneda | La transacción queda en error, para revisarla a mano |

**Reembolsos**: en el panel de RENOVAX Payments. FOSSBilling no los envía a las pasarelas.

El botón **Detalles de la orden** abre la factura. Pide iniciar sesión, salvo que permitas abrir facturas con su enlace.

Al crear el cobro se envían los datos del comprador (nombre, email y dirección de facturación). RENOVAX Payments los
compara con quien paga: si no coinciden, el pago puede quedar en revisión. Menciónalo en tu política de privacidad.

## Si un pago no se acredita

Con PHP-FPM, FOSSBilling responde `200` **antes** de procesar el webhook. Si luego falla, RENOVAX Payments lo da por entregado y no lo
repite. La transacción queda en **error**: abre **Invoices → Transactions**, corrige la causa y pulsa **Process**. Es seguro repetirlo:
el mismo pago nunca se acredita dos veces. Con Apache (`mod_php`) la respuesta es `503` y RENOVAX Payments lo repite durante unos 3 días.

## Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

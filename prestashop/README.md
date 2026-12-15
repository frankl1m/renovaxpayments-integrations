# RENOVAX Payments — PrestaShop

[English](./README.en.md)

Módulo de pago para **PrestaShop 1.7.7+, 8.x y 9.x**: cripto, tarjeta, PayPal y más en una sola página de pago.

## Descargar e instalar

1. Descarga el [ZIP del repositorio](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) y descomprímelo.
2. Entra en `prestashop/` y comprime la carpeta `renovaxpayments` en `renovaxpayments.zip`. El ZIP debe contener la carpeta, no solo sus archivos.
3. En tu tienda, abre **Módulos → Gestor de módulos → Subir un módulo** y elige `renovaxpayments.zip`.
4. Pulsa **Configurar** y pega el **Bearer Token** y el **Webhook Secret** de tu merchant en [payments.renovax.net](https://payments.renovax.net).
5. Copia la **URL de webhook** que muestra esa pantalla en el campo `webhook_url` del merchant. Debe ser `https://`.

No subas el ZIP del repositorio directamente: contiene todas las integraciones y PrestaShop lo rechazará.
Usa un merchant distinto para cada tienda.

## Datos del comprador

Al crear el cobro se envían el nombre, el email, la dirección de facturación y la de entrega. RENOVAX Payments los
compara con quien paga: si no coinciden, el pago puede quedar en revisión. Menciónalo en la política de privacidad de tu tienda.

## Guía completa

Webhook y firewall, reembolsos, detalles de la orden y solución de problemas: [guía del módulo](./renovaxpayments/README.md).

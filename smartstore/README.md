# RENOVAX Payments — Smartstore

Cobra en **Smartstore** con RENOVAX Payments (cripto, tarjetas, PayPal, PIX, Mercado
Pago, etc.). El cliente paga en la página de RENOVAX Payments y un webhook
firmado marca el pedido como pagado.

## Requisitos

Smartstore 7.0.0, su código fuente, el SDK de .NET 11.0 para compilar y HTTPS.

## Compilar

El plugin se compila dentro del código fuente de la **misma versión** de
Smartstore que usa tu tienda:

1. Copia la carpeta `Smartstore.Renovax/` en `src/Smartstore.Modules/`.
2. Desde la raíz del código fuente:
   `dotnet build src/Smartstore.Modules/Smartstore.Renovax/Smartstore.Renovax.csproj -c Release`
3. El resultado queda en `src/Smartstore.Web/Modules/Smartstore.Renovax/`.

## Instalación

1. Copia esa carpeta en `Modules/Smartstore.Renovax/` de tu tienda.
2. Reinicia la aplicación y, en **Plugins → Manage plugins**, instala **RENOVAX Payments**.
3. En **Configuration → Payment methods** activa RENOVAX Payments y abre su configuración.
   Pon el **Bearer Token** y el **Webhook Secret** (en RENOVAX Payments:
   **Merchants → Editar**).
4. Copia la URL de webhook que aparece ahí en tu comercio de RENOVAX Payments:
   `https://TU-TIENDA.com/renovax/webhook/`

Los textos en español se instalan si la tienda ya tiene ese idioma. Si lo añades después, actualiza los textos del plugin desde la lista de plugins.

## Cómo funciona

| Evento | Pedido en Smartstore |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Pagado + nota |
| Pagada, pero el importe o la moneda no cubren el pedido | Sigue pendiente + nota, para revisarlo |
| `invoice.partial` | Sigue pendiente + nota, para revisarlo |
| `invoice.expired` | Sigue pendiente + nota: el cliente puede reintentar |
| Otro pago de un pedido ya pagado | Nota: revisa si debes devolverlo |

- La factura se crea en la **moneda principal**, que es en la que Smartstore guarda el total, aunque el cliente vea los precios en otra.
- Si la factura expiró o el total cambió, el botón para reintentar el pago de la
  página del pedido crea una nueva. También se acepta el pago de una anterior si
  cubre el pedido.
- El plugin **no cancela** los pedidos sin pagar.
- La factura lleva el nombre, el correo, la dirección de facturación y la de
  envío del comprador, y un enlace a la página de su pedido.

## Reembolsos

Se hacen en **Sales → Orders → el pedido → Refund** o **Partial refund**.
El reembolso total funciona siempre. El parcial solo si el cliente pagó en la
moneda del pedido: si pagó en otra (p. ej. USDT), hazlo en el panel de RENOVAX
Payments.

Si RENOVAX Payments rechaza el reembolso, el motivo queda en las notas del pedido.

## Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| "No se pudo iniciar el pago" | Token ausente o incorrecto. Mira el registro de errores de la tienda |
| El pedido sigue pendiente tras pagar | Webhook sin registrar, secreto incorrecto (`401`), sin configurar (`503`) o un firewall que lo bloquea |

Soporte: [payments.renovax.net/support](https://payments.renovax.net/support)

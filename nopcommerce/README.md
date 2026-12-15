# RENOVAX Payments — nopCommerce

Cobra en **nopCommerce** con RENOVAX Payments (cripto, tarjetas, PayPal, PIX, Mercado
Pago, etc.). El cliente paga en la página de RENOVAX Payments y un webhook
firmado marca el pedido como pagado.

## Requisitos

nopCommerce 5.00, su código fuente, el SDK de .NET 10.0 para compilar y HTTPS.

## Compilar

El plugin se compila dentro del código fuente de la **misma versión** de
nopCommerce que usa tu tienda:

1. Copia la carpeta `Nop.Plugin.Payments.Renovax/` en `src/Plugins/`.
2. Desde la raíz del código fuente:
   `dotnet build src/Plugins/Nop.Plugin.Payments.Renovax/Nop.Plugin.Payments.Renovax.csproj -c Release`
3. El resultado queda en `src/Presentation/Nop.Web/Plugins/Payments.Renovax/`.

## Instalación

1. Copia esa carpeta en `Plugins/Payments.Renovax/` de tu tienda.
2. En **Configuration → Local plugins** pulsa **Reload list of plugins**, instala **RENOVAX Payments** y reinicia la aplicación si lo pide.
3. En **Configuration → Payment methods** activa RENOVAX Payments y pulsa **Configure**.
   Pon el **Bearer Token** y el **Webhook Secret** (en RENOVAX Payments:
   **Merchants → Editar**).
4. Copia la URL de webhook que aparece ahí en tu comercio de RENOVAX Payments:
   `https://TU-TIENDA.com/Plugins/Renovax/Webhook`

Los textos en español se instalan si la tienda ya tiene ese idioma. Si lo añades después, reinstala el plugin (se pierde su configuración).

## Cómo funciona

| Evento | Pedido en nopCommerce |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Pagado + nota |
| Pagada, pero el importe o la moneda no cubren el pedido | Sigue pendiente + nota, para revisarlo |
| `invoice.partial` | Sigue pendiente + nota, para revisarlo |
| `invoice.expired` | Sigue pendiente + nota: el cliente puede reintentar |
| Otro pago de un pedido ya pagado | Nota: revisa si debes devolverlo |

- La factura se crea en la **moneda principal de la tienda**, que es en la que nopCommerce guarda el total, aunque el cliente vea los precios en otra.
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

## Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| "No se pudo iniciar el pago" | Token ausente o incorrecto. Mira el registro de errores de la tienda |
| El pedido sigue pendiente tras pagar | Webhook sin registrar, secreto incorrecto (`401`), sin configurar (`503`) o un firewall que lo bloquea |

Soporte: [payments.renovax.net/support](https://payments.renovax.net/support)

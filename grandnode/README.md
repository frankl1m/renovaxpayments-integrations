# RENOVAX Payments — GrandNode

Cobra en **GrandNode** con RENOVAX Payments (cripto, tarjetas, PayPal, PIX, Mercado
Pago, etc.). El cliente paga en la página de RENOVAX Payments y un webhook
firmado marca el pedido como pagado.

## Requisitos

GrandNode 2.4, su código fuente, el SDK de .NET 10.0 para compilar y HTTPS.

## Compilar

El plugin se compila dentro del código fuente de la **misma versión** de
GrandNode que usa tu tienda:

1. Copia la carpeta `Payments.Renovax/` en `src/Plugins/`.
2. Desde la raíz del código fuente:
   `dotnet build src/Plugins/Payments.Renovax/Payments.Renovax.csproj -c Release`
3. El resultado queda en `src/Web/Grand.Web/Plugins/Payments.Renovax/`.

## Instalación

1. Copia esa carpeta en `Plugins/Payments.Renovax/` de tu tienda.
2. Reinicia la aplicación y, en la lista de plugins del panel (`/Admin/Plugin/List`), instala **RENOVAX Payments**. La aplicación se detiene al instalar: tu servidor debe volver a arrancarla.
3. Activa RENOVAX Payments en los métodos de pago (`/Admin/Payment/Methods`) y abre su configuración (`/Admin/Renovax/Configure`).
   Pon el **Bearer Token** y el **Webhook Secret** (en RENOVAX Payments:
   **Merchants → Editar**).
4. Copia la URL de webhook que aparece ahí en tu comercio de RENOVAX Payments:
   `https://TU-TIENDA.com/Plugins/Renovax/Webhook`

Los textos en español se instalan si la tienda ya tiene ese idioma. Si lo añades después, reinstala el plugin (se pierde su configuración).

## Cómo funciona

| Evento | Pedido en GrandNode |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Pagado + nota |
| Pagada, pero el importe o la moneda no cubren el pedido | Sigue pendiente + nota, para revisarlo |
| `invoice.partial` | Sigue pendiente + nota, para revisarlo |
| `invoice.expired` | Sigue pendiente + nota: el cliente puede reintentar |
| Otro pago de un pedido ya pagado | Nota: revisa si debes devolverlo |

- La factura se crea en la **moneda del pedido**, la que eligió el cliente, que es en la que GrandNode guarda el total.
- Si la factura expiró o el total cambió, el botón para reintentar el pago de la
  página del pedido crea una nueva. También se acepta el pago de una anterior si
  cubre el pedido.
- El plugin **no cancela** los pedidos sin pagar.
- La factura lleva el nombre, el correo, la dirección de facturación y la de
  envío del comprador, y un enlace a la página de su pedido.

## Reembolsos

Se hacen en la **transacción de pago** del pedido en el panel (**Refund** o **Partial refund**).
El reembolso total funciona siempre. El parcial solo si el cliente pagó en la
moneda del pedido: si pagó en otra (p. ej. USDT), hazlo en el panel de RENOVAX
Payments.

Si RENOVAX Payments rechaza el reembolso, el motivo queda en las notas del pedido con `refund FAILED`: la ventana de reembolso parcial de GrandNode no lo muestra. Tras un reembolso parcial, GrandNode solo cambia la transacción: el pedido sigue como pagado.

Si la tienda corre en **varios servidores**, dos avisos del mismo pedido podrían procesarse a la vez: el bloqueo solo funciona dentro de cada servidor.

## Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| "No se pudo iniciar el pago" | Token ausente o incorrecto. Mira el registro de errores de la tienda |
| El pedido sigue pendiente tras pagar | Webhook sin registrar, secreto incorrecto (`401`), sin configurar (`503`) o un firewall que lo bloquea |

Soporte: [payments.renovax.net/support](https://payments.renovax.net/support)

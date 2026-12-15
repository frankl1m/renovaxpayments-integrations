# RENOVAX Payments — Easy Digital Downloads

Cobra en **Easy Digital Downloads 3.x** con RENOVAX Payments (cripto, tarjetas,
PayPal, PIX, Mercado Pago, etc.). El cliente paga en la página de RENOVAX
Payments y un webhook firmado completa el pedido.

## Requisitos

WordPress 6.2+, Easy Digital Downloads 3.1+, PHP 7.4+ con `curl` y HTTPS.

## Instalación

1. Comprime la carpeta `renovaxpayments-edd/` y súbela en **Plugins → Añadir nuevo →
   Subir plugin**, o cópiala a `wp-content/plugins/`. Actívalo.
2. En **Descargas → Ajustes → Pagos → RENOVAX Payments** pon el **Bearer Token**
   y el **Webhook Secret** (en RENOVAX Payments: **Comercios → Editar**).
3. Copia la **Webhook URL** que aparece ahí en el `webhook_url` del comercio:
   `https://TU-TIENDA.com/wp-json/renovax-edd/v1/webhook`
4. Activa **RENOVAX Payments** en la lista de pasarelas activas.

## Cómo funciona

| Evento | Pedido en EDD |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | `complete` + nota |
| Pagada, pero la factura no cubre el pedido | `processing` + nota, para revisión manual |
| `invoice.partial` | `processing` + nota, para revisión manual |
| `invoice.expired` | `abandoned`, solo si seguía `pending` |

- Si el cliente lo intenta de nuevo cuando la factura ya expiró, el mismo pedido
  recibe una factura nueva. También se acepta un pago tardío de la anterior.
- La factura incluye el nombre y el correo del comprador, y la dirección de
  facturación si tu checkout la pide.

## Reembolsos

Al reembolsar el pedido en EDD, marca **Refund the payment in RENOVAX
Payments**. El reembolso parcial solo funciona si el cliente pagó en la moneda
del pedido. Si pagó en otra (p. ej. USDT), hazlo en el panel de RENOVAX Payments.

**Revisa después las notas del pedido**: EDD registra el reembolso aunque
RENOVAX Payments lo rechace. En ese caso la nota dice `FAILED`.

## Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| La pasarela no aparece en el checkout | No está activada en la lista de pasarelas activas |
| "The payment could not be started" | Token ausente o incorrecto. Mira **Descargas → Herramientas → Registros → Errores de pasarela** |
| El pedido sigue `pending` tras pagar | Webhook URL sin registrar, secreto incorrecto (`401`) o un firewall que lo bloquea |

Soporte: [payments.renovax.net/support](https://payments.renovax.net/support)

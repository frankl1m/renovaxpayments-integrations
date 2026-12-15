# RENOVAX Payments — Plugin para HikaShop (Joomla)

Cobra los pedidos de tu tienda **HikaShop** con **RENOVAX Payments** (crypto, PayPal, Stripe, PIX,
Mercado Pago, etc.). El cliente paga en la página de RENOVAX Payments y un webhook firmado marca el
pedido como pagado.

---

## 1. Requisitos

| Requisito | Detalle |
| --- | --- |
| HikaShop | Probado con HikaShop Starter 6.8.4 en Joomla 6.2.2. Otras versiones no se han probado |
| PHP | 7.4+ con la extensión `curl` |
| Base de datos | MySQL o MariaDB |
| HTTPS | Obligatorio: RENOVAX Payments solo entrega webhooks a URLs `https://` |
| Cuenta RENOVAX Payments | Merchant activo en [payments.renovax.net](https://payments.renovax.net) con al menos un método de pago |

---

## 2. Instalación

1. Crea el paquete, con `renovaxpayments.xml` en su raíz:

   ```bash
   cd hikashop/renovaxpayments && zip -r ../plg_hikashoppayment_renovaxpayments.zip .
   ```

2. En Joomla: **System → Install → Extensions**, sube el archivo.
3. En HikaShop: **System → Payment methods → New → RENOVAX Payments**.
4. Rellena la configuración, publica el método y guarda:

| Campo | Valor |
| --- | --- |
| **Bearer Token** y **Webhook Secret** | En RENOVAX Payments: **Merchants → (tu merchant) → Edit → API Tokens** |
| **API Base URL** | `https://payments.renovax.net` |
| **Invoice expiry** | Minutos de validez de la factura, de 1 a 1440 (por defecto 15) |
| **Paid order status** | Estado del pedido pagado (por defecto *confirmed*) |

5. Copia la **Webhook URL** que muestra esa pantalla en la configuración del merchant en RENOVAX Payments:

   ```text
   https://TU-SITIO.com/index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=renovaxpayments&tmpl=component
   ```

El método no aparece en el checkout mientras falte el token o el secret.

---

## 3. Flujo de pago

1. El cliente confirma el pedido. HikaShop lo guarda como *created* y el plugin crea una factura por su
   total, en su moneda, y lleva al cliente a la página de pago.
2. Si la factura caduca y el cliente recarga la página de confirmación, obtiene una nueva para el mismo
   pedido. Si vuelve al checkout y cambia algo, HikaShop crea otro pedido.
3. Al confirmarse el pago, el webhook cambia el estado del pedido.

| Evento | Acción en HikaShop |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Pedido pagado, con la factura y la transacción en el historial |
| Igual, pero el importe o la moneda no cubren el pedido | Nota *REVIEW BEFORE SHIPPING*; el estado no cambia |
| Igual, pero el pedido ya estaba pagado, cancelado o cerrado | Solo una nota; el estado no cambia |
| `invoice.partial`, `invoice.partial_settled` | Nota *PARTIAL PAYMENT*; el estado no cambia |
| `invoice.expired` y los demás | Nada |

Cada pago y cada nota avisan también al correo de notificaciones de pago de HikaShop.

**Datos del comprador**: se envían el nombre, el correo, el teléfono y las direcciones de facturación y
envío del pedido.

**Detalles del pedido**: el botón de la página de pago abre el pedido en HikaShop. Los invitados entran
con el enlace; los clientes registrados deben iniciar sesión.

**Reembolsos**: se hacen desde RENOVAX Payments; después cambia el estado del pedido en HikaShop.

---

## 4. Webhook

El cuerpo se firma con HMAC-SHA256: excluye la URL de cualquier regla del WAF, CAPTCHA o proxy que
modifique la petición, y deja pasar los headers `X-Renovax-*`.

| Respuesta | Significado |
| --- | --- |
| `200` | Guardado, repetido o ignorado |
| `401` | La firma no es válida: revisa el **Webhook Secret** |
| `500` | Ningún método RENOVAX Payments tiene **Webhook Secret** |
| `503` | No se pudo guardar, el pedido no existe o es de otro sitio. RENOVAX Payments reintenta |

Los errores quedan en el registro de HikaShop, con el origen `renovaxpayments`. No cambies `$secret` en
el `configuration.php` de Joomla mientras haya pagos pendientes: identifica las facturas de tu sitio.

---

## 5. Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

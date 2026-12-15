# RENOVAX Payments — Extensión para OpenCart 4.1

Cobra los pedidos de tu tienda **OpenCart** con **RENOVAX Payments** (crypto, PayPal, Stripe, PIX,
Mercado Pago, etc.). El cliente paga en la página de RENOVAX Payments y un webhook firmado marca el
pedido como pagado.

---

## 1. Requisitos

| Requisito | Detalle |
| --- | --- |
| OpenCart | 4.1.x (probado con 4.1.0.4). **OpenCart 3 no es compatible**, y OpenCart 4.0 no se ha probado |
| PHP | El que pide OpenCart 4.1, con la extensión `curl` |
| Base de datos | MySQL o MariaDB |
| HTTPS | Obligatorio: RENOVAX Payments solo entrega webhooks a URLs `https://` |
| Cuenta RENOVAX Payments | Merchant activo en [payments.renovax.net](https://payments.renovax.net) con al menos un método de pago |

---

## 2. Instalación

1. Crea el paquete. El archivo **debe** llamarse `renovaxpayments.ocmod.zip` (OpenCart usa ese nombre
   para la carpeta) y `install.json` debe quedar en su raíz:

   ```bash
   cd opencart/renovaxpayments && zip -r ../renovaxpayments.ocmod.zip .
   ```

2. En el admin: **Extensions → Installer**, sube el archivo y pulsa **Install**.
3. **Extensions → Extensions → Payments → RENOVAX Payments → Install**, y después **Edit**.
4. Rellena la configuración y activa **Status**:

| Campo | Valor |
| --- | --- |
| **Bearer Token** y **Webhook Secret** | En RENOVAX Payments: **Merchants → (tu merchant) → Edit → API Tokens** |
| **API Base URL** | `https://payments.renovax.net` |
| **Invoice expiry** | Minutos de validez de la factura, de 1 a 1440 (por defecto 15) |
| **Paid order status** | Estado del pedido pagado (por defecto *Processing*) |
| **Manual review order status** | Estado para pagos parciales o que no coinciden (por defecto *Pending*). Debe ser distinto del anterior |
| **Geo Zone** | Solo se aplica si la tienda pide la dirección de facturación |

5. Copia la **Webhook URL** que muestra esa pantalla en la configuración del merchant en RENOVAX Payments:

   ```text
   https://TU-TIENDA.com/index.php?route=extension/renovaxpayments/payment/renovaxpayments.webhook
   ```

El método no aparece en el checkout mientras falte el token o el secret, ni en carritos con suscripciones.

---

## 3. Flujo de pago

1. El cliente elige RENOVAX Payments y pulsa **Confirm Order**. Se crea una factura por el total del
   pedido, en la moneda del pedido.
2. Hasta que llega un pago, el pedido queda sin estado (**Sales → Orders**, filtro *Missing Orders*):
   no descuenta stock ni envía correos. Si la factura caduca, el cliente puede confirmar otra vez y
   obtiene una nueva.
3. Al confirmarse el pago, el webhook cambia el estado del pedido.

| Evento | Acción en OpenCart |
| --- | --- |
| `invoice.paid`, `invoice.overpaid` | Pedido pagado, con la factura y la transacción en el historial |
| Igual, pero el importe o la moneda no cubren el pedido | Estado de revisión y nota *REVIEW BEFORE SHIPPING* |
| Igual, pero el pedido ya estaba pagado o cerrado | Solo una nota; el estado no cambia |
| `invoice.partial`, `invoice.partial_settled` | Estado de revisión y nota *PARTIAL PAYMENT* |
| `invoice.expired` y los demás | Nada |

Las notas de revisión no se envían al cliente.

**Datos del comprador**: se envían el nombre, el correo, el teléfono y las direcciones de facturación y
envío que tenga el pedido. OpenCart no pide la dirección de facturación por defecto.

**Detalles del pedido**: el botón de la página de pago abre una página de la tienda con los productos y
los totales, sin datos personales y con un enlace firmado.

**Reembolsos**: se hacen desde RENOVAX Payments; después cambia el estado del pedido en OpenCart.

---

## 4. Webhook

El cuerpo se firma con HMAC-SHA256: excluye la URL de cualquier regla del WAF, CAPTCHA o proxy que
modifique la petición, y deja pasar los headers `X-Renovax-*`.

| Respuesta | Significado |
| --- | --- |
| `200` | Guardado, repetido o ignorado |
| `401` | La firma no es válida: revisa el **Webhook Secret** |
| `500` | Falta el **Webhook Secret** |
| `503` | No se pudo guardar, el pedido no existe o es de otra tienda. RENOVAX Payments reintenta |

En modo mantenimiento OpenCart responde `503`: los pagos se registran al reintentarse. Los errores
quedan en **System → Maintenance → Error Logs**, con el texto `RENOVAX Payments`.

---

## 5. Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

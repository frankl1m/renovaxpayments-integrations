# RENOVAX Payments — Módulo para Odoo

Proveedor de pago para **Odoo 19.0** (Community y Enterprise). El cliente paga en
el checkout alojado de **RENOVAX Payments** (crypto, tarjeta, PayPal, PIX, etc.) y
un webhook firmado confirma la transacción en la tienda online, los presupuestos y
las facturas.

> Solo funciona en **19.0**. La API interna de pagos de Odoo cambió en esa versión:
> no lo instales en 18.0 ni anteriores.

---

## 1. Archivos incluidos

| Ruta | Propósito |
| --- | --- |
| `payment_renovax/models/` | Credenciales, creación de la factura, estados y reembolsos |
| `payment_renovax/controllers/` | Retorno del cliente y webhook firmado |
| `payment_renovax/data/`, `views/` | Proveedor, método de pago y formulario |
| `payment_renovax/tests/` | Pruebas del módulo |

---

## 2. Requisitos

| Requisito | Detalle |
| --- | --- |
| Odoo | 19.0 en servidor propio u Odoo.sh. Odoo Online no admite módulos externos |
| HTTPS | Obligatorio para recibir el webhook |
| Salida HTTPS | TCP 443 hacia `payments.renovax.net` |
| Cuenta RENOVAX Payments | Merchant activo en [payments.renovax.net](https://payments.renovax.net) |

---

## 3. Instalación

1. En RENOVAX Payments, **Merchants → (tu merchant) → Edit → API Tokens**: crea un
   **Bearer Token** y copia el **Webhook Secret**.
2. Copia `payment_renovax/` a tu carpeta de addons y reinicia Odoo.
3. Activa el modo desarrollador, entra en **Aplicaciones → Actualizar lista** e
   instala **Payment Provider: RENOVAX Payments**.
4. En **Contabilidad o Sitio web → Configuración → Proveedores de pago → RENOVAX
   Payments**, pega las credenciales, pon el estado en **Habilitado** y publícalo.
5. En el merchant de RENOVAX Payments configura:

```text
webhook_url: https://TU-ODOO.com/payment/renovax/webhook
```

> El modo **Prueba** de Odoo no es un sandbox: usa las mismas credenciales y los
> pagos son reales.

Si tu servidor tiene varias bases de datos, configura `dbfilter` para que el
webhook llegue a la correcta.

---

## 4. Flujo de pago

1. El cliente elige **RENOVAX Payments** y Odoo crea una factura con el importe,
   la moneda, los datos del comprador y, si hay pedido, su dirección de envío y el
   enlace a su página en el portal.
2. El cliente paga en RENOVAX Payments y vuelve a `/payment/status`.
3. El webhook confirma la transacción si la firma, el importe y la moneda coinciden.

| Estado en RENOVAX Payments | Transacción en Odoo |
| --- | --- |
| Pagado o pagado de más | **Hecho** |
| Pago parcial | **Pendiente**, con un aviso para revisarlo |
| Expirado, fallido o anulado | **Cancelado**. Si el dinero llega después, pasa a **Hecho** |
| Reembolso total desde el panel de RENOVAX | Crea el reembolso en Odoo |

**Reembolsos**: desde el pago en Contabilidad, totales o parciales. El parcial solo
es posible si el cliente pagó en la moneda del pedido; si pagó en otra (por ejemplo
USDT), hazlo desde el panel de RENOVAX Payments.

---

## 5. Filtros para el webhook

No modifiques el cuerpo ni las cabeceras `X-Renovax-*` de
`/payment/renovax/webhook`, y exclúyela de CAPTCHA y anti-bots.

---

## 6. Solución de problemas

| Síntoma | Causa probable |
| --- | --- |
| Webhook con `403` | El **Webhook Secret** no coincide o el proxy cambia el cuerpo |
| Webhook con `503` | La transacción no existe en esa base de datos: revisa `dbfilter` |
| Webhook con `404` | El módulo no está instalado en esa base de datos |
| No aparece en el checkout | El proveedor no está habilitado o publicado, o el método de pago está inactivo |

Pruebas: `odoo -d BASE_DE_PRUEBA -i payment_renovax --test-tags /payment_renovax --stop-after-init`

---

## 7. Soporte

[payments.renovax.net/support](https://payments.renovax.net/support)

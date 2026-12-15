# RENOVAX Payments — Integrations

Official integration code to connect your platform with **RENOVAX Payments**.

🌐 [payments.renovax.net](https://payments.renovax.net)

## Available integrations

| Platform | Folder |
| --- | --- |
| Aimeos (Laravel) | [`aimeos/`](./aimeos/) |
| Bagisto (Laravel) | [`bagisto/`](./bagisto/) |
| BILLmanager | [`billmanager/`](./billmanager/) |
| Blesta | [`blesta/`](./blesta/) |
| DHRU Fusion | [`dhru-fusion/`](./dhru-fusion/) |
| Easy Digital Downloads | [`edd/`](./edd/) |
| Ecwid | [`ecwid/`](./ecwid/) |
| FOSSBilling | [`fossbilling/`](./fossbilling/) |
| GrandNode | [`grandnode/`](./grandnode/) |
| HikaShop (Joomla) | [`hikashop/`](./hikashop/) |
| Jumpseller | [`jumpseller/`](./jumpseller/) |
| Lunar (Laravel) | [`lunar/`](./lunar/) |
| Magento 2 | [`magento2/`](./magento2/) |
| nopCommerce | [`nopcommerce/`](./nopcommerce/) |
| Odoo 19 | [`odoo/`](./odoo/) |
| OpenCart 4 | [`opencart/`](./opencart/) |
| Paymenter | [`paymenter/`](./paymenter/) |
| PrestaShop | [`prestashop/`](./prestashop/) |
| Saleor | [`saleor/`](./saleor/) |
| Shopify | [`shopify/`](./shopify/) |
| Smartstore | [`smartstore/`](./smartstore/) |
| SMM panels | [`smm-panel/`](./smm-panel/) |
| Tiendanube (Nuvemshop) | [`tiendanube/`](./tiendanube/) |
| WebX | [`webx/`](./webx/) |
| WHMCS | [`whmcs/`](./whmcs/) |
| Wix | [`wix/`](./wix/) |
| WooCommerce | [`woocommerce/`](./woocommerce/) |

Each folder includes its own README with installation instructions.

### Payment handling

| Platform | Partial payment | Where to request a refund |
|---|---|---|
| Aimeos (Laravel) | Pending, with a review note | Aimeos |
| Bagisto (Laravel) | Pending, with a review comment | Bagisto |
| BILLmanager | In payment | RENOVAX |
| Blesta | Manual review in RENOVAX | Blesta |
| DHRU Fusion | Accumulate until final settlement | RENOVAX |
| Easy Digital Downloads | Processing, with a note | EDD |
| Ecwid | Awaiting payment, with a private note | RENOVAX |
| FOSSBilling | Noted in Transactions | RENOVAX |
| GrandNode | Pending, with a note | GrandNode |
| HikaShop (Joomla) | Order note and email to the merchant | RENOVAX |
| Jumpseller | Pending payment | RENOVAX |
| Lunar (Laravel) | Order to review, with a comment | Lunar |
| Magento 2 | Hold | Magento |
| nopCommerce | Pending, with a note | nopCommerce |
| Odoo 19 | Pending, with a warning | Odoo |
| OpenCart 4 | Review status, with a note | RENOVAX |
| Paymenter | Manual review in RENOVAX | Paymenter |
| PrestaShop | Review existing order | PrestaShop |
| Saleor | Manual reconciliation | Saleor |
| Shopify | Order note | RENOVAX |
| Smartstore | Pending, with a note | Smartstore |
| SMM panels | Not credited until completed or settled | RENOVAX |
| Tiendanube (Nuvemshop) | Pending | Tiendanube (full only) |
| WebX | Manual balance review | RENOVAX |
| WHMCS | Manual reconciliation | WHMCS |
| Wix | Pending | Wix |
| WooCommerce | Order on hold | WooCommerce |

All of them receive signed confirmations. Only DHRU closes an invoice at the settled partial amount, and SMM panels credit that amount. Refund availability depends on the payment provider. A partial refund from the platform needs a payment received in the order currency; otherwise request it in RENOVAX. Saleor can void an authorization. Other void requests go through RENOVAX.

### Order details button

The checkout can show an **Order details** button so customers can review what they are paying for. These integrations send `order_url` automatically:

| Platform | Page opened |
|---|---|
| Aimeos (Laravel) | Customer's account page |
| Bagisto (Laravel) | Order in the customer's account |
| Blesta | Client's invoice list |
| DHRU Fusion | Invoice |
| Easy Digital Downloads | Order receipt |
| FOSSBilling | Invoice |
| GrandNode | Order in the customer's account (`/orderdetails/{id}`) |
| HikaShop (Joomla) | Order |
| Lunar (Laravel) | The page set in `RENOVAX_ORDER_URL` |
| Magento 2 | Order in the customer's account, or the order lookup form for guests |
| nopCommerce | Order in the customer's account (`/orderdetails/{id}`) |
| Odoo 19 | Order or invoice in the customer portal |
| OpenCart 4 | Read-only order page, signed link without sign-in |
| Paymenter | Invoice |
| PrestaShop | Read-only page with the cart or order, signed link without sign-in |
| Saleor | The `orderUrl` your storefront passes in the `transactionInitialize` `data` |
| Shopify | Order status page |
| Smartstore | Order in the customer's account (`/order/details/{id}`) |
| WHMCS | Invoice |
| WooCommerce | Order in the customer's account, or the order payment page for guests |

BILLmanager, Ecwid, Jumpseller, SMM panels, Tiendanube (Nuvemshop), WebX and Wix do not provide an order page, so no button is shown.

### Buyer data

These integrations send the buyer's data when creating the invoice. RENOVAX Payments compares it with the payer, and a mismatch can hold the payment for review.

| Platform | Name | Email | Billing | Shipping |
|---|---|---|---|---|
| Aimeos (Laravel) / Bagisto (Laravel) / Ecwid / GrandNode / HikaShop (Joomla) / Jumpseller / Lunar (Laravel) / Magento 2 / nopCommerce / OpenCart 4 / PrestaShop / Saleor / Shopify / Smartstore / Tiendanube (Nuvemshop) / Wix / WooCommerce | Yes | Yes | Yes | Yes |
| Blesta / FOSSBilling / Paymenter / WHMCS | Yes | Yes | Yes | No |
| Odoo 19 | Yes | Yes | Yes | With an order or invoice |
| DHRU Fusion | Yes | Yes | With **Send billing address** on | No |
| Easy Digital Downloads | Yes | Yes | If the checkout asks for it | No |
| BILLmanager / SMM panels / WebX | No | Yes | No | No |

Only data the platform provides is sent. An address without street, city, postal code or country is left out, keeping the name and phone. On Saleor, reinstall the app after updating so it receives the addresses. On Shopify, the app needs access to protected customer data.

## Support

- 🌐 [payments.renovax.net](https://payments.renovax.net)
- 🐙 [github.com/frankl1m/renovaxpayments-integrations](https://github.com/frankl1m/renovaxpayments-integrations)

---

# RENOVAX Payments — Integraciones

Código oficial de integración para conectar tu plataforma con **RENOVAX Payments**.

🌐 [payments.renovax.net](https://payments.renovax.net)

## Integraciones disponibles

| Plataforma | Carpeta |
| --- | --- |
| Aimeos (Laravel) | [`aimeos/`](./aimeos/) |
| Bagisto (Laravel) | [`bagisto/`](./bagisto/) |
| BILLmanager | [`billmanager/`](./billmanager/) |
| Blesta | [`blesta/`](./blesta/) |
| DHRU Fusion | [`dhru-fusion/`](./dhru-fusion/) |
| Easy Digital Downloads | [`edd/`](./edd/) |
| Ecwid | [`ecwid/`](./ecwid/) |
| FOSSBilling | [`fossbilling/`](./fossbilling/) |
| GrandNode | [`grandnode/`](./grandnode/) |
| HikaShop (Joomla) | [`hikashop/`](./hikashop/) |
| Jumpseller | [`jumpseller/`](./jumpseller/) |
| Lunar (Laravel) | [`lunar/`](./lunar/) |
| Magento 2 | [`magento2/`](./magento2/) |
| nopCommerce | [`nopcommerce/`](./nopcommerce/) |
| Odoo 19 | [`odoo/`](./odoo/) |
| OpenCart 4 | [`opencart/`](./opencart/) |
| Paymenter | [`paymenter/`](./paymenter/) |
| PrestaShop | [`prestashop/`](./prestashop/) |
| Saleor | [`saleor/`](./saleor/) |
| Shopify | [`shopify/`](./shopify/) |
| Smartstore | [`smartstore/`](./smartstore/) |
| Paneles SMM | [`smm-panel/`](./smm-panel/) |
| Tiendanube (Nuvemshop) | [`tiendanube/`](./tiendanube/) |
| WebX | [`webx/`](./webx/) |
| WHMCS | [`whmcs/`](./whmcs/) |
| Wix | [`wix/`](./wix/) |
| WooCommerce | [`woocommerce/`](./woocommerce/) |

Cada carpeta incluye su propio README con instrucciones de instalación.

### Tratamiento del pago

| Plataforma | Pago parcial | Dónde pedir un reembolso |
|---|---|---|
| Aimeos (Laravel) | Pendiente, con nota de revisión | Aimeos |
| Bagisto (Laravel) | Pendiente, con comentario de revisión | Bagisto |
| BILLmanager | En proceso de pago | RENOVAX |
| Blesta | Revisión manual en RENOVAX | Blesta |
| DHRU Fusion | Acumulación hasta liquidación | RENOVAX |
| Easy Digital Downloads | En proceso, con nota | EDD |
| Ecwid | Pendiente de pago, con nota privada | RENOVAX |
| FOSSBilling | Anotado en Transacciones | RENOVAX |
| GrandNode | Pendiente, con nota | GrandNode |
| HikaShop (Joomla) | Nota en el pedido y correo al comercio | RENOVAX |
| Jumpseller | Pendiente de pago | RENOVAX |
| Lunar (Laravel) | Pedido por revisar, con comentario | Lunar |
| Magento 2 | Retención | Magento |
| nopCommerce | Pendiente, con nota | nopCommerce |
| Odoo 19 | Pendiente, con aviso | Odoo |
| OpenCart 4 | Estado de revisión, con nota | RENOVAX |
| Paymenter | Revisión manual en RENOVAX | Paymenter |
| PrestaShop | Revisión del pedido existente | PrestaShop |
| Saleor | Conciliación manual | Saleor |
| Shopify | Nota en el pedido | RENOVAX |
| Smartstore | Pendiente, con nota | Smartstore |
| Paneles SMM | Sin abonar hasta completarse o cerrarse | RENOVAX |
| Tiendanube (Nuvemshop) | Pendiente | Tiendanube (solo total) |
| WebX | Revisión manual del saldo | RENOVAX |
| WHMCS | Conciliación manual | WHMCS |
| Wix | Pendiente | Wix |
| WooCommerce | Pedido en espera | WooCommerce |

Todas reciben confirmaciones firmadas. Solo DHRU cierra la factura por el importe parcial liquidado, y los paneles SMM abonan ese importe. Los reembolsos dependen del proveedor de pago. Un reembolso parcial desde la plataforma exige que el pago se recibiera en la moneda del pedido; si no, pídelo en RENOVAX. Saleor permite anular autorizaciones. Las demás anulaciones se gestionan desde RENOVAX.

### Botón «Detalles de la orden»

El checkout puede mostrar un botón **Detalles de la orden** para que el cliente revise lo que está pagando. Estas integraciones envían `order_url` automáticamente:

| Plataforma | Página que se abre |
|---|---|
| Aimeos (Laravel) | Página de la cuenta del cliente |
| Bagisto (Laravel) | Pedido en la cuenta del cliente |
| Blesta | Lista de facturas del cliente |
| DHRU Fusion | Factura |
| Easy Digital Downloads | Recibo del pedido |
| FOSSBilling | Factura |
| GrandNode | Pedido en la cuenta del cliente (`/orderdetails/{id}`) |
| HikaShop (Joomla) | Pedido |
| Lunar (Laravel) | La página indicada en `RENOVAX_ORDER_URL` |
| Magento 2 | Pedido en la cuenta del cliente, o formulario de consulta para invitados |
| nopCommerce | Pedido en la cuenta del cliente (`/orderdetails/{id}`) |
| Odoo 19 | Pedido o factura en el portal del cliente |
| OpenCart 4 | Página del pedido de solo lectura, enlace firmado sin iniciar sesión |
| Paymenter | Factura |
| PrestaShop | Página de solo lectura con el carrito o el pedido, enlace firmado sin iniciar sesión |
| Saleor | La `orderUrl` que tu tienda pase en el `data` de `transactionInitialize` |
| Shopify | Página de estado del pedido |
| Smartstore | Pedido en la cuenta del cliente (`/order/details/{id}`) |
| WHMCS | Factura |
| WooCommerce | Pedido en la cuenta del cliente, o página de pago del pedido para invitados |

BILLmanager, Ecwid, Jumpseller, Paneles SMM, Tiendanube (Nuvemshop), WebX y Wix no ofrecen una página del pedido, así que no se muestra el botón.

### Datos del comprador

Estas integraciones envían los datos del comprador al crear la factura. RENOVAX Payments los compara con quien paga y, si no coinciden, puede retener el pago para revisarlo.

| Plataforma | Nombre | Email | Facturación | Envío |
|---|---|---|---|---|
| Aimeos (Laravel) / Bagisto (Laravel) / Ecwid / GrandNode / HikaShop (Joomla) / Jumpseller / Lunar (Laravel) / Magento 2 / nopCommerce / OpenCart 4 / PrestaShop / Saleor / Shopify / Smartstore / Tiendanube (Nuvemshop) / Wix / WooCommerce | Sí | Sí | Sí | Sí |
| Blesta / FOSSBilling / Paymenter / WHMCS | Sí | Sí | Sí | No |
| Odoo 19 | Sí | Sí | Sí | Con pedido o factura |
| DHRU Fusion | Sí | Sí | Con **Send billing address** activado | No |
| Easy Digital Downloads | Sí | Sí | Si el checkout la pide | No |
| BILLmanager / Paneles SMM / WebX | No | Sí | No | No |

Solo se envían los datos que da la plataforma. Una dirección sin calle, ciudad, código postal o país se omite, pero se mantienen el nombre y el teléfono. En Saleor, reinstala la app después de actualizar para que reciba las direcciones. En Shopify, la app necesita acceso a los datos protegidos de clientes.

## Soporte

- 🌐 [payments.renovax.net](https://payments.renovax.net)
- 🐙 [github.com/frankl1m/renovaxpayments-integrations](https://github.com/frankl1m/renovaxpayments-integrations)

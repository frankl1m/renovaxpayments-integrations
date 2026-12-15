# RENOVAX Payments — Integrations

Official integration code to connect your platform with **RENOVAX Payments**.

🌐 [payments.renovax.net](https://payments.renovax.net)

## Available integrations

| Platform | Folder |
| --- | --- |
| BILLmanager | [`billmanager/`](./billmanager/) |
| DHRU Fusion | [`dhru-fusion/`](./dhru-fusion/) |
| Magento 2 | [`magento2/`](./magento2/) |
| PrestaShop | [`prestashop/`](./prestashop/) |
| Saleor | [`saleor/`](./saleor/) |
| Shopify | [`shopify/`](./shopify/) |
| WebX | [`webx/`](./webx/) |
| WHMCS | [`whmcs/`](./whmcs/) |
| Wix | [`wix/`](./wix/) |
| WooCommerce | [`woocommerce/`](./woocommerce/) |

Each folder includes its own README with installation instructions.

### Payment handling

| Platform | Partial payment | Where to request a refund |
|---|---|---|
| WooCommerce | Order on hold | WooCommerce |
| PrestaShop | Review existing order | PrestaShop |
| Magento 2 | Hold | Magento |
| Shopify | Order note | RENOVAX |
| Saleor | Manual reconciliation | Saleor |
| Wix | Pending | Wix |
| WHMCS | Manual reconciliation | WHMCS |
| DHRU Fusion | Accumulate until final settlement | RENOVAX |
| WebX | Manual balance review | RENOVAX |
| BILLmanager | In payment | RENOVAX |

All ten receive signed confirmations. Only DHRU automatically closes an invoice at the settled partial amount. Refund availability depends on the payment provider. Saleor can void an authorization. Other void requests go through RENOVAX.

### Order details button

The checkout can show an **Order details** button so customers can review what they are paying for. These integrations send `order_url` automatically:

| Platform | Page opened |
|---|---|
| WooCommerce | Order in the customer's account, or the order payment page for guests |
| Magento 2 | Order in the customer's account, or the order lookup form for guests |
| Shopify | Order status page |
| PrestaShop | Read-only page with the cart or order, signed link without sign-in |
| WHMCS / DHRU Fusion | Invoice |
| Saleor | The `orderUrl` your storefront passes in the `transactionInitialize` `data` |

Wix, WebX and BILLmanager do not provide an order page, so no button is shown.

### Buyer data

These integrations send the buyer's data when creating the invoice. RENOVAX Payments compares it with the payer, and a mismatch can hold the payment for review.

| Platform | Name | Email | Billing | Shipping |
|---|---|---|---|---|
| WooCommerce / PrestaShop / Magento 2 / Shopify / Saleor / Wix | Yes | Yes | Yes | Yes |
| WHMCS | Yes | Yes | Yes | No |
| DHRU Fusion | Yes | Yes | With **Send billing address** on | No |
| WebX / BILLmanager | No | Yes | No | No |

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
| BILLmanager | [`billmanager/`](./billmanager/) |
| DHRU Fusion | [`dhru-fusion/`](./dhru-fusion/) |
| Magento 2 | [`magento2/`](./magento2/) |
| PrestaShop | [`prestashop/`](./prestashop/) |
| Saleor | [`saleor/`](./saleor/) |
| Shopify | [`shopify/`](./shopify/) |
| WebX | [`webx/`](./webx/) |
| WHMCS | [`whmcs/`](./whmcs/) |
| Wix | [`wix/`](./wix/) |
| WooCommerce | [`woocommerce/`](./woocommerce/) |

Cada carpeta incluye su propio README con instrucciones de instalación.

### Tratamiento del pago

| Plataforma | Pago parcial | Dónde pedir un reembolso |
|---|---|---|
| WooCommerce | Pedido en espera | WooCommerce |
| PrestaShop | Revisión del pedido existente | PrestaShop |
| Magento 2 | Retención | Magento |
| Shopify | Nota en el pedido | RENOVAX |
| Saleor | Conciliación manual | Saleor |
| Wix | Pendiente | Wix |
| WHMCS | Conciliación manual | WHMCS |
| DHRU Fusion | Acumulación hasta liquidación | RENOVAX |
| WebX | Revisión manual del saldo | RENOVAX |
| BILLmanager | En proceso de pago | RENOVAX |

Las diez integraciones reciben confirmaciones firmadas. Solo DHRU cierra automáticamente la factura por el importe parcial liquidado. Los reembolsos dependen del proveedor de pago. Saleor permite anular autorizaciones. Las demás anulaciones se gestionan desde RENOVAX.

### Botón «Detalles de la orden»

El checkout puede mostrar un botón **Detalles de la orden** para que el cliente revise lo que está pagando. Estas integraciones envían `order_url` automáticamente:

| Plataforma | Página que se abre |
|---|---|
| WooCommerce | Pedido en la cuenta del cliente, o página de pago del pedido para invitados |
| Magento 2 | Pedido en la cuenta del cliente, o formulario de consulta para invitados |
| Shopify | Página de estado del pedido |
| PrestaShop | Página de solo lectura con el carrito o el pedido, enlace firmado sin iniciar sesión |
| WHMCS / DHRU Fusion | Factura |
| Saleor | La `orderUrl` que tu tienda pase en el `data` de `transactionInitialize` |

Wix, WebX y BILLmanager no ofrecen una página del pedido, así que no se muestra el botón.

### Datos del comprador

Estas integraciones envían los datos del comprador al crear la factura. RENOVAX Payments los compara con quien paga y, si no coinciden, puede retener el pago para revisarlo.

| Plataforma | Nombre | Email | Facturación | Envío |
|---|---|---|---|---|
| WooCommerce / PrestaShop / Magento 2 / Shopify / Saleor / Wix | Sí | Sí | Sí | Sí |
| WHMCS | Sí | Sí | Sí | No |
| DHRU Fusion | Sí | Sí | Con **Send billing address** activado | No |
| WebX / BILLmanager | No | Sí | No | No |

Solo se envían los datos que da la plataforma. Una dirección sin calle, ciudad, código postal o país se omite, pero se mantienen el nombre y el teléfono. En Saleor, reinstala la app después de actualizar para que reciba las direcciones. En Shopify, la app necesita acceso a los datos protegidos de clientes.

## Soporte

- 🌐 [payments.renovax.net](https://payments.renovax.net)
- 🐙 [github.com/frankl1m/renovaxpayments-integrations](https://github.com/frankl1m/renovaxpayments-integrations)

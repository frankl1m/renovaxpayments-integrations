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

## Soporte

- 🌐 [payments.renovax.net](https://payments.renovax.net)
- 🐙 [github.com/frankl1m/renovaxpayments-integrations](https://github.com/frankl1m/renovaxpayments-integrations)

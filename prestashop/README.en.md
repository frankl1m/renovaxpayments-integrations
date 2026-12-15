# RENOVAX Payments — PrestaShop

[Español](./README.md)

Payment module for **PrestaShop 1.7.7+, 8.x and 9.x**: crypto, card, PayPal and more on a single checkout page.

## Download and install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and unzip it.
2. Open `prestashop/` and compress the `renovaxpayments` folder into `renovaxpayments.zip`. The ZIP must contain the folder, not just its files.
3. In your shop, open **Modules → Module Manager → Upload a module** and choose `renovaxpayments.zip`.
4. Click **Configure** and paste the **Bearer Token** and **Webhook Secret** of your merchant at [payments.renovax.net](https://payments.renovax.net).
5. Copy the **Webhook URL** shown on that screen into the merchant's `webhook_url` field. It must be `https://`.

Do not upload the repository ZIP itself: it contains every integration and PrestaShop will reject it.
Use a different merchant for each shop.

## Buyer data

The name, email, invoice address and delivery address are sent when creating the invoice. RENOVAX Payments compares them
with the payer: if they do not match, the payment may be held for review. Mention it in your shop's privacy policy.

## Full guide

Webhook and firewall, refunds, order details and troubleshooting: [module guide](./renovaxpayments/README.en.md).

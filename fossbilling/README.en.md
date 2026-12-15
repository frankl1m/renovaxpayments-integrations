# RENOVAX Payments — FOSSBilling

[Español](./README.md)

Payment adapter for **FOSSBilling 0.8.x**: crypto, cards, PayPal and more in a single checkout.
Later versions change how adapters work: do not upgrade FOSSBilling before checking that a compatible version exists.

## Install

1. Download the [repository ZIP](https://github.com/frankl1m/renovaxpayments-integrations/archive/refs/heads/main.zip) and extract it.
2. Upload the `fossbilling/RenovaxPayments` folder to `library/Payment/Adapter/` in your FOSSBilling.
3. In **System → Payment gateways → New payment gateway**, install **RenovaxPayments**.
4. Edit it, enable it and paste the **Bearer Token** and **Webhook Secret** of your merchant in [payments.renovax.net](https://payments.renovax.net).
5. Copy the **IPN Callback URL** of that screen (`https://YOUR-DOMAIN/ipn.php?gateway_id=N`) to the `webhook_url` field of the merchant.

The webhook address must be `https://`. Each merchant has only one: use a different merchant for each installation.

## How it works

| Case | What happens in FOSSBilling |
| --- | --- |
| Paid in full or overpaid | The amount charged goes to the client's balance, which pays the invoice |
| Partial payment | Only noted in **Transactions**: review it in RENOVAX Payments |
| The payment expired or the amount changed | A new payment is created when the client pays again |
| Another currency | The transaction is left in error, for manual review |

**Refunds**: in the RENOVAX Payments dashboard. FOSSBilling does not send them to gateways.

The **Order details** button opens the invoice. It asks the client to sign in, unless you allow opening invoices by link.

The buyer's data (name, email and billing address) is sent when the payment is created. RENOVAX Payments compares it
with the payer: a mismatch can hold the payment for review. Mention it in your privacy policy.

## If a payment is not credited

With PHP-FPM, FOSSBilling answers `200` **before** it processes the webhook. If that fails, RENOVAX Payments considers it delivered
and does not repeat it. The transaction is left in **error**: open **Invoices → Transactions**, fix the cause and click **Process**.
Repeating it is safe: the same payment is never credited twice. With Apache (`mod_php`) the answer is `503` and RENOVAX Payments
repeats it for about 3 days.

## Support

[payments.renovax.net/support](https://payments.renovax.net/support)

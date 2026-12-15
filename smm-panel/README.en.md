# RENOVAX Payments — SMM panels

Top-up page for SMM panels built with PHP and MySQL. The customer enters a username and an amount, pays on RENOVAX Payments (crypto, card, PIX, PayPal and more), and the balance is added automatically.

Every SMM panel names its customer table differently, so the kit does not change the panel: it only needs to know which table and column hold the balance.

> It only works if you can access the panel's files and database. It cannot be installed on a rented panel without that access.

## Requirements

- PHP 7.4 or later with `pdo_mysql` and `curl`.
- MySQL 5.7+ or MariaDB 10.3+. The customer table must be InnoDB.
- HTTPS.

## Installation

1. Back up the database.
2. Upload the `renovax/` folder to the panel's public root.
3. Import `renovax/renovax.sql` into the panel database.
4. Copy `renovax/config.example.php` to `renovax/config.php` and fill it in:
   - `db`: the same connection details the panel uses.
   - `users`: customer table and columns. Look them up in phpMyAdmin.
   - `renovax`: the Bearer Token and Webhook Secret, from **Merchants → Edit** in [RENOVAX Payments](https://payments.renovax.net).
   - `currency`: the currency of the panel balance.
   - `public_url`: the address of this folder.
   - `language`: `en`.
5. In RENOVAX Payments set the webhook to `https://your-panel.com/renovax/webhook.php`.
6. Add a link to `https://your-panel.com/renovax/` in the panel menu. `?user=NAME` fills in the username.
7. Make a small top-up and check the balance.

nginx ignores `.htaccess`. Block the internal files:

```nginx
location ~ ^/renovax/(lib/|config|bootstrap|.*\.sql$) { deny all; }
```

## What each payment does

| Event | Result |
| --- | --- |
| Paid | Adds the requested amount to the balance |
| Overpaid | Adds the requested amount; review the difference by hand |
| Partial | Adds nothing until it is completed or you settle it |
| Partial settled by you | Adds what was received, minus the fee |
| Expired or failed | Adds nothing |
| Refunded | Recorded, but **the balance is not reduced**: do it in the panel |

Every top-up is stored in `renovax_topups`. A repeated notification is never added twice.

## If the balance is not updated

Check the PHP error log (lines starting with `[renovax]`) and the webhook history in RENOVAX Payments:

| Response | Cause |
| --- | --- |
| 401 | The Webhook Secret does not match |
| 503 `temporary_error` | Wrong connection details, table or columns, or the customer no longer exists |
| 503 `unknown_invoice` | The top-up is missing from `renovax_topups` |

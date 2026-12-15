<?php

return [
    // RENOVAX Payments > Merchants > Edit > API Tokens, and the Webhook Secret of the same page.
    'token'          => env('RENOVAX_TOKEN'),
    'webhook_secret' => env('RENOVAX_WEBHOOK_SECRET'),
    'api_base'       => env('RENOVAX_API_BASE', 'https://payments.renovax.net'),

    // Minutes to pay, from 1 to 1440.
    'ttl' => env('RENOVAX_TTL', 15),

    // Pages of your store, as a path or a full URL. {order} in order_url is replaced with the order id.
    'success_url' => env('RENOVAX_SUCCESS_URL', '/'),
    'cancel_url'  => env('RENOVAX_CANCEL_URL', '/'),
    'order_url'   => env('RENOVAX_ORDER_URL'),

    // Statuses of config/lunar/orders.php. The second one is added by this package.
    'paid_status'   => env('RENOVAX_PAID_STATUS', 'payment-received'),
    'review_status' => env('RENOVAX_REVIEW_STATUS', 'payment-review'),
];

<?php

return [
    'info'                => 'Crypto, cards, PayPal, PIX and more. The customer pays on the RENOVAX Payments page.',
    'active'              => 'Status',
    'title'               => 'Title',
    'description'         => 'Description',
    'api_base'            => 'API URL',
    'token'               => 'Bearer Token',
    'token-info'          => 'RENOVAX Payments → Merchants → Edit → API Tokens.',
    'webhook_secret'      => 'Webhook Secret',
    'webhook-secret-info' => 'On the same page. There, set the webhook URL to https://YOUR-STORE/renovax/webhook',
    'ttl'                 => 'Minutes to pay',
    'auto_refund'         => 'Return the money when a refund is created',
    'auto_refund-info'    => 'Turn it off only to record a refund already made in RENOVAX Payments.',
    'sort'                => 'Sort order',

    'error'           => 'The payment could not be started. Please try again or choose another method.',
    'paid'            => 'RENOVAX Payments: paid. Received :received (invoice :invoice, transaction :tx).',
    'overpaid'        => 'RENOVAX Payments: paid, with MORE money than requested. Received :received (invoice :invoice, transaction :tx).',
    'review'          => 'RENOVAX Payments: REVIEW BEFORE SHIPPING. Received :received, which does not cover this order (invoice :invoice).',
    'not-payable'     => 'RENOVAX Payments: REVIEW. Received :received for an order that was no longer waiting for payment (invoice :invoice). Ship it or refund it in the RENOVAX Payments panel.',
    'second'          => 'RENOVAX Payments: SECOND payment of this order. Received :received (invoice :invoice). Refund it in the RENOVAX Payments panel if it is not due.',
    'refunded'        => 'RENOVAX Payments: :amount refunded (invoice :invoice).',
    'refund-failed'   => 'The refund was NOT made: :error',
    'refund-currency' => 'the customer paid in :received, not in :currency, so only the full amount can be refunded here. Make the partial refund in the RENOVAX Payments panel, turn off automatic refunds and record it again.',
];

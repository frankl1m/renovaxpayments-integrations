<?php

return [
    'review-status'   => 'Payment to review',
    'error'           => 'The payment could not be started. Please try again or choose another method.',
    'not-paid'        => 'The payment has not been confirmed yet.',
    'paid'            => 'RENOVAX Payments: paid. Received :received (invoice :invoice, transaction :tx).',
    'overpaid'        => 'RENOVAX Payments: paid, with MORE money than the order. Received :received (invoice :invoice, transaction :tx).',
    'review'          => 'RENOVAX Payments: REVIEW BEFORE SHIPPING. Received :received, which does not cover this order (invoice :invoice).',
    'not-payable'     => 'RENOVAX Payments: REVIEW. Received :received for an order that was no longer waiting for a payment (invoice :invoice). Ship it or refund it in the RENOVAX Payments panel.',
    'second'          => 'RENOVAX Payments: SECOND payment of this order. Received :received (invoice :invoice). Refund it in the RENOVAX Payments panel if it is not due.',
    'refund-failed'   => 'The refund was NOT made: :error',
    'refund-currency' => 'The refund was NOT made: the customer paid in :received, not in :currency, so only the full amount can be refunded here. Make the partial refund in the RENOVAX Payments panel.',
];

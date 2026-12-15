<?php
$lang['Renovaxpayments.name'] = 'RENOVAX Payments';
$lang['Renovaxpayments.description'] = 'Crypto, cards, PayPal and more in a single checkout.';
$lang['Renovaxpayments.pay'] = 'Pay with RENOVAX Payments';

$lang['Renovaxpayments.meta.api_base_url'] = 'API Base URL';
$lang['Renovaxpayments.meta.bearer_token'] = 'Bearer Token';
$lang['Renovaxpayments.meta.webhook_secret'] = 'Webhook Secret';
$lang['Renovaxpayments.webhook'] = 'Webhook';
$lang['Renovaxpayments.webhook_note'] = 'Copy this address to the webhook URL of your merchant in RENOVAX Payments.';

$lang['Renovaxpayments.!error.bearer_token.empty'] = 'Enter the Bearer Token.';
$lang['Renovaxpayments.!error.webhook_secret.empty'] = 'Enter the Webhook Secret.';
$lang['Renovaxpayments.!error.api'] = 'RENOVAX Payments is not available right now. Please try again later.';
$lang['Renovaxpayments.!error.refund.currency'] = 'The payment was received in another currency (%1$s): refund the full amount here, or do the partial refund in the RENOVAX Payments dashboard.';
$lang['Renovaxpayments.!error.webhook.signature'] = 'The webhook signature is not valid.';
$lang['Renovaxpayments.!error.webhook.ignored'] = 'Nothing to record for this event.';
$lang['Renovaxpayments.!error.webhook.mismatch'] = 'The payment does not match the client or currency of the invoice. Review it by hand.';
$lang['Renovaxpayments.!error.webhook.lock'] = 'The payment could not be processed now. It will be retried.';

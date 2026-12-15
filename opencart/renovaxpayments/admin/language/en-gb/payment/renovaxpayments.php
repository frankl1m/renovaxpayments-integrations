<?php
// Heading
$_['heading_title']       = 'RENOVAX Payments';

// Text
$_['text_extension']      = 'Extensions';
$_['text_success']        = 'Success: You have modified the RENOVAX Payments settings!';
$_['text_edit']           = 'Edit RENOVAX Payments';

// Entry
$_['entry_token']         = 'Bearer Token';
$_['entry_secret']        = 'Webhook Secret';
$_['entry_webhook']       = 'Webhook URL';
$_['entry_api_base']      = 'API Base URL';
$_['entry_ttl']           = 'Invoice expiry (minutes)';
$_['entry_order_status']  = 'Paid order status';
$_['entry_review_status'] = 'Manual review order status';
$_['entry_geo_zone']      = 'Geo Zone';
$_['entry_status']        = 'Status';
$_['entry_sort_order']    = 'Sort Order';

// Help
$_['help_credentials']    = 'In RENOVAX Payments: Merchants → (your merchant) → Edit → API Tokens.';
$_['help_webhook']        = 'Copy this URL to the webhook URL of your merchant in RENOVAX Payments. Without it, no order is marked as paid.';
$_['help_review_status']  = 'For partial payments and payments that do not match the order total.';

// Error
$_['error_permission']    = 'Warning: You do not have permission to modify RENOVAX Payments!';
$_['error_api_base']      = 'Enter a URL that starts with https://';
$_['error_token']         = 'Bearer Token required!';
$_['error_secret']        = 'Webhook Secret required!';
$_['error_review_status'] = 'It must be different from the paid order status!';

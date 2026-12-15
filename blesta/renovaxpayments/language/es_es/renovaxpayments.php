<?php
$lang['Renovaxpayments.name'] = 'RENOVAX Payments';
$lang['Renovaxpayments.description'] = 'Cripto, tarjeta, PayPal y más en una sola página de pago.';
$lang['Renovaxpayments.pay'] = 'Pagar con RENOVAX Payments';

$lang['Renovaxpayments.meta.api_base_url'] = 'URL base de la API';
$lang['Renovaxpayments.meta.bearer_token'] = 'Bearer Token';
$lang['Renovaxpayments.meta.webhook_secret'] = 'Webhook Secret';
$lang['Renovaxpayments.webhook'] = 'Webhook';
$lang['Renovaxpayments.webhook_note'] = 'Copia esta dirección en la URL de webhook de tu merchant en RENOVAX Payments.';

$lang['Renovaxpayments.!error.bearer_token.empty'] = 'Escribe el Bearer Token.';
$lang['Renovaxpayments.!error.webhook_secret.empty'] = 'Escribe el Webhook Secret.';
$lang['Renovaxpayments.!error.api'] = 'RENOVAX Payments no está disponible ahora. Inténtalo de nuevo más tarde.';
$lang['Renovaxpayments.!error.refund.currency'] = 'El pago se recibió en otra moneda (%1$s): reembolsa aquí el importe completo o haz el reembolso parcial en el panel de RENOVAX Payments.';
$lang['Renovaxpayments.!error.webhook.signature'] = 'La firma del webhook no es válida.';
$lang['Renovaxpayments.!error.webhook.ignored'] = 'Este evento no registra nada.';
$lang['Renovaxpayments.!error.webhook.mismatch'] = 'El pago no coincide con el cliente o la moneda de la factura. Revísalo a mano.';
$lang['Renovaxpayments.!error.webhook.lock'] = 'El pago no se pudo procesar ahora. Se volverá a intentar.';

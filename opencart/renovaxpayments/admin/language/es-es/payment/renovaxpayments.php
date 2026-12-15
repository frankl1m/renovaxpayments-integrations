<?php
// Heading
$_['heading_title']       = 'RENOVAX Payments';

// Text
$_['text_extension']      = 'Extensiones';
$_['text_success']        = 'La configuración de RENOVAX Payments se ha guardado.';
$_['text_edit']           = 'Editar RENOVAX Payments';

// Entry
$_['entry_token']         = 'Bearer Token';
$_['entry_secret']        = 'Webhook Secret';
$_['entry_webhook']       = 'URL del webhook';
$_['entry_api_base']      = 'URL base de la API';
$_['entry_ttl']           = 'Caducidad de la factura (minutos)';
$_['entry_order_status']  = 'Estado del pedido pagado';
$_['entry_review_status'] = 'Estado del pedido para revisión manual';
$_['entry_geo_zone']      = 'Zona geográfica';
$_['entry_status']        = 'Estado';
$_['entry_sort_order']    = 'Orden';

// Help
$_['help_credentials']    = 'En RENOVAX Payments: Merchants → (tu merchant) → Edit → API Tokens.';
$_['help_webhook']        = 'Copia esta URL en la URL del webhook de tu merchant en RENOVAX Payments. Sin ella, ningún pedido se marca como pagado.';
$_['help_review_status']  = 'Para pagos parciales y pagos que no coinciden con el total del pedido.';

// Error
$_['error_permission']    = 'No tienes permiso para modificar RENOVAX Payments.';
$_['error_api_base']      = 'Escribe una URL que empiece por https://';
$_['error_token']         = 'El Bearer Token es obligatorio.';
$_['error_secret']        = 'El Webhook Secret es obligatorio.';
$_['error_review_status'] = 'Debe ser distinto del estado del pedido pagado.';

<?php

return [
    'info'                => 'Cripto, tarjetas, PayPal, PIX y más. El cliente paga en la página de RENOVAX Payments.',
    'active'              => 'Estado',
    'title'               => 'Título',
    'description'         => 'Descripción',
    'api_base'            => 'URL de la API',
    'token'               => 'Bearer Token',
    'token-info'          => 'RENOVAX Payments → Comercios → Editar → API Tokens.',
    'webhook_secret'      => 'Webhook Secret',
    'webhook-secret-info' => 'En la misma página. Pon allí como webhook https://TU-TIENDA/renovax/webhook',
    'ttl'                 => 'Minutos para pagar',
    'auto_refund'         => 'Devolver el dinero al crear un reembolso',
    'auto_refund-info'    => 'Desactívalo solo para anotar un reembolso ya hecho en RENOVAX Payments.',
    'sort'                => 'Orden',

    'error'           => 'No se pudo iniciar el pago. Inténtalo de nuevo o elige otro método.',
    'paid'            => 'RENOVAX Payments: pagado. Recibido :received (factura :invoice, transacción :tx).',
    'overpaid'        => 'RENOVAX Payments: pagado, con MÁS dinero del pedido. Recibido :received (factura :invoice, transacción :tx).',
    'review'          => 'RENOVAX Payments: REVISAR ANTES DE ENVIAR. Recibido :received, que no cubre este pedido (factura :invoice).',
    'not-payable'     => 'RENOVAX Payments: REVISAR. Recibido :received para un pedido que ya no esperaba un pago (factura :invoice). Envíalo o reembólsalo en el panel de RENOVAX Payments.',
    'second'          => 'RENOVAX Payments: SEGUNDO pago de este pedido. Recibido :received (factura :invoice). Reembólsalo en el panel de RENOVAX Payments si no corresponde.',
    'refunded'        => 'RENOVAX Payments: :amount reembolsados (factura :invoice).',
    'refund-failed'   => 'El reembolso NO se ha hecho: :error',
    'refund-currency' => 'el cliente pagó en :received, no en :currency, así que desde aquí solo se puede devolver el importe completo. Haz el reembolso parcial en el panel de RENOVAX Payments, desactiva el reembolso automático y vuelve a anotarlo.',
];

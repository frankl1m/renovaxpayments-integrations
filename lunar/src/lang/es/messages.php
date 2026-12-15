<?php

return [
    'review-status'   => 'Pago por revisar',
    'error'           => 'No se pudo iniciar el pago. Inténtalo de nuevo o elige otro método.',
    'not-paid'        => 'El pago aún no se ha confirmado.',
    'paid'            => 'RENOVAX Payments: pagado. Recibido :received (factura :invoice, transacción :tx).',
    'overpaid'        => 'RENOVAX Payments: pagado, con MÁS dinero del pedido. Recibido :received (factura :invoice, transacción :tx).',
    'review'          => 'RENOVAX Payments: REVISAR ANTES DE ENVIAR. Recibido :received, que no cubre este pedido (factura :invoice).',
    'not-payable'     => 'RENOVAX Payments: REVISAR. Recibido :received para un pedido que ya no esperaba un pago (factura :invoice). Envíalo o reembólsalo en el panel de RENOVAX Payments.',
    'second'          => 'RENOVAX Payments: SEGUNDO pago de este pedido. Recibido :received (factura :invoice). Reembólsalo en el panel de RENOVAX Payments si no corresponde.',
    'refund-failed'   => 'El reembolso NO se ha hecho: :error',
    'refund-currency' => 'El reembolso NO se ha hecho: el cliente pagó en :received, no en :currency, así que desde aquí solo se puede devolver el importe completo. Haz el reembolso parcial en el panel de RENOVAX Payments.',
];

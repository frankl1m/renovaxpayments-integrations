<?php
/** Signed webhook: POST /wp-json/renovax-edd/v1/webhook */

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', function () {
    register_rest_route('renovax-edd/v1', '/webhook', array(
        'methods'             => 'POST',
        'callback'            => 'renovaxpayments_edd_webhook',
        'permission_callback' => '__return_true', // the signature is the permission
    ));
});

function renovaxpayments_edd_webhook(WP_REST_Request $request)
{
    $event = RenovaxPaymentsClient::verifyWebhook(
        $request->get_body(),
        $request->get_header('x_renovax_signature'),
        edd_get_option('renovaxpayments_secret')
    );
    if ($event === null) {
        return new WP_REST_Response(array('error' => 'invalid_signature'), 401);
    }

    $order_id = (int) ($event['metadata']['edd_order_id'] ?? 0);
    if (!$order_id) {
        return new WP_REST_Response(array('ignored' => 'not an EDD invoice'), 200);
    }

    global $wpdb;
    $lock = 'rnx_edd_' . md5(DB_NAME . $wpdb->prefix . $order_id);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
        return new WP_REST_Response(array('error' => 'order_busy'), 503);
    }
    try {
        $seen = 'renovax_edd_' . md5((string) $request->get_header('x_renovax_event_id'));
        if ($request->get_header('x_renovax_event_id') && get_transient($seen)) {
            return new WP_REST_Response(array('duplicate' => true), 200);
        }
        $order = edd_get_order($order_id);
        $key   = (string) ($event['metadata']['edd_payment_key'] ?? '');
        if (!$order || $key === '' || !hash_equals((string) $order->payment_key, $key)) {
            return new WP_REST_Response(array('error' => 'order_not_found'), 503);
        }
        if (!renovaxpayments_edd_apply($order, $event)) {
            return new WP_REST_Response(array('error' => 'order_not_updated'), 503); // it will be sent again
        }
        set_transient($seen, 1, WEEK_IN_SECONDS);
        return new WP_REST_Response(array('ok' => true), 200);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

/** @return bool false if the order could not be updated */
function renovaxpayments_edd_apply($order, array $event)
{
    $type    = (string) ($event['event_type'] ?? '');
    $invoice = (string) ($event['invoice_id'] ?? '');
    $current = (string) edd_get_order_meta($order->id, '_renovax_invoice_id', true);
    $partial = in_array($type, array('invoice.partial', 'invoice.partial_settled'), true);

    if ($type === 'invoice.expired') {
        // Not an older invoice, nor an order that received money or uses another gateway.
        if ($order->status === 'pending' && $order->gateway === 'renovaxpayments' && $invoice === $current) {
            edd_update_order_status($order->id, 'abandoned');
        }
        return true;
    }
    if (!$partial && !in_array($type, array('invoice.paid', 'invoice.overpaid'), true)) {
        return true;
    }

    $received = isset($event['amount_received_fiat'])
        ? $event['amount_received_fiat'] . ' ' . ($event['invoice_currency'] ?? '')
        : ($event['amount_received'] ?? '?') . ' ' . ($event['currency'] ?? '');

    if (in_array($order->status, edd_get_gross_order_statuses(), true)) {
        if ($invoice !== $current || $order->gateway !== 'renovaxpayments') {
            renovaxpayments_edd_note($order->id, "received another payment for this order ($received, invoice $invoice). Refund it from the RENOVAX Payments panel if it is not due.");
        }
        return true;
    }

    // After an expired invoice the order gets a new one, but the old one can still be paid: keep the one with the money.
    edd_update_order_meta($order->id, '_renovax_invoice_id', $invoice);
    edd_update_order_meta($order->id, '_renovax_received_currency', (string) ($event['currency'] ?? ''));
    if ($order->gateway !== 'renovaxpayments') {
        edd_update_order($order->id, array('gateway' => 'renovaxpayments'));
    }

    // The order may have changed after the invoice was created.
    if ($partial || !RenovaxPaymentsClient::isPaid($event) || !RenovaxPaymentsClient::covers($event, $order->total, $order->currency)) {
        if ($order->status !== 'processing') {
            edd_update_order_status($order->id, 'processing');
        }
        renovaxpayments_edd_note($order->id, "received $received, which does not cover the order (invoice $invoice). Manual review required.");
        return true;
    }

    edd_set_payment_transaction_id($order->id, $invoice);
    edd_update_order_status($order->id, 'complete');
    if (edd_get_order($order->id)->status !== 'complete') {
        return false;
    }
    renovaxpayments_edd_note($order->id, ($type === 'invoice.overpaid' ? 'OVERPAID: ' : 'paid: ') . $received
        . ", invoice $invoice" . (empty($event['tx_hash']) ? '' : ', transaction ' . $event['tx_hash']) . '.');

    return true;
}

function renovaxpayments_edd_note($order_id, $text)
{
    edd_add_note(array(
        'object_id'   => $order_id,
        'object_type' => 'order',
        'user_id'     => is_admin() ? get_current_user_id() : 0,
        'content'     => sanitize_text_field('RENOVAX Payments ' . $text),
    ));
}

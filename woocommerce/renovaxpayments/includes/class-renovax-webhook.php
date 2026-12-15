<?php
/**
 * RENOVAX Payments — Incoming webhook receiver.
 *
 * Endpoint: POST {site}/wp-json/renovax/v1/webhook
 * Header:   X-Renovax-Signature: sha256=<hmac_sha256(body, webhook_secret)>
 *           X-Renovax-Event-Id:  <uuid>            (idempotency key)
 *           X-Renovax-Event-Type: invoice.paid|invoice.overpaid|invoice.partial|invoice.expired
 */

if (!defined('ABSPATH')) {
    exit;
}

class Renovax_Webhook
{
    public static function register()
    {
        add_action('rest_api_init', [__CLASS__, 'register_route']);
    }

    public static function register_route()
    {
        register_rest_route('renovax/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function handle(WP_REST_Request $request)
    {
        $gateway = self::get_gateway();
        // A disabled gateway still gets the payments of the invoices it created before.
        if (!$gateway) {
            return new WP_REST_Response(['ok' => false, 'error' => 'gateway_disabled'], 503);
        }

        $secret = trim((string) $gateway->webhook_secret);
        if ($secret === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'webhook_secret_not_configured'], 500);
        }

        $body = $request->get_body();
        if ($body === '' || $body === null) {
            return new WP_REST_Response(['ok' => false, 'error' => 'empty_body'], 400);
        }

        $signature_header = (string) $request->get_header('x_renovax_signature');
        $provided_sig     = str_replace('sha256=', '', $signature_header);
        $expected_sig     = hash_hmac('sha256', $body, $secret);

        if ($provided_sig === '' || !hash_equals($expected_sig, $provided_sig)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid_signature'], 401);
        }

        $event = json_decode($body, true);
        if (!is_array($event)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid_json'], 400);
        }

        $event_id   = (string) $request->get_header('x_renovax_event_id');
        $event_type = (string) ($request->get_header('x_renovax_event_type') ?: ($event['event_type'] ?? ''));
        $invoice_id = (string) ($event['invoice_id'] ?? '');
        $status     = (string) ($event['status'] ?? '');

        global $wpdb;
        // One lock per order, which can have more than one invoice.
        $lock = 'rnx_wc_' . md5($event['metadata']['wc_order_id'] ?? $invoice_id);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return new WP_REST_Response(['error' => 'invoice_busy'], 503);
        }
        try {
            return self::apply_event($event, $event_id, $event_type, $invoice_id, $status, $gateway);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function apply_event($event, $event_id, $event_type, $invoice_id, $status, $gateway)
    {
        if ($event_id !== '') {
            $idem_key = 'renovax_evt_' . md5($event_id);
            if (get_transient($idem_key)) {
                return new WP_REST_Response(['ok' => true, 'duplicate' => true], 200);
            }
        }

        $logger = $gateway->debug_log ? wc_get_logger() : null;
        if ($logger) {
            $logger->info('[renovax] webhook ' . $event_type . ' invoice=' . $invoice_id . ' status=' . $status, ['source' => 'renovaxpayments']);
        }

        $order = self::find_order($event, $invoice_id);
        if (!$order) {
            if ($logger) {
                $logger->warning('[renovax] order not found for invoice ' . $invoice_id, ['source' => 'renovaxpayments']);
            }
            return new WP_REST_Response(['ok' => false, 'error' => 'order_not_found'], 503);
        }

        // After an expired invoice the order gets a new one; the old one can still be paid.
        $stored_invoice = (string) $order->get_meta('_renovax_invoice_id');
        $is_current     = $stored_invoice === '' || $stored_invoice === $invoice_id;

        switch ($event_type) {
            case 'invoice.paid':
            case 'invoice.overpaid':
                if (!self::mark_paid($order, $event, $event_type === 'invoice.overpaid', $is_current)) {
                    return new WP_REST_Response(['ok' => false, 'error' => 'payment_not_completed'], 503);
                }
                break;
            case 'invoice.partial':
            case 'invoice.partial_settled':
                if (self::is_settled($order)) break;
                self::mark_partial($order, $event);
                break;
            case 'invoice.expired':
                if ($is_current) self::mark_expired($order);
                break;
            default:
                return new WP_REST_Response(['ok' => true, 'ignored' => true, 'event' => $event_type], 200);
        }

        if ($event_id !== '') {
            set_transient($idem_key, 1, WEEK_IN_SECONDS);
        }
        return new WP_REST_Response(['ok' => true, 'event' => $event_type, 'order_id' => $order->get_id()], 200);
    }

    private static function get_gateway()
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways['renovaxpayments']) ? $gateways['renovaxpayments'] : null;
    }

    private static function find_order(array $event, $invoice_id)
    {
        $order = wc_get_order((int) ($event['metadata']['wc_order_id'] ?? 0));
        $key   = (string) ($event['metadata']['wc_order_key'] ?? '');
        if ($order instanceof WC_Order && $key !== '' && hash_equals($order->get_order_key(), $key)) {
            return $order;
        }

        if ($invoice_id !== '') {
            $orders = wc_get_orders([
                'limit'      => 1,
                'meta_key'   => '_renovax_invoice_id',
                'meta_value' => $invoice_id,
            ]);
            if (!empty($orders)) {
                return $orders[0];
            }
        }

        return null;
    }

    private static function is_settled(WC_Order $order)
    {
        return $order->is_paid() || $order->has_status('refunded');
    }

    /** Refunds need the invoice that received the money and its currency. */
    private static function store_receipt(WC_Order $order, array $event)
    {
        $order->update_meta_data('_renovax_invoice_id', (string) ($event['invoice_id'] ?? ''));
        $order->update_meta_data('_renovax_received_currency', (string) ($event['currency'] ?? ''));
        $order->set_payment_method(self::get_gateway());
    }

    /** @return bool false if WooCommerce could not complete the payment and the event must be sent again */
    private static function mark_paid(WC_Order $order, array $event, $overpaid, $is_current)
    {
        if (self::is_settled($order)) {
            $order->add_order_note($is_current && $order->get_payment_method() === 'renovaxpayments'
                ? __('RENOVAX Payments webhook received but order is already paid — no action.', 'renovaxpayments')
                : sprintf(
                    /* translators: %s: RENOVAX Payments invoice UUID */
                    __('RENOVAX Payments received a second payment for this order (invoice %s). Refund it from the RENOVAX Payments panel if it is not due.', 'renovaxpayments'),
                    $event['invoice_id'] ?? ''
                ));
            return true;
        }

        // The order may have changed after the invoice was created.
        $covers = ($event['status'] ?? '') === 'confirmed'
            && strtoupper((string) ($event['invoice_currency'] ?? '')) === strtoupper($order->get_currency())
            && (float) ($event['invoice_amount'] ?? 0) > (float) $order->get_total() - 0.005;
        if (!$covers) {
            self::store_receipt($order, $event);
            $order->update_status('on-hold', sprintf(
                /* translators: 1: invoice amount, 2: invoice currency, 3: invoice status */
                __('RENOVAX Payments: the invoice paid (%1$s %2$s, status %3$s) does not cover this order. Manual review required.', 'renovaxpayments'),
                $event['invoice_amount'] ?? '?',
                $event['invoice_currency'] ?? '?',
                $event['status'] ?? '?'
            ));
            return true;
        }

        self::store_receipt($order, $event);
        $tx_hash      = (string) ($event['tx_hash'] ?? '');
        $gross        = (string) ($event['amount_received_fiat'] ?? $event['amount_received'] ?? '');
        $net          = (string) ($event['amount_net_fiat'] ?? $event['amount_net'] ?? '');
        $fee          = (string) ($event['fee'] ?? '');
        $currency     = (string) ($event['invoice_currency'] ?? $order->get_currency());

        if ($tx_hash !== '') {
            $order->update_meta_data('_renovax_tx_hash', $tx_hash);
        }
        if ($net !== '') {
            $order->update_meta_data('_renovax_amount_net_fiat', $net);
        }
        if ($fee !== '') {
            $order->update_meta_data('_renovax_fee_fiat', $fee);
        }

        $note = $overpaid
            /* translators: 1: gross amount, 2: currency, 3: net amount, 4: fee */
            ? sprintf(__('RENOVAX Payments OVERPAID: gross %1$s %2$s, net %3$s, fee %4$s.', 'renovaxpayments'), $gross, $currency, $net, $fee)
            /* translators: 1: gross amount, 2: currency, 3: net amount, 4: fee */
            : sprintf(__('RENOVAX Payments paid: gross %1$s %2$s, net %3$s, fee %4$s.', 'renovaxpayments'), $gross, $currency, $net, $fee);

        if (!$order->payment_complete($tx_hash)) {
            return false;
        }
        $order->add_order_note($note);
        return true;
    }

    private static function mark_partial(WC_Order $order, array $event)
    {
        // amount_received_fiat is null when the customer paid in the invoice currency.
        $gross = isset($event['amount_received_fiat'])
            ? $event['amount_received_fiat'] . ' ' . ($event['invoice_currency'] ?? '')
            : ($event['amount_received'] ?? '?') . ' ' . ($event['currency'] ?? '');
        self::store_receipt($order, $event);
        $order->update_status('on-hold', sprintf(
            /* translators: %s: amount received so far */
            __('RENOVAX Payments partial payment received (%s). Manual review required.', 'renovaxpayments'),
            $gross
        ));
    }

    private static function mark_expired(WC_Order $order)
    {
        // Not on-hold orders (money received) nor those now being paid with another method.
        if (!$order->has_status('pending') || $order->get_payment_method() !== 'renovaxpayments') {
            return;
        }
        $order->update_status('cancelled', __('RENOVAX Payments invoice expired without payment.', 'renovaxpayments'));
    }
}

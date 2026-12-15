<?php
/** Refunds from the EDD refund form, with a checkbox like the gateways bundled with EDD. */

if (!defined('ABSPATH')) {
    exit;
}

add_action('edd_after_submit_refund_table', function ($order) {
    if ($order->gateway !== 'renovaxpayments') {
        return;
    }
    ?>
    <div class="edd-form-group">
        <div class="edd-form-group__control">
            <input type="checkbox" id="edd-renovaxpayments-refund" name="edd-renovaxpayments-refund" class="edd-form-group__input" value="1">
            <label for="edd-renovaxpayments-refund" class="edd-form-group__label">Refund the payment in RENOVAX Payments</label>
        </div>
    </div>
    <?php
});

add_action('edd_refund_order', function ($order_id, $refund_id) {
    $order  = edd_get_order($order_id);
    $refund = edd_get_order($refund_id);
    if (empty($_POST['data']) || !current_user_can('edit_shop_payments', $order_id)
        || !$order || $order->gateway !== 'renovaxpayments' || !$refund || empty((float) $refund->total)) {
        return;
    }
    parse_str($_POST['data'], $form); // phpcs:ignore WordPress.Security -- EDD already checked the nonce
    if (empty($form['edd-renovaxpayments-refund'])) {
        renovaxpayments_edd_note($order_id, 'payment not refunded: the checkbox was not selected.');
        return;
    }

    // The API refunds in the currency the customer paid with (e.g. USDT): when it is not the order currency only
    // a full refund, which needs no amount, is possible.
    $amount   = abs((float) $refund->total);
    $full     = $amount > (float) $order->total - 0.005;
    $received = (string) edd_get_order_meta($order_id, '_renovax_received_currency', true);
    try {
        if (!$full && strtoupper($received) !== strtoupper($order->currency)) {
            throw new RuntimeException("the customer paid in $received, not in {$order->currency}, so only the full amount can be refunded from here. Make this refund in the RENOVAX Payments panel.");
        }
        renovaxpayments_edd_client()->refund(
            edd_get_order_meta($order_id, '_renovax_invoice_id', true),
            $full ? null : number_format($amount, edd_currency_decimal_filter(2, $order->currency), '.', '')
        );
        renovaxpayments_edd_note($order_id, "refund #$refund_id sent" . ($full ? ' (full amount).' : " ($amount {$order->currency})."));
    } catch (RuntimeException $e) {
        // EDD has already recorded the refund and gives no way to stop it from here.
        renovaxpayments_edd_note($order_id, "refund #$refund_id FAILED, the money was not returned: " . $e->getMessage());
    }
}, 10, 2);

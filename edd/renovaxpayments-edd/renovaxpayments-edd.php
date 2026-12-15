<?php
/**
 * Plugin Name:       RENOVAX Payments for Easy Digital Downloads
 * Plugin URI:        https://github.com/frankl1m/renovaxpayments-integrations/tree/main/edd
 * Description:       Crypto, cards, PayPal, PIX, Mercado Pago and more through the RENOVAX Payments hosted checkout.
 * Version:           1.0.0
 * Author:            RENOVAX Payments
 * Author URI:        https://payments.renovax.net
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.txt
 * Requires at least: 6.2
 * Requires PHP:      7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('plugins_loaded', function () {
    if (!function_exists('edd_get_receipt_page_uri')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>RENOVAX Payments requires Easy Digital Downloads 3.1 or later.</p></div>';
        });
        return;
    }
    require_once __DIR__ . '/lib/RenovaxPaymentsClient.php';
    require_once __DIR__ . '/includes/gateway.php';
    require_once __DIR__ . '/includes/webhook.php';
    require_once __DIR__ . '/includes/refund.php';
});

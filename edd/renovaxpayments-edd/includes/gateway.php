<?php
/** Gateway registration, settings and checkout. */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('edd_payment_gateways', function ($gateways) {
    $gateways['renovaxpayments'] = array(
        'admin_label'    => 'RENOVAX Payments',
        'checkout_label' => edd_get_option('renovaxpayments_title') ?: 'RENOVAX Payments',
        'supports'       => array(),
    );
    return $gateways;
});

add_filter('edd_settings_sections_gateways', function ($sections) {
    $sections['renovaxpayments'] = 'RENOVAX Payments';
    return $sections;
});

add_filter('edd_settings_gateways', function ($settings) {
    $settings['renovaxpayments'] = array(
        'renovaxpayments_title'    => array(
            'id'   => 'renovaxpayments_title',
            'name' => 'Title',
            'desc' => 'Name of the payment method at checkout.',
            'type' => 'text',
            'std'  => 'RENOVAX Payments',
        ),
        'renovaxpayments_api_base' => array(
            'id'   => 'renovaxpayments_api_base',
            'name' => 'API Base URL',
            'desc' => 'Leave the default value in production.',
            'type' => 'text',
            'std'  => 'https://payments.renovax.net',
        ),
        'renovaxpayments_token'    => array(
            'id'   => 'renovaxpayments_token',
            'name' => 'Bearer Token',
            'desc' => 'Merchants → Edit → API Tokens → Create. It is shown only once.',
            'type' => 'password',
        ),
        'renovaxpayments_secret'   => array(
            'id'   => 'renovaxpayments_secret',
            'name' => 'Webhook Secret',
            'desc' => 'Shown on the merchant edit page.',
            'type' => 'password',
        ),
        'renovaxpayments_ttl'      => array(
            'id'   => 'renovaxpayments_ttl',
            'name' => 'Invoice TTL (minutes)',
            'desc' => 'How long an invoice can be paid, from 1 to 1440.',
            'type' => 'number',
            'std'  => 15,
            'min'  => 1,
            'max'  => 1440,
        ),
        'renovaxpayments_webhook'  => array(
            'id'   => 'renovaxpayments_webhook',
            'name' => 'Webhook URL',
            'desc' => 'Set it as <code>webhook_url</code> of the merchant in RENOVAX Payments:<br><code>'
                . esc_html(rest_url('renovax-edd/v1/webhook')) . '</code>',
            'type' => 'descriptive_text',
        ),
    );
    return $settings;
});

add_filter('edd_is_gateway_setup_renovaxpayments', function () {
    return edd_get_option('renovaxpayments_token') && edd_get_option('renovaxpayments_secret');
});

add_filter('edd_gateway_settings_url_renovaxpayments', function () {
    return edd_get_admin_url(array('page' => 'edd-settings', 'tab' => 'gateways', 'section' => 'renovaxpayments'));
});

// No card form. EDD adds its own address fields if the store asks for them.
add_action('edd_renovaxpayments_cc_form', '__return_false');

function renovaxpayments_edd_client()
{
    return new RenovaxPaymentsClient(
        edd_get_option('renovaxpayments_api_base'),
        edd_get_option('renovaxpayments_token'),
        'RenovaxEDD/1.0.0'
    );
}

add_action('edd_gateway_renovaxpayments', function ($purchase_data) {
    if (!wp_verify_nonce($purchase_data['gateway_nonce'], 'edd-gateway')) {
        wp_die('Nonce verification has failed', 'Error', array('response' => 403));
    }

    $back     = '?payment-mode=renovaxpayments';
    $order_id = edd_build_order(array(
        'price'        => $purchase_data['price'],
        'date'         => $purchase_data['date'],
        'user_email'   => $purchase_data['user_email'],
        'purchase_key' => $purchase_data['purchase_key'],
        'currency'     => edd_get_currency(),
        'downloads'    => $purchase_data['downloads'],
        'user_info'    => $purchase_data['user_info'],
        'cart_details' => $purchase_data['cart_details'],
        'gateway'      => 'renovaxpayments',
        'status'       => 'pending',
    ));
    if (!$order_id) {
        edd_record_gateway_error('RENOVAX Payments', 'The order could not be created.');
        edd_set_error('renovaxpayments', 'The order could not be created. Please try again.');
        edd_send_back_to_checkout($back);
    }
    // EDD 3.7.2+: the order fails if its discount code ran out of uses in the meantime.
    if (class_exists('\EDD\Discounts\OrderValidation') && \EDD\Discounts\OrderValidation::refuse_unclaimed($order_id)) {
        edd_send_back_to_checkout($back);
    }

    $order = edd_get_order($order_id);
    if ($order->status !== 'pending') {
        edd_update_order_status($order_id, 'pending'); // resumed after its invoice expired
    }
    // A customer who comes back without paying keeps using this order.
    EDD()->session->set('edd_resume_payment', $order_id);

    $user    = $purchase_data['user_info'];
    $address = is_array($user['address'] ?? null) ? $user['address'] : array();
    $receipt = edd_get_receipt_page_uri($order_id);

    try {
        $invoice = renovaxpayments_edd_client()->payableInvoice(array(
            'amount'             => number_format((float) $order->total, edd_currency_decimal_filter(2, $order->currency), '.', ''),
            'currency'           => $order->currency,
            'client_remote_id'   => 'edd-' . $order_id,
            'success_url'        => add_query_arg('payment-confirmation', 'renovaxpayments', $receipt),
            'cancel_url'         => edd_get_checkout_uri(),
            'order_url'          => $receipt,
            'expires_in_minutes' => max(1, min(1440, (int) edd_get_option('renovaxpayments_ttl', 15))),
            'metadata'           => array(
                'edd_order_id'    => (string) $order_id,
                'edd_payment_key' => (string) $order->payment_key,
            ),
        ) + RenovaxPaymentsClient::buyerFields($purchase_data['user_email'], array(
            'first_name'    => $user['first_name'] ?? '',
            'last_name'     => $user['last_name'] ?? '',
            'phone'         => $address['phone'] ?? '',
            'address_line1' => $address['line1'] ?? '',
            'address_line2' => $address['line2'] ?? '',
            'city'          => $address['city'] ?? '',
            'state'         => $address['state'] ?? '',
            'postal_code'   => $address['zip'] ?? '',
            'country'       => $address['country'] ?? '',
        )));
    } catch (RuntimeException $e) {
        edd_record_gateway_error('RENOVAX Payments', $e->getMessage(), $order_id);
        edd_set_error('renovaxpayments', 'The payment could not be started. Please try again or choose another method.');
        edd_send_back_to_checkout($back);
    }

    edd_update_order_meta($order_id, '_renovax_invoice_id', $invoice['id']);
    wp_redirect($invoice['pay_url']);
    exit;
});

// Back from the checkout: the receipt shows whether the order is still pending.
add_filter('edd_payment_confirm_renovaxpayments', function ($content) {
    edd_empty_cart();
    return $content;
});

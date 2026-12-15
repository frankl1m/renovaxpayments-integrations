<?php
/**
 * RENOVAX Payments — payment method for the Checkout block.
 * The payment itself still goes through WC_Gateway_Renovax::process_payment().
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Renovax_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType
{
    protected $name = 'renovaxpayments';
    private $gateway;

    public function initialize()
    {
        $this->gateway = WC()->payment_gateways()->payment_gateways()[$this->name] ?? null;
    }

    public function is_active()
    {
        return $this->gateway && $this->gateway->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script(
            'renovaxpayments-blocks',
            RENOVAXPAYMENTS_PLUGIN_URL . 'assets/blocks.js',
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'],
            RENOVAXPAYMENTS_VERSION,
            true
        );
        return ['renovaxpayments-blocks'];
    }

    public function get_payment_method_data()
    {
        return [
            'title'       => $this->gateway->get_title(),
            'description' => $this->gateway->get_description(),
            'icon'        => $this->gateway->icon,
            'supports'    => array_values(array_filter($this->gateway->supports, [$this->gateway, 'supports'])),
        ];
    }
}

<?php
/**
 * RENOVAX Payments — return controller.
 *
 * Landing page after the customer completes (or attempts) the payment on
 * the RENOVAX Payments hosted checkout. The order is created by webhook.php
 * when the payment is confirmed: until then the page waits and checks again
 * by itself; once it exists, it goes to the standard order confirmation.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxPaymentsReturnModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        $idCart = (int) Tools::getValue('id_cart');
        $key    = (string) Tools::getValue('key');

        $idOrder = $idCart > 0 ? (int) Order::getIdByCartId($idCart) : 0;

        if ($idOrder > 0) {
            $order = new Order($idOrder);
            if (Validate::isLoadedObject($order) && $key !== '' && hash_equals((string) $order->secure_key, $key)) {
                Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, array(
                    'id_cart'   => $idCart,
                    'id_module' => (int) $this->module->id,
                    'id_order'  => $idOrder,
                    'key'       => $key,
                )));
            }
        }

        parent::initContent();

        // Each wait is one second longer; it stops after about ten minutes.
        $try = max(0, (int) Tools::getValue('try'));
        if ($try < 30) {
            header('Refresh: ' . (5 + $try) . '; url=' . $this->context->link->getModuleLink(
                'renovaxpayments', 'return', array('id_cart' => $idCart, 'key' => $key, 'try' => $try + 1), true
            ));
        }

        $this->setTemplate('module:renovaxpayments/views/templates/front/return.tpl');
    }
}

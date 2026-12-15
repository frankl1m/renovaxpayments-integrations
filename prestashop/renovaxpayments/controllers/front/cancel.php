<?php
/**
 * RENOVAX Payments — cancel controller.
 *
 * Landing when the customer cancels at the RENOVAX Payments hosted checkout.
 * No order exists yet (only the webhook creates them): back to the payment
 * step with a notice.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxPaymentsCancelModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $this->warning[] = $this->trans(
            'Payment was cancelled. You can choose another payment method or retry.',
            array(),
            'Modules.Renovaxpayments.Shop'
        );
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, array('step' => 3)));
    }
}

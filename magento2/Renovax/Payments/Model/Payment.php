<?php
declare(strict_types=1);

namespace Renovax\Payments\Model;

use Magento\Payment\Model\Method\AbstractMethod;

/**
 * RENOVAX Payments — offline-style payment method that redirects to a
 * hosted checkout. The actual capture is performed asynchronously by the
 * webhook controller (Renovax\Payments\Controller\Webhook\Index).
 */
class Payment extends AbstractMethod
{
    protected $_code = 'renovax';
    protected $_canOrder = true;
    protected $_canAuthorize = false;
    protected $_canCapture = false;
    protected $_canRefund = true;
    protected $_canRefundInvoicePartial = true;
    protected $_isOffline = false;
    protected $_isInitializeNeeded = true;
    protected $_canUseInternal = false;

    public function getOrderPlaceRedirectUrl()
    {
        return 'renovax/redirect';
    }

    public function initialize($paymentAction, $stateObject)
    {
        $status = $this->getConfigData('order_status') ?: 'pending_payment';
        $stateObject->setState(\Magento\Sales\Model\Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus($status);
        $stateObject->setIsNotified(false);
        return $this;
    }

    public function refund(\Magento\Payment\Model\InfoInterface $payment, $amount)
    {
        $order      = $payment->getOrder();
        $invoiceId  = (string) $order->getData('renovax_invoice_id');

        if ($invoiceId === '') {
            throw new \Magento\Framework\Exception\LocalizedException(__('No RENOVAX Payments invoice associated with this order.'));
        }

        // Magento passes $amount in the base currency; the customer paid the order currency.
        $creditmemo = $payment->getCreditmemo();
        $refund     = (float) ($creditmemo ? $creditmemo->getGrandTotal() : $amount);
        // The API expects the amount in the currency received: send none when everything is refunded.
        $isFull = $refund > (float) $order->getGrandTotal() - 0.005;
        $received = strtoupper((string) $payment->getAdditionalInformation('renovax_received_currency'));
        if (!$isFull && $received !== strtoupper((string) $order->getOrderCurrencyCode())) {
            throw new \Magento\Framework\Exception\LocalizedException(__(
                'A partial refund is only possible when the payment was received in the order currency. Refund it from the RENOVAX Payments dashboard.'
            ));
        }

        $token  = \Magento\Framework\App\ObjectManager::getInstance()
            ->get(\Magento\Framework\Encryption\EncryptorInterface::class)
            ->decrypt((string) $this->getConfigData('bearer_token'));
        $client = new \Renovax\Payments\Model\Api\Client((string) $this->getConfigData('api_base_url'), $token);
        $client->refundInvoice($invoiceId, $isFull ? null : $refund, (string) $creditmemo?->getCustomerNote());

        return $this;
    }
}

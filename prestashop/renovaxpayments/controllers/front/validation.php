<?php
/**
 * RENOVAX Payments — validation controller.
 *
 * Entry point when the customer clicks "Pay with RENOVAX Payments" at checkout.
 * Creates an invoice via the merchant API and redirects the browser to
 * the RENOVAX Payments hosted checkout (pay_url).
 *
 * No order is created at this stage — the order is materialised by
 * webhook.php when invoice.paid / invoice.overpaid arrives. This avoids
 * orphan unpaid orders polluting the order list.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxPaymentsValidationModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if (!Validate::isLoadedObject($cart)
            || $cart->id_customer == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
            || !$this->module->active
        ) {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        $authorized = false;
        foreach (Module::getPaymentModules() as $m) {
            if ($m['name'] === $this->module->name) {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            $this->errorAndBack();
            return;
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        $currency  = new Currency((int) $cart->id_currency);
        $total     = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $totalStr  = number_format($total, 2, '.', '');
        $ttl       = (int) Configuration::get('RENOVAX_INVOICE_TTL_MIN');
        if ($ttl < 1 || $ttl > 1440) {
            $ttl = 15;
        }

        $successUrl = $this->context->link->getModuleLink('renovaxpayments', 'return',
            array('id_cart' => (int) $cart->id, 'key' => $cart->secure_key), true);
        $cancelUrl  = $this->context->link->getModuleLink('renovaxpayments', 'cancel',
            array('id_cart' => (int) $cart->id), true);

        $payload = array(
            'amount'             => $totalStr,
            'currency'           => $currency->iso_code,
            'description'        => sprintf('PrestaShop cart #%d', (int) $cart->id),
            'success_url'        => $successUrl,
            'cancel_url'         => $cancelUrl,
            'expires_in_minutes' => $ttl,
            'metadata' => array(
                'ps_cart_id'     => (int) $cart->id,
                'ps_customer_id' => (int) $cart->id_customer,
                'ps_email'       => (string) $customer->email,
                'ps_secure_key'  => (string) $cart->secure_key,
                'ps_shop_url'    => Tools::getShopDomainSsl(true, true),
            ),
        );

        // Who should be paying: RENOVAX Payments compares it with the name of the payer.
        $payload += RenovaxApiClient::buyerFields(
            $customer->email,
            self::apiAddress($cart->id_address_invoice),
            $cart->isVirtualCart() ? array() : self::apiAddress($cart->id_address_delivery)
        );

        $orderUrl = $this->module->detailsUrl((int) $cart->id);
        if ($orderUrl !== '') {
            $payload['order_url'] = $orderUrl;
        }

        // The API always answers with the first invoice of a client_remote_id, even if it expired or
        // has another amount: the id identifies the shop, the cart and what is being charged.
        $base     = $cart->id . '-' . substr(hash('sha256', $cart->secure_key . '|' . $totalStr . '|' . $currency->iso_code . '|' . Tools::getShopDomainSsl()), 0, 16);
        $payload['client_remote_id'] = $base;
        try {
            $client = new RenovaxApiClient();
            for ($try = 0; $try < 10; ++$try) {
                $response = $client->createInvoice($payload);
                if (empty($response['pay_url']) || empty($response['id'])) {
                    throw new RuntimeException('incomplete response: ' . json_encode($response));
                }
                $state = self::invoiceState($response);
                if ($state !== 'dead') {
                    break;
                }
                // Derived from the dead invoice, so a double click still gets a single new one.
                $payload['client_remote_id'] = $base . '-' . substr(hash('sha256', $response['id']), 0, 16);
            }
            if ($state === 'dead') {
                throw new RuntimeException('too many expired invoices for cart ' . (int) $cart->id);
            }
        } catch (Exception $e) {
            RenovaxLogger::error('createInvoice failed: ' . $e->getMessage());
            $this->errorAndBack();
            return;
        }

        RenovaxLogger::info(sprintf(
            'invoice created: cart=%d invoice=%s amount=%s %s',
            (int) $cart->id, $response['id'], $totalStr, $currency->iso_code
        ));

        Tools::redirect($state === 'payable' ? $response['pay_url'] : $successUrl);
    }

    private static function apiAddress($idAddress)
    {
        $address = new Address((int) $idAddress);

        return array(
            'first_name'    => $address->firstname,
            'last_name'     => $address->lastname,
            'phone'         => $address->phone ?: $address->phone_mobile,
            'address_line1' => $address->address1,
            'address_line2' => $address->address2,
            'city'          => $address->city,
            'state'         => $address->id_state ? State::getNameById((int) $address->id_state) : '',
            'postal_code'   => $address->postcode,
            'country'       => $address->id_country ? Country::getIsoById((int) $address->id_country) : '',
        );
    }

    /** payable: send the customer to pay. waiting: already paid or under review. dead: a new invoice is needed. */
    public static function invoiceState(array $invoice)
    {
        $status = isset($invoice['status']) ? (string) $invoice['status'] : 'pending';
        if ($status === 'pending') {
            return !empty($invoice['expires_at']) && strtotime($invoice['expires_at']) <= time() ? 'dead' : 'payable';
        }
        if ($status === 'partially_paid') {
            return 'payable';
        }

        return in_array($status, array('authorized', 'under_review', 'receipt_review', 'held', 'confirmed'), true) ? 'waiting' : 'dead';
    }

    private function errorAndBack()
    {
        $this->errors[] = $this->trans('Could not start the payment. Please try again or contact support.', array(), 'Modules.Renovaxpayments.Shop');
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, array('step' => 3)));
    }
}

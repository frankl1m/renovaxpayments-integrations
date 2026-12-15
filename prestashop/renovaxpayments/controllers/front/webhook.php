<?php
/**
 * RENOVAX Payments — Webhook receiver.
 *
 * Endpoint: POST {shop}/index.php?fc=module&module=renovaxpayments&controller=webhook
 *
 * Headers:
 *   X-Renovax-Signature: sha256=<hmac_sha256(body, webhook_secret)>
 *   X-Renovax-Event-Id:  <uuid>            (idempotency key)
 *   X-Renovax-Event-Type: invoice.paid|invoice.overpaid|invoice.partial|invoice.expired
 *
 * Answers 200 only once the order and the event are saved; otherwise 503, and RENOVAX Payments retries.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxPaymentsWebhookModuleFrontController extends ModuleFrontController
{
    public $ssl           = true;
    public $auth          = false;
    public $guestAllowed  = true;
    public $ajax          = true;

    /** Payments made just before closing the shop must be recorded too. */
    protected function displayMaintenancePage()
    {
    }

    public function postProcess()
    {
        @ignore_user_abort(true);
        @set_time_limit(120);

        // -------------------------------------------------------------------
        // Security + input validation (no DB writes yet).
        // -------------------------------------------------------------------
        $secret = trim((string) Configuration::get('RENOVAX_WEBHOOK_SECRET'));
        if ($secret === '') {
            $this->rnxExit(500, array('ok' => false, 'error' => 'webhook_secret_not_configured'));
        }

        $body = trim((string) file_get_contents('php://input'));
        if ($body === '') {
            $this->rnxExit(400, array('ok' => false, 'error' => 'empty_body'));
        }

        $signatureHeader = isset($_SERVER['HTTP_X_RENOVAX_SIGNATURE']) ? (string) $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] : '';
        $providedSig     = str_replace('sha256=', '', $signatureHeader);
        $expectedSig     = hash_hmac('sha256', $body, $secret);

        if ($providedSig === '' || !hash_equals($expectedSig, $providedSig)) {
            $this->rnxExit(401, array('ok' => false, 'error' => 'invalid_signature'));
        }

        $event = json_decode($body, true);
        if (!is_array($event)) {
            $this->rnxExit(400, array('ok' => false, 'error' => 'invalid_json'));
        }

        $eventId   = isset($_SERVER['HTTP_X_RENOVAX_EVENT_ID'])   ? (string) $_SERVER['HTTP_X_RENOVAX_EVENT_ID']   : '';
        $eventType = isset($_SERVER['HTTP_X_RENOVAX_EVENT_TYPE']) ? (string) $_SERVER['HTTP_X_RENOVAX_EVENT_TYPE'] : (isset($event['event_type']) ? (string) $event['event_type'] : '');
        $invoiceId = isset($event['invoice_id']) ? (string) $event['invoice_id'] : '';

        if ($eventId === '') {
            $eventId = 'sha-' . hash('sha256', $body);
            RenovaxLogger::warning('missing X-Renovax-Event-Id header; using payload hash');
        }

        // -------------------------------------------------------------------
        // No SQL transaction around it: PrestaShop writes through a second connection and its stock
        // locks end before a commit here. The event is recorded last, so a failure is simply retried.
        // -------------------------------------------------------------------
        $db     = Db::getInstance();
        $idCart = isset($event['metadata']['ps_cart_id']) ? (int) $event['metadata']['ps_cart_id'] : 0;
        $lock   = '"renovax_' . substr(hash('sha256', _DB_NAME_ . _DB_PREFIX_), 0, 16) . '_' . $idCart . '"';
        $code   = 200;
        try {
            if ((int) $db->getValue('SELECT GET_LOCK(' . $lock . ', 30)', false) !== 1) {
                throw new RuntimeException('another event of this cart is still being processed');
            }
            if ($db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'renovax_events` WHERE `event_id` = "' . pSQL($eventId) . '"', false)) {
                RenovaxLogger::info('duplicate event ignored: ' . $eventId);
            } else {
                $this->processEvent($event, $eventId, $eventType, $invoiceId, $idCart, $body);
            }
        } catch (Throwable $e) {
            RenovaxLogger::error('Webhook processing failed: ' . $e->getMessage());
            $code = 503;
        }
        $db->getValue('SELECT RELEASE_LOCK(' . $lock . ')', false);
        $this->rnxExit($code, array('ok' => $code === 200));
    }

    private function processEvent(array $event, $eventId, $eventType, $invoiceId, $idCart, $rawBody)
    {
        RenovaxLogger::info(sprintf('webhook %s invoice=%s cart=%d', $eventType, $invoiceId, $idCart));

        $idOrder = 0;
        $fxRate  = null;
        if ($eventType === 'invoice.paid' || $eventType === 'invoice.overpaid') {
            $status = isset($event['status']) ? (string) $event['status'] : '';
            if ($status === 'confirmed') {
                $order   = $this->handlePaid($event, $invoiceId, $idCart);
                $idOrder = (int) $order->id;
                $fxRate  = self::fxRate($event, (string) Currency::getIsoCodeById((int) $order->id_currency));
            } else {
                RenovaxLogger::warning('paid event with non-confirmed status: ' . $status);
            }
        } elseif ($eventType === 'invoice.partial' || $eventType === 'invoice.partial_settled') {
            // There is no order to update: they are only created by a complete payment.
            RenovaxLogger::warning('partial payment without order: invoice=' . $invoiceId . ' cart=' . $idCart);
        }

        $row = array(
            'event_id'     => pSQL($eventId),
            'event_type'   => pSQL($eventType),
            'invoice_id'   => pSQL($invoiceId),
            'payload_hash' => hash('sha256', $rawBody),
            'received_at'  => date('Y-m-d H:i:s'),
        );
        foreach (array('id_order' => $idOrder, 'id_cart' => $idCart, 'fx_rate' => $fxRate) as $column => $value) {
            if ($value > 0) {
                $row[$column] = $value;
            }
        }
        if (!Db::getInstance()->insert('renovax_events', $row)) {
            throw new RuntimeException('Failed to record webhook');
        }
    }

    /** Units of the order currency per unit received; null if unknown, and then refunds are not automatic. */
    public static function fxRate(array $event, $orderCurrency)
    {
        $invoiced = isset($event['invoice_currency']) ? (string) $event['invoice_currency'] : '';
        if ($invoiced === '' || $invoiced !== $orderCurrency || empty($event['currency'])) {
            return null;
        }
        if ($event['currency'] === $invoiced) {
            return 1.0;
        }

        return !empty($event['fx_rate_used']) && (float) $event['fx_rate_used'] > 0 ? (float) $event['fx_rate_used'] : null;
    }

    /** @return Order the order this payment belongs to */
    private function handlePaid(array $event, $invoiceId, $idCart)
    {
        $cart = new Cart((int) $idCart);
        if ($invoiceId === '' || !Validate::isLoadedObject($cart)) {
            throw new RuntimeException('paid invoice ' . $invoiceId . ' without a known cart: id=' . (int) $idCart);
        }
        // Another shop of the same merchant has carts with these same numbers.
        if (!isset($event['metadata']['ps_secure_key']) || !hash_equals((string) $cart->secure_key, (string) $event['metadata']['ps_secure_key'])) {
            throw new RuntimeException('paid invoice ' . $invoiceId . ' is from another shop: cart ' . (int) $idCart);
        }

        $paid     = (float) (isset($event['invoice_amount']) ? $event['invoice_amount'] : 0);
        $paidIso  = (string) (isset($event['invoice_currency']) ? $event['invoice_currency'] : '');
        $data     = array(
            '%amount%'            => number_format($paid, 2, '.', ''),
            '%currency%'          => $paidIso,
            '%received%'          => isset($event['amount_received']) ? (string) (float) $event['amount_received'] : '?',
            '%received_currency%' => isset($event['currency']) ? (string) $event['currency'] : '',
            '%invoice%'           => $invoiceId,
            '%tx%'                => isset($event['tx_hash']) ? (string) $event['tx_hash'] : '-',
        );
        $idOrder = (int) Order::getIdByCartId((int) $cart->id);

        if ($idOrder > 0) {
            $order  = new Order($idOrder);
            $orders = Order::getByReference($order->reference)->getResults();
            $total  = 0.0;
            foreach ($orders as $one) {
                $total += (float) $one->total_paid;
            }
            $stored = $this->module->getInvoiceIdFromOrder($order);
            if ($order->hasBeenPaid()) {
                if ($stored !== $invoiceId) {
                    RenovaxLogger::error('second payment for a paid order: invoice=' . $invoiceId, $idOrder);
                    $this->module->addNote($order, $this->trans(
                        'RENOVAX Payments: SECOND payment of %amount% %currency% for an order already paid. Refund it from RENOVAX Payments (invoice %invoice%).',
                        $data,
                        'Modules.Renovaxpayments.Admin'
                    ));
                }

                return $order;
            }
            if ($stored === $invoiceId && (int) $order->current_state === (int) Configuration::get('PS_OS_ERROR')) {
                return $order; // already recorded with a wrong amount: a person has to decide
            }
            if (!self::matches($paid, $paidIso, $total, (int) $order->id_currency)) {
                RenovaxLogger::error('amount mismatch: invoice=' . $invoiceId, $idOrder);
                $this->module->addNote($order, $this->mismatchNote($data, $total, (int) $order->id_currency));

                return $order;
            }
            foreach ($orders as $one) {
                $history           = new OrderHistory();
                $history->id_order = (int) $one->id;
                $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), (int) $one->id);
                $history->addWithemail();
            }
            Db::getInstance()->update('order_payment', array('transaction_id' => pSQL($invoiceId)),
                '`order_reference` = "' . pSQL($order->reference) . '" AND IFNULL(`transaction_id`, "") = ""');
            $order = new Order($idOrder);
            $this->module->addNote($order, $this->paidNote($data));

            return $order;
        }

        $this->context->cart     = $cart;
        $this->context->customer = new Customer((int) $cart->id_customer);
        $this->context->currency = new Currency((int) $cart->id_currency);

        // validateOrder() ends the request with a redirect when a voucher is no longer valid,
        // and the payment would never get its order.
        foreach ($cart->getCartRules() as $rule) {
            if ($rule['obj']->checkValidity($this->context, true)) {
                $cart->removeCartRule((int) $rule['obj']->id);
            }
        }

        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $right = self::matches($paid, $paidIso, $total, (int) $cart->id_currency);
        $note  = $right ? $this->paidNote($data) : $this->mismatchNote($data, $total, (int) $cart->id_currency);
        $same  = $paidIso === (string) $this->context->currency->iso_code;

        // With what was really paid: if the cart changed meanwhile, PrestaShop leaves the order in payment error.
        $this->module->validateOrder(
            (int) $cart->id,
            (int) Configuration::get($same ? 'PS_OS_PAYMENT' : 'PS_OS_ERROR'),
            $paid,
            'RENOVAX Payments',
            null,
            array('transaction_id' => $invoiceId),
            null,
            false,
            (string) $cart->secure_key
        );

        $order = new Order((int) Order::getIdByCartId((int) $cart->id));
        if (!Validate::isLoadedObject($order)) {
            throw new RuntimeException('Order creation did not complete');
        }
        $this->module->addNote($order, $note);
        if (!$right) {
            RenovaxLogger::error('amount mismatch: invoice=' . $invoiceId, (int) $order->id);
        }

        return $order;
    }

    private static function matches($paid, $paidIso, $total, $idCurrency)
    {
        return $paidIso === (string) Currency::getIsoCodeById($idCurrency) && abs($paid - $total) < 0.005;
    }

    private function paidNote(array $data)
    {
        return $this->trans(
            'RENOVAX Payments: paid %amount% %currency%, received %received% %received_currency% (invoice %invoice%, transaction %tx%).',
            $data,
            'Modules.Renovaxpayments.Admin'
        );
    }

    private function mismatchNote(array $data, $total, $idCurrency)
    {
        $data['%total%']          = number_format($total, 2, '.', '');
        $data['%order_currency%'] = (string) Currency::getIsoCodeById($idCurrency);

        return $this->trans(
            'RENOVAX Payments: REVIEW BEFORE SHIPPING. The customer paid %amount% %currency% but the order is %total% %order_currency% (invoice %invoice%).',
            $data,
            'Modules.Renovaxpayments.Admin'
        );
    }

    /* ---------------------------------------------------------------------
     * HTTP response
     * --------------------------------------------------------------------- */
    private function rnxExit($code, array $data)
    {
        http_response_code((int) $code);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

}

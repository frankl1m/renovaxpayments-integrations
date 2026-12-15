<?php
/**
 * RENOVAX Payments — order details controller.
 *
 * Read-only page behind the "Order details" button of the hosted checkout, so
 * whoever pays can check what is being paid. It opens without a session: the
 * signed link is the only key, so it must never show personal data.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RenovaxPaymentsDetailsModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        $idCart  = (int) Tools::getValue('id_cart');
        $token   = Tools::getValue('token');
        $valid   = RenovaxPayments::detailsToken($idCart);
        $details = null;
        if ($valid !== '' && is_string($token) && hash_equals($valid, $token)) {
            $cart = new Cart($idCart);
            if (Validate::isLoadedObject($cart)) {
                $details = $this->fromOrders($idCart) ?: $this->fromCart($cart);
            }
        }

        parent::initContent();

        header('Cache-Control: private, no-store');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');

        if ($details === null) {
            http_response_code(404);
            $this->setTemplate('errors/404');
            return;
        }

        $this->context->smarty->assign('renovax_details', $details);
        $this->setTemplate('module:renovaxpayments/views/templates/front/details.tpl');
    }

    public function getTemplateVarPage()
    {
        $page = parent::getTemplateVarPage();
        $page['meta']['title']  = $this->trans('Order details', array(), 'Modules.Renovaxpayments.Shop');
        $page['meta']['robots'] = 'noindex, nofollow';

        return $page;
    }

    /** A cart can be split into several orders: all of them are shown together. */
    private function fromOrders($idCart)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $idCart . ' ORDER BY `id_order`',
            true,
            false
        );
        if (!$rows) {
            return null;
        }

        $lines = array();
        $sums  = array('products' => 0.0, 'shipping' => 0.0, 'wrapping' => 0.0, 'total' => 0.0, 'untaxed' => 0.0);
        foreach ($rows as $row) {
            $order = new Order((int) $row['id_order']);
            foreach ($order->getProducts() as $product) {
                $lines[] = array(
                    'name'     => $product['product_name'],
                    'variant'  => '',
                    'quantity' => (int) $product['product_quantity'],
                    'price'    => (float) $product['unit_price_tax_incl'],
                    'total'    => (float) $product['total_price_tax_incl'],
                );
            }
            $sums['products'] += (float) $order->total_products_wt;
            $sums['shipping'] += (float) $order->total_shipping_tax_incl;
            $sums['wrapping'] += (float) $order->total_wrapping_tax_incl;
            $sums['total']    += (float) $order->total_paid_tax_incl;
            $sums['untaxed']  += (float) $order->total_paid_tax_excl;
        }

        return $this->present($lines, $sums, (int) $order->id_currency, $order->reference);
    }

    private function fromCart(Cart $cart)
    {
        // Prices depend on the customer and the currency of the context. The visitor's own ones are
        // put back before anything is rendered, so nothing of this customer reaches the page.
        $context = $this->context;
        $own     = array($context->cart, $context->customer, $context->currency);
        try {
            $context->cart     = $cart;
            $context->customer = new Customer((int) $cart->id_customer);
            $context->currency = new Currency((int) $cart->id_currency);

            $lines = array();
            foreach ($cart->getProducts() as $product) {
                $lines[] = array(
                    'name'     => $product['name'],
                    'variant'  => isset($product['attributes']) ? (string) $product['attributes'] : '',
                    'quantity' => (int) $product['cart_quantity'],
                    'price'    => (float) $product['price_wt'],
                    'total'    => (float) $product['total_wt'],
                );
            }
            $sums = array(
                'products' => (float) $cart->getOrderTotal(true, Cart::ONLY_PRODUCTS),
                'shipping' => (float) $cart->getOrderTotal(true, Cart::ONLY_SHIPPING),
                'wrapping' => (float) $cart->getOrderTotal(true, Cart::ONLY_WRAPPING),
                'total'    => (float) $cart->getOrderTotal(true, Cart::BOTH),
                'untaxed'  => (float) $cart->getOrderTotal(false, Cart::BOTH),
            );
        } finally {
            list($context->cart, $context->customer, $context->currency) = $own;
        }

        return $this->present($lines, $sums, (int) $cart->id_currency, '');
    }

    private function present(array $lines, array $sums, $idCurrency, $reference)
    {
        $iso    = (string) Currency::getIsoCodeById($idCurrency);
        $locale = $this->context->getCurrentLocale();
        $price  = function ($amount) use ($locale, $iso) {
            return $locale->formatPrice($amount, $iso);
        };
        foreach ($lines as &$line) {
            $line['price'] = $price($line['price']);
            $line['total'] = $price($line['total']);
        }
        unset($line);

        // What is missing to reach the total: vouchers, free shipping and gifts.
        $discounts = round($sums['products'] + $sums['shipping'] + $sums['wrapping'] - $sums['total'], 2);
        $taxes     = round($sums['total'] - $sums['untaxed'], 2);

        return array(
            'shop'      => $this->context->shop->name,
            'reference' => $reference,
            'lines'     => $lines,
            'products'  => $price($sums['products']),
            'discounts' => $discounts > 0 ? $price(-$discounts) : '',
            'shipping'  => $price($sums['shipping']),
            'wrapping'  => $sums['wrapping'] > 0 ? $price($sums['wrapping']) : '',
            'taxes'     => $price($taxes),
            'total'     => $price($sums['total']),
            'currency'  => $iso,
        );
    }
}

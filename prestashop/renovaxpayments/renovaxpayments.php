<?php
/**
 * RENOVAX Payments — PrestaShop module.
 *
 * Multi-platform payment gateway: Crypto (USDT, USDC, EURC, DAI on BSC,
 * Ethereum, Polygon, Arbitrum, Base, Optimism, Avalanche, Tron, Solana...),
 * Stripe (cards), PayPal and more — all behind a single hosted checkout.
 *
 * Compatible with PrestaShop 1.7.7+, 8.x and 9.x (PHP 7.2 → 8.3).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/RenovaxLogger.php';
require_once dirname(__FILE__) . '/classes/RenovaxApiClient.php';

class RenovaxPayments extends PaymentModule
{
    const CONFIG_API_BASE_URL    = 'RENOVAX_API_BASE_URL';
    const CONFIG_BEARER_TOKEN    = 'RENOVAX_BEARER_TOKEN';
    const CONFIG_WEBHOOK_SECRET  = 'RENOVAX_WEBHOOK_SECRET';
    const CONFIG_INVOICE_TTL_MIN = 'RENOVAX_INVOICE_TTL_MIN';
    const CONFIG_DEBUG_LOG       = 'RENOVAX_DEBUG_LOG';

    public function __construct()
    {
        $this->name                   = 'renovaxpayments';
        $this->tab                    = 'payments_gateways';
        $this->version                = '1.2.0';
        $this->author                 = 'RENOVAX Payments';
        $this->controllers            = array('validation', 'webhook', 'return', 'cancel', 'details');
        $this->currencies             = true;
        $this->currencies_mode        = 'checkbox';
        $this->bootstrap              = true;
        $this->need_instance          = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.7.0', 'max' => '9.99.99');

        parent::__construct();

        $this->displayName = 'RENOVAX Payments';
        $this->description = $this->trans(
            'Multi-platform payment gateway: Crypto (USDT, USDC, EURC, DAI on multiple chains), Stripe (cards), PayPal and more — single hosted checkout.',
            array(),
            'Modules.Renovaxpayments.Admin'
        );
        $this->confirmUninstall = $this->trans(
            'Uninstall RENOVAX Payments? Its settings will be removed; the payment events are kept.',
            array(),
            'Modules.Renovaxpayments.Admin'
        );
    }

    public function isUsingNewTranslationSystem()
    {
        return true;
    }

    public function install()
    {
        if (!parent::install()
            || !$this->registerHook('paymentOptions')
            || !$this->registerHook('displayPaymentReturn')
            || !$this->registerHook('actionOrderSlipAdd')
        ) {
            return false;
        }

        if (!$this->installSql()) {
            return false;
        }

        Configuration::updateValue(self::CONFIG_API_BASE_URL,    'https://payments.renovax.net');
        Configuration::updateValue(self::CONFIG_BEARER_TOKEN,    '');
        Configuration::updateValue(self::CONFIG_WEBHOOK_SECRET,  '');
        Configuration::updateValue(self::CONFIG_INVOICE_TTL_MIN, 15);
        Configuration::updateValue(self::CONFIG_DEBUG_LOG,       0);

        return true;
    }

    public function uninstall()
    {
        $purge = (bool) Tools::getValue('renovax_purge_data', false);

        Configuration::deleteByName(self::CONFIG_API_BASE_URL);
        Configuration::deleteByName(self::CONFIG_BEARER_TOKEN);
        Configuration::deleteByName(self::CONFIG_WEBHOOK_SECRET);
        Configuration::deleteByName(self::CONFIG_INVOICE_TTL_MIN);
        Configuration::deleteByName(self::CONFIG_DEBUG_LOG);

        if ($purge) {
            include dirname(__FILE__) . '/sql/uninstall.php';
        }

        return parent::uninstall();
    }

    public function installSql()
    {
        return include dirname(__FILE__) . '/sql/install.php';
    }

    /* ---------------------------------------------------------------------
     * Admin configuration form
     * --------------------------------------------------------------------- */
    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submit_' . $this->name)) {
            $apiBase = trim((string) Tools::getValue(self::CONFIG_API_BASE_URL));
            $token   = trim((string) Tools::getValue(self::CONFIG_BEARER_TOKEN));
            $secret  = trim((string) Tools::getValue(self::CONFIG_WEBHOOK_SECRET));
            $ttl     = (int) Tools::getValue(self::CONFIG_INVOICE_TTL_MIN);
            $debug   = (int) Tools::getValue(self::CONFIG_DEBUG_LOG);

            if (!Validate::isUrl($apiBase)) {
                $output .= $this->displayError($this->trans('API Base URL is not a valid URL.', array(), 'Modules.Renovaxpayments.Admin'));
            } elseif ($ttl < 1 || $ttl > 1440) {
                $output .= $this->displayError($this->trans('Invoice TTL must be between 1 and 1440 minutes.', array(), 'Modules.Renovaxpayments.Admin'));
            } else {
                Configuration::updateValue(self::CONFIG_API_BASE_URL,    $apiBase);
                // Password fields are always rendered empty: blank means "unchanged".
                if ($token !== '') {
                    Configuration::updateValue(self::CONFIG_BEARER_TOKEN, $token);
                }
                if ($secret !== '') {
                    Configuration::updateValue(self::CONFIG_WEBHOOK_SECRET, $secret);
                }
                Configuration::updateValue(self::CONFIG_INVOICE_TTL_MIN, $ttl);
                Configuration::updateValue(self::CONFIG_DEBUG_LOG,       $debug ? 1 : 0);
                $output .= $this->displayConfirmation($this->trans('Settings updated.', array(), 'Modules.Renovaxpayments.Admin'));
            }
        }

        return $output . $this->renderForm();
    }

    private function renderForm()
    {
        $webhookUrl = $this->context->link->getModuleLink($this->name, 'webhook', array(), true);

        $fields_form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->trans('RENOVAX Payments — Settings', array(), 'Modules.Renovaxpayments.Admin'),
                    'icon'  => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type'     => 'text',
                        'label'    => $this->trans('API Base URL', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'     => self::CONFIG_API_BASE_URL,
                        'required' => true,
                        'desc'     => $this->trans('Leave the default value in production.', array(), 'Modules.Renovaxpayments.Admin'),
                    ),
                    array(
                        'type'     => 'password',
                        'label'    => $this->trans('Bearer Token', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'     => self::CONFIG_BEARER_TOKEN,
                        'required' => true,
                        'desc'     => $this->trans('Merchant token in RENOVAX Payments. Generate it at: Merchants → Edit → API Tokens → Create. Shown only once — copy and paste here without spaces.', array(), 'Modules.Renovaxpayments.Admin')
                            . ' ' . $this->trans('Leave blank to keep the saved one.', array(), 'Modules.Renovaxpayments.Admin'),
                    ),
                    array(
                        'type'     => 'password',
                        'label'    => $this->trans('Webhook Secret', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'     => self::CONFIG_WEBHOOK_SECRET,
                        'required' => true,
                        'desc'     => $this->trans('Merchant HMAC secret (visible on the merchant edit page in RENOVAX Payments). Validates the X-Renovax-Signature header on incoming webhooks.', array(), 'Modules.Renovaxpayments.Admin')
                            . ' ' . $this->trans('Leave blank to keep the saved one.', array(), 'Modules.Renovaxpayments.Admin'),
                    ),
                    array(
                        'type'  => 'html',
                        'label' => $this->trans('Webhook URL', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'  => 'RENOVAX_WEBHOOK_URL_DISPLAY',
                        'html_content' => '<p class="form-control-static">'
                            . $this->trans('Register this URL as the merchant\'s webhook_url in RENOVAX Payments:', array(), 'Modules.Renovaxpayments.Admin')
                            . '<br><code style="user-select:all">' . htmlspecialchars($webhookUrl, ENT_QUOTES, 'UTF-8') . '</code></p>',
                    ),
                    array(
                        'type'     => 'text',
                        'label'    => $this->trans('Invoice TTL (minutes)', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'     => self::CONFIG_INVOICE_TTL_MIN,
                        'required' => true,
                        'desc'     => $this->trans('How long the invoice stays valid before expiring (1–1440). Recommended: 15.', array(), 'Modules.Renovaxpayments.Admin'),
                    ),
                    array(
                        'type'    => 'switch',
                        'label'   => $this->trans('Debug log', array(), 'Modules.Renovaxpayments.Admin'),
                        'name'    => self::CONFIG_DEBUG_LOG,
                        'is_bool' => true,
                        'desc'    => $this->trans('Log API requests and webhook events with the [renovax] prefix.', array(), 'Modules.Renovaxpayments.Admin'),
                        'values'  => array(
                            array('id' => 'active_on',  'value' => 1, 'label' => $this->trans('Enabled',  array(), 'Modules.Renovaxpayments.Admin')),
                            array('id' => 'active_off', 'value' => 0, 'label' => $this->trans('Disabled', array(), 'Modules.Renovaxpayments.Admin')),
                        ),
                    ),
                ),
                'submit' => array(
                    'title' => $this->trans('Save', array(), 'Modules.Renovaxpayments.Admin'),
                    'class' => 'btn btn-default pull-right',
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module                    = $this;
        $helper->name_controller           = $this->name;
        $helper->token                     = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex              = $this->context->link->getAdminLink('AdminModules', false, array(), array('configure' => $this->name));
        $helper->default_form_language     = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang  = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->title                     = $this->displayName;
        $helper->show_toolbar              = false;
        $helper->table                     = $this->table;
        $helper->submit_action             = 'submit_' . $this->name;
        $helper->fields_value = array(
            self::CONFIG_API_BASE_URL    => Configuration::get(self::CONFIG_API_BASE_URL),
            self::CONFIG_BEARER_TOKEN    => Configuration::get(self::CONFIG_BEARER_TOKEN),
            self::CONFIG_WEBHOOK_SECRET  => Configuration::get(self::CONFIG_WEBHOOK_SECRET),
            self::CONFIG_INVOICE_TTL_MIN => Configuration::get(self::CONFIG_INVOICE_TTL_MIN),
            self::CONFIG_DEBUG_LOG       => Configuration::get(self::CONFIG_DEBUG_LOG),
        );

        return $helper->generateForm(array($fields_form));
    }

    /* ---------------------------------------------------------------------
     * Hooks
     * --------------------------------------------------------------------- */
    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return array();
        }

        if (!$this->checkCurrency($params['cart'])) {
            return array();
        }

        $token  = (string) Configuration::get(self::CONFIG_BEARER_TOKEN);
        $secret = (string) Configuration::get(self::CONFIG_WEBHOOK_SECRET);
        if ($token === '' || $secret === '') {
            return array();
        }

        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->trans('Pay with RENOVAX Payments', array(), 'Modules.Renovaxpayments.Shop'))
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true))
            ->setAdditionalInformation($this->trans(
                'Pay with crypto, card or PayPal via RENOVAX Payments. You will be redirected to a secure checkout.',
                array(),
                'Modules.Renovaxpayments.Shop'
            ));

        $iconPath = _PS_MODULE_DIR_ . $this->name . '/views/img/icon.png';
        if (file_exists($iconPath)) {
            $option->setLogo(Media::getMediaPath($iconPath));
        }

        return array($option);
    }

    public function hookDisplayPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }

        $this->context->smarty->assign(array(
            'shop_name'    => $this->context->shop->name,
            'renovax_paid' => (bool) $params['order']->hasBeenPaid(),
        ));

        return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
    }

    public function hookActionOrderSlipAdd($params)
    {
        if (empty($params['order'])) {
            return;
        }

        /** @var Order $order */
        $order = $params['order'];

        if ($order->module !== $this->name) {
            return;
        }

        $invoiceId = $this->getInvoiceIdFromOrder($order);
        if ($invoiceId === '') {
            RenovaxLogger::warning('refund skipped: no invoice id for order ' . (int) $order->id);
            return;
        }

        $form = (array) Tools::getValue('cancel_product', array());
        if (!empty($form['voucher'])) {
            return; // the customer gets a voucher instead of the money
        }

        $slip = isset($params['orderSlipCreated']) ? $params['orderSlipCreated'] : new OrderSlip((int) Db::getInstance()->getValue(
            'SELECT MAX(`id_order_slip`) FROM `' . _DB_PREFIX_ . 'order_slip` WHERE `id_order` = ' . (int) $order->id,
            false
        ));
        $amount = (float) $slip->total_shipping_tax_incl;
        foreach ((array) $params['productList'] as $line) {
            $amount += (float) $line['total_refunded_tax_incl'];
        }
        // Same default as PrestaShop: the initial voucher is not money the customer paid.
        if ((int) (isset($form['voucher_refund_type']) ? $form['voucher_refund_type'] : 1) === 1) {
            $amount -= (float) $order->total_discounts_tax_incl;
        }
        $paid = 0.0;
        foreach ($order->getOrderPayments() as $payment) {
            $paid += (float) $payment->amount;
        }
        $amount = min($amount, $paid);

        // The API refunds in the currency that was received, not in the one of the order.
        $received = self::toReceivedCurrency($amount, $this->getFxRate($invoiceId));

        try {
            if ($received === null) {
                throw new RuntimeException($this->trans('the amount received for this order is not known', array(), 'Modules.Renovaxpayments.Admin'));
            }
            (new RenovaxApiClient())->refundInvoice($invoiceId, $received, 'PrestaShop ' . $order->reference);
            $this->addNote($order, $this->trans(
                'RENOVAX Payments: refund of %amount% %currency% requested (invoice %invoice%).',
                array('%amount%' => number_format($amount, 2, '.', ''), '%currency%' => Currency::getIsoCodeById((int) $order->id_currency), '%invoice%' => $invoiceId),
                'Modules.Renovaxpayments.Admin'
            ));
        } catch (Exception $e) {
            RenovaxLogger::error('refund failed: ' . $e->getMessage(), (int) $order->id);
            $this->addNote($order, $this->trans(
                'RENOVAX Payments: the refund of %amount% %currency% was NOT confirmed. Check it in RENOVAX Payments and do it there if needed (invoice %invoice%): %reason%',
                array('%amount%' => number_format($amount, 2, '.', ''), '%currency%' => Currency::getIsoCodeById((int) $order->id_currency), '%invoice%' => $invoiceId, '%reason%' => Tools::substr($e->getMessage(), 0, 300)),
                'Modules.Renovaxpayments.Admin'
            ));
        }
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * --------------------------------------------------------------------- */
    /** Rounded down, so it never exceeds what was received. Null when it cannot be known. */
    public static function toReceivedCurrency($amount, $fxRate)
    {
        $received = $fxRate > 0 ? floor(round($amount / $fxRate * 100, 4)) / 100 : 0;

        return $received > 0 ? number_format($received, 2, '.', '') : null;
    }

    /** Units of the order currency per unit received; 0 if unknown. */
    private function getFxRate($invoiceId)
    {
        return (float) Db::getInstance()->getValue(
            'SELECT `fx_rate` FROM `' . _DB_PREFIX_ . 'renovax_events` '
            . 'WHERE `invoice_id` = "' . pSQL($invoiceId) . '" AND `fx_rate` IS NOT NULL',
            false
        );
    }

    /** Private order note: unlike Message, it is shown in the order page of every supported version. */
    public function addNote(Order $order, $text)
    {
        $order->note = trim($order->note . "\n" . strip_tags($text));
        Db::getInstance()->update('orders', array('note' => pSQL($order->note)), '`id_order` = ' . (int) $order->id);
    }

    private function checkCurrency(Cart $cart)
    {
        $currency_order    = new Currency((int) $cart->id_currency);
        $currencies_module = $this->getCurrency((int) $cart->id_currency);
        if (!is_array($currencies_module)) {
            return false;
        }
        foreach ($currencies_module as $currency_module) {
            if ((int) $currency_order->id === (int) $currency_module['id_currency']) {
                return true;
            }
        }
        return false;
    }

    /** Signature of the public details link. Not the cart's secure_key, which is the customer's and would be exposed. */
    public static function detailsToken($idCart)
    {
        $secret = defined('_COOKIE_KEY_') ? (string) _COOKIE_KEY_ : '';

        return $idCart > 0 && $secret !== '' ? hash_hmac('sha256', 'renovaxpayments-details|' . (int) $idCart, $secret) : '';
    }

    /** Empty if it would not be a valid order_url: the API would reject the whole invoice. */
    public function detailsUrl($idCart)
    {
        $token = self::detailsToken($idCart);
        if ($token === '') {
            return '';
        }
        $url = (string) $this->context->link->getModuleLink($this->name, 'details', array('id_cart' => (int) $idCart, 'token' => $token), true);

        return strlen($url) <= 2048 && preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    public function getInvoiceIdFromOrder(Order $order)
    {
        $payments = $order->getOrderPayments();
        if (!empty($payments)) {
            foreach ($payments as $p) {
                if (!empty($p->transaction_id)) {
                    return (string) $p->transaction_id;
                }
            }
        }
        $row = Db::getInstance()->getRow(
            'SELECT `invoice_id` FROM `' . _DB_PREFIX_ . 'renovax_events` '
            . 'WHERE `id_order` = ' . (int) $order->id . ' AND `invoice_id` <> "" '
            . 'ORDER BY `received_at` DESC'
        );
        return $row && !empty($row['invoice_id']) ? (string) $row['invoice_id'] : '';
    }
}

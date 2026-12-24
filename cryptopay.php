<?php

if (!defined('_PS_VERSION_'))
    exit;

class Cryptopay extends PaymentModule
{
    const CUSTOM_ID_PREFIX = 'prestashop_order_';
    const LEGACY_ORDER_LIMIT = 'CRYPTOPAY_MODULE_LEGACY_ORDER_LIMIT';

    protected $_html = '';

    private $environment = 'sandbox';
    private $showQrCode = '0';
    private $theme = 'light';
    private $widgetKey = null;
    private $callbackUrl = null;
    private $callbackSecret = null;

    public function __construct()
    {
        $this->name = 'cryptopay';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.1';
        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
        $this->author = 'Cryptopay';
        $this->controllers = array('redirect', 'callback', 'cancel');

        $this->currencies = true;
        $this->currencies_mode = 'checkbox';

        $config = Configuration::getMultiple(array(
            'CRYPTOPAY_MODULE_OS_ENVIRONMENT',
            'CRYPTOPAY_MODULE_OS_WIDGET_KEY',
            'CRYPTOPAY_MODULE_OS_CALLBACK_URL',
            'CRYPTOPAY_MODULE_OS_CALLBACK_SECRET',
            'CRYPTOPAY_MODULE_OS_BUTTON_TITLE',
            'CRYPTOPAY_MODULE_OS_SHOW_QR_CODE',
            'CRYPTOPAY_MODULE_OS_THEME'
        ));

        if (!empty($config['CRYPTOPAY_MODULE_OS_WIDGET_KEY']))
            $this->widgetKey = $config['CRYPTOPAY_MODULE_OS_WIDGET_KEY'];
        if (!empty($config['CRYPTOPAY_MODULE_OS_CALLBACK_SECRET']))
            $this->callbackSecret = $config['CRYPTOPAY_MODULE_OS_CALLBACK_SECRET'];

        if (empty($config['CRYPTOPAY_MODULE_OS_ENVIRONMENT']))
            Configuration::updateValue('CRYPTOPAY_MODULE_OS_ENVIRONMENT', $this -> environment);
        else
            $this->environment = $config['CRYPTOPAY_MODULE_OS_ENVIRONMENT'];

        if (empty($config['CRYPTOPAY_MODULE_OS_SHOW_QR_CODE']))
            Configuration::updateValue('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE', $this -> showQrCode);
        else
            $this->showQrCode = $config['CRYPTOPAY_MODULE_OS_SHOW_QR_CODE'];

        if (empty($config['CRYPTOPAY_MODULE_OS_THEME']))
            Configuration::updateValue('CRYPTOPAY_MODULE_OS_THEME', $this -> theme);
        else
            $this->theme = $config['CRYPTOPAY_MODULE_OS_THEME'];

        if (empty($config['CRYPTOPAY_MODULE_OS_BUTTON_TITLE']))
            Configuration::updateValue('CRYPTOPAY_MODULE_OS_BUTTON_TITLE', 'Cryptopay');

        $this->bootstrap = true;
        parent::__construct();

        $this->displayName = $this->l('Cryptopay');
        $this->description = $this->l('Cryptocurrency payment gateway');
        $this->confirmUninstall = $this->l(
            'This will remove Cryptopay Shopping Cart module from your system! Do you really wish to proceed?'
        );

        if (!count(Currency::checkPaymentCurrencies($this->id))) {
            $this->warning = $this->l('No currency has been set for this module.');
        }

        $message = $this->isValid();
        if ($message !== true) {
            $this->warning = $this->l($message);
        }

        if ($this->id && defined('_PS_ADMIN_DIR_')) {
            $state_warnings = $this->getOrderStateWarnings();
            if ($state_warnings) {
                $this->warning = implode(' ', $state_warnings);
            }
        }
    }

    public function install()
    {
        return parent::install() &&
            $this->registerHook('paymentOptions') &&
            $this->installOrderStates();
    }

    private function installOrderStates()
    {
        $pending_state = $this->getOwnPendingState();

        return $pending_state
            && Configuration::updateValue('CRYPTOPAY_MODULE_OS_PENDING', $pending_state)
            && Configuration::updateValue('CRYPTOPAY_MODULE_OS_COMPLETE', (int) Configuration::get('PS_OS_PAYMENT'))
            && Configuration::updateValue('CRYPTOPAY_MODULE_OS_REFUSE', (int) Configuration::get('PS_OS_ERROR'));
    }

    /**
     * Get the "Awaiting Cryptopay payment" state, create it if needed.
     * It is kept on uninstall because existing orders refer to it.
     *
     * @return int
     */
    public function getOwnPendingState()
    {
        $state_id = (int) Db::getInstance()->getValue(
            'SELECT `id_order_state` FROM `' . _DB_PREFIX_ . 'order_state`
            WHERE `module_name` = \'' . pSQL($this->name) . '\' AND `deleted` = 0 AND `paid` = 0'
        );
        if ($state_id) {
            return $state_id;
        }

        $state = new OrderState();
        $state->name = array();
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = 'Awaiting Cryptopay payment';
        }
        $state->module_name = $this->name;
        $state->color = '#34209E';
        $state->unremovable = true;
        $state->send_email = false;
        $state->invoice = false;
        $state->logable = false;
        $state->delivery = false;
        $state->hidden = false;
        $state->shipped = false;
        $state->paid = false;

        return $state->add() ? (int) $state->id : 0;
    }

    public function orderStateExists($state_id)
    {
        $state = new OrderState((int) $state_id);

        return Validate::isLoadedObject($state) && !$state->deleted;
    }

    /**
     * Problems with the order states chosen in the settings
     *
     * @return string[]
     */
    private function getOrderStateWarnings()
    {
        $warnings = array();

        $pending_id = (int) Configuration::get('CRYPTOPAY_MODULE_OS_PENDING');
        $pending = new OrderState($pending_id);
        if (!$this->orderStateExists($pending_id)) {
            $warnings[] = $this->l('The order status for pending payments does not exist. Choose "Awaiting Cryptopay payment".');
        } elseif ($pending->paid) {
            $warnings[] = $this->l('The order status for pending payments marks orders as paid before the payment is received. Choose "Awaiting Cryptopay payment".');
        }

        $complete_id = (int) Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE');
        $complete = new OrderState($complete_id);
        if (!$this->orderStateExists($complete_id)) {
            $warnings[] = $this->l('The order status for successful payments does not exist, paid orders will not be updated. Choose "Payment accepted".');
        } elseif (!$complete->paid) {
            $warnings[] = $this->l('The order status for successful payments does not mark orders as paid. Choose "Payment accepted".');
        }

        $refuse_id = (int) Configuration::get('CRYPTOPAY_MODULE_OS_REFUSE');
        $refuse = new OrderState($refuse_id);
        if (!$this->orderStateExists($refuse_id)) {
            $warnings[] = $this->l('The order status for refused payments is not set or does not exist. Choose "Payment error".');
        } elseif ($refuse->paid) {
            $warnings[] = $this->l('The order status for refused payments marks orders as paid. Choose "Payment error".');
        }

        return $warnings;
    }

    public function uninstall()
    {
        if (!Configuration::deleteByName('CRYPTOPAY_MODULE_OS_ENVIRONMENT')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_WIDGET_KEY')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_CALLBACK_URL')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_BUTTON_TITLE')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_THEME')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_PENDING')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_COMPLETE')
            || !Configuration::deleteByName('CRYPTOPAY_MODULE_OS_REFUSE')
            || !parent::uninstall())
            return false;
        Configuration::deleteByName(self::LEGACY_ORDER_LIMIT);
        return $this->unregisterHook('paymentOptions') && parent::uninstall();
    }

    /**
     * Order reference sent to Cryptopay. The token makes it impossible to guess
     * the custom_id of somebody else's order.
     */
    public function getCustomId($cart_id)
    {
        return self::CUSTOM_ID_PREFIX . (int) $cart_id . '_' . $this->getCustomIdToken($cart_id);
    }

    private function getCustomIdToken($cart_id)
    {
        return substr(hash_hmac('sha256', self::CUSTOM_ID_PREFIX . (int) $cart_id, _COOKIE_KEY_), 0, 32);
    }

    /**
     * Find orders by custom_id. One cart may be split into several orders.
     *
     * @param mixed $custom_id
     * @param int|null $legacy_customer_id when set, orders with an old custom_id (without a token)
     *                                     are returned only if they belong to this customer
     *
     * @return Order[] empty array if custom_id is invalid or the orders do not belong to this module
     */
    public function getOrdersByCustomId($custom_id, $legacy_customer_id = null)
    {
        $pattern = '/^' . self::CUSTOM_ID_PREFIX . '([1-9][0-9]{0,9})(?:_([0-9a-f]{32}))?$/D';
        if (!is_string($custom_id) || !preg_match($pattern, $custom_id, $matches)) {
            return array();
        }

        $cart_id = (int) $matches[1];
        $is_legacy = !isset($matches[2]);
        if (!$is_legacy && !hash_equals($this->getCustomIdToken($cart_id), $matches[2])) {
            return array();
        }

        $this->lockCart($cart_id);

        $first_order = new Order((int) Order::getIdByCartId($cart_id));
        if (!Validate::isLoadedObject($first_order)) {
            return array();
        }

        $orders = array();
        foreach (Order::getByReference($first_order->reference) as $order) {
            if ((int) $order->id_cart !== $cart_id) {
                continue;
            }
            if ($order->module !== $this->name) {
                return array();
            }
            // custom_id without a token is accepted only for orders placed before the update to 1.0.1
            if ($is_legacy && (int) $order->id > (int) Configuration::get(self::LEGACY_ORDER_LIMIT)) {
                return array();
            }
            if ($is_legacy && $legacy_customer_id !== null && (int) $order->id_customer !== (int) $legacy_customer_id) {
                return array();
            }
            $orders[] = $order;
        }

        return $orders;
    }

    /**
     * Two callbacks may come at the same moment. The second one waits here and then reads
     * the orders already changed by the first one. The lock is released when the request ends.
     */
    private function lockCart($cart_id)
    {
        $name = 'cryptopay_' . md5(_DB_NAME_ . _DB_PREFIX_ . (int) $cart_id);
        if (!Db::getInstance()->getValue('SELECT GET_LOCK(\'' . pSQL($name) . '\', 10)', false)) {
            throw new PrestaShopException('Cryptopay: the order is being updated by another request');
        }
    }

    /**
     * The merchant may move a paid order to the state chosen as pending, it must not become unpaid again
     */
    public function isPending($order)
    {
        return (int) $order->current_state === (int) Configuration::get('CRYPTOPAY_MODULE_OS_PENDING')
            && !$this->wasCompleted($order);
    }

    /**
     * Order::hasBeenPaid() can not be used here: the state chosen as pending may have the "paid" flag
     */
    public function wasCompleted($order)
    {
        $complete_state = (int) Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE');
        return count($order->getHistory((int) $order->id_lang, $complete_state)) > 0;
    }

    public function changeOrderState($order, $state_id)
    {
        // The state for refused payments may be left empty in the settings
        if (!(int) $state_id) {
            return;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) $state_id, (int) $order->id);
        if (!$history->save()) {
            throw new PrestaShopException('Cryptopay: the order history was not saved');
        }
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return;
        }

        if (!$this->checkCurrency($params['cart'])) {
            return;
        }

        $payment_options = [
            $this->getExternalPaymentOption()
        ];
        return $payment_options;
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);

        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }
        return false;
    }

    public function getExternalPaymentOption()
    {
        $externalOption = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $externalOption->setCallToActionText(Configuration::get('CRYPTOPAY_MODULE_OS_BUTTON_TITLE'))
            ->setAction(
                $this->context->link->getModuleLink(
                    $this->name,
                    'redirect',
                    array(),
                    true
                )
            );

        return $externalOption;
    }

    protected function generateForm()
    {
        $months = [];
        for ($i = 1; $i <= 12; $i++) {
            $months[] = sprintf("%02d", $i);
        }

        $years = [];
        for ($i = 0; $i <= 10; $i++) {
            $years[] = date('Y', strtotime('+' . $i . ' years'));
        }

        $this->context->smarty->assign([
            'action' => $this->context->link->getModuleLink($this->name, 'validation', array(), true),
            'months' => $months,
            'years' => $years,
        ]);

        return $this->context->smarty->fetch('module:paymentexample/views/templates/front/payment_form.tpl');
    }

    public function getContent()
    {
        /**
         * If values have been submitted in the form, process.
         */
        if (((bool)Tools::isSubmit('moduleCryptopaySubmit')) == true) {
            $this->postProcess();
        }

        $this->context->smarty->assign('module_dir', $this->_path);
        $output = '';
        foreach ($this->getOrderStateWarnings() as $warning) {
            $output .= $this->displayWarning($warning);
        }
        $output .= $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');
        return ($output . $this->displayForm());
    }

    /**
     * Save form data.
     */
    protected function postProcess()
    {
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_ENVIRONMENT', Tools::getValue('CRYPTOPAY_MODULE_OS_ENVIRONMENT'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_WIDGET_KEY', Tools::getValue('CRYPTOPAY_MODULE_OS_WIDGET_KEY'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_CALLBACK_URL', Tools::getValue('CRYPTOPAY_MODULE_OS_CALLBACK_URL'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET', Tools::getValue('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_BUTTON_TITLE', Tools::getValue('CRYPTOPAY_MODULE_OS_BUTTON_TITLE'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE', Tools::getValue('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_THEME', Tools::getValue('CRYPTOPAY_MODULE_OS_THEME'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_PENDING', Tools::getValue('CRYPTOPAY_MODULE_OS_PENDING'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_COMPLETE', Tools::getValue('CRYPTOPAY_MODULE_OS_COMPLETE'));
        Configuration::updateValue('CRYPTOPAY_MODULE_OS_REFUSE', Tools::getValue('CRYPTOPAY_MODULE_OS_REFUSE'));
    }

    private function displayForm()
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->table = $this->table;
        $helper->name_controller = $this->name;
        $helper->identifier = $this->identifier;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);
        $helper->title = $this->displayName;
        $helper->show_toolbar = true;
        $helper->toolbar_scroll = true;
        $helper->submit_action = 'moduleCryptopaySubmit';
        $helper->toolbar_btn = array(
            'back' => array(
                'href' => AdminController::$currentIndex . '&token='.Tools::getAdminTokenLite('AdminModules'),
                'desc' => $this->l('Back')
            )
        );
        $helper->fields_value = $this->readConfiguration();
        return $helper->generateForm($this->getFormArray());
    }

    private function getFormArray()
    {
        $account_url = Configuration::get('CRYPTOPAY_MODULE_OS_ENVIRONMENT') == 'sandbox'
            ? 'https://business-sandbox.cryptopay.me'
            : 'https://business.cryptopay.me';

        $generic_inputs = array(
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'name' => 'CRYPTOPAY_MODULE_OS_ENVIRONMENT',
                'label' => $this->l('Environment'),
                'hint' => 'You can use Sandbox environment for testing',
                'options' => array(
                    'query' => array(
                        array(
                            'id_cryptopay_module_mode' => 'sandbox',
                            'name' => $this->l('Sandbox')
                        ),
                        array(
                            'id_cryptopay_module_mode' => 'production',
                            'name' => $this->l('Production')
                        )
                    ),
                    'id' => 'id_cryptopay_module_mode',
                    'name' => 'name'
                )
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'text',
                'name' => 'CRYPTOPAY_MODULE_OS_WIDGET_KEY',
                'label' => $this->l('Widget key'),
                'desc' => 'Copy it from <a href="' . $account_url . '/app/integration" target="_blank">Developers -&gt; Integration</a> in your Cryptopay account, the Online checkout section',
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'text',
                'name' => 'CRYPTOPAY_MODULE_OS_CALLBACK_URL',
                'disabled' => true,
                'label' => $this->l('Callback url'),
                'desc' => '1. <a href="' . $account_url . '" target="_blank">Log in</a> to your Cryptopay account'
                    . '<br/>'
                    . '2. Then go to <a href="' . $account_url . '/app/callbacks" target="_blank">Developers -&gt; Callbacks</a> and save '
                    . $this->context->link->getModuleLink('cryptopay', 'callback', array('action' => 'progress'))
                    . ' in the Callback URL field'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'text',
                'name' => 'CRYPTOPAY_MODULE_OS_CALLBACK_SECRET',
                'label' => $this->l('Callback secret'),
                'desc' => 'Copy the Callback shared secret from <a href="' . $account_url . '/app/callbacks" target="_blank">Developers -&gt; Callbacks</a> in your Cryptopay account',
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'text',
                'name' => 'CRYPTOPAY_MODULE_OS_BUTTON_TITLE',
                'label' => $this->l('Title'),
                'hint' => 'This controls the title which the user sees during checkout'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'name' => 'CRYPTOPAY_MODULE_OS_SHOW_QR_CODE',
                'label' => $this->l('Show QR code'),
                'options' => array(
                    'query' => array(
                        array(
                            'id_cryptopay_module_qr' => '0',
                            'name' => $this->l('No')
                        ),
                        array(
                            'id_cryptopay_module_qr' => '1',
                            'name' => $this->l('Yes')
                        )
                    ),
                    'id' => 'id_cryptopay_module_qr',
                    'name' => 'name'
                ),
                'hint' => 'Select \'Yes\' to open the QR code on the page'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'prefix' => '<i class="icon icon-tag"></i>',
                'name' => 'CRYPTOPAY_MODULE_OS_THEME',
                'label' => $this->l('Theme'),
                'options' => array(
                    'query' => array(
                        array(
                            'id_cryptopay_module_theme' => 'dark',
                            'name' => $this->l('Dark')
                        ),
                        array(
                            'id_cryptopay_module_theme' => 'light',
                            'name' => $this->l('Light')
                        )
                    ),
                    'id' => 'id_cryptopay_module_theme',
                    'name' => 'name'
                ),
                'hint' => 'To control the color design of the payment page'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'prefix' => '<i class="icon icon-tag"></i>',
                'name' => 'CRYPTOPAY_MODULE_OS_PENDING',
                'label' => $this->l('Order status for pending payments'),
                'options' => array(
                    'query' => OrderState::getOrderStates((int)Configuration::get('PS_LANG_DEFAULT')),
                    'id' => 'id_order_state',
                    'name' => 'name'
                ),
                'hint' => 'Order status after redirect to payment page'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'prefix' => '<i class="icon icon-tag"></i>',
                'name' => 'CRYPTOPAY_MODULE_OS_COMPLETE',
                'label' => $this->l('Order status for successful payments'),
                'options' => array(
                    'query' => OrderState::getOrderStates((int)Configuration::get('PS_LANG_DEFAULT')),
                    'id' => 'id_order_state',
                    'name' => 'name'
                ),
                'hint' => 'Order status after successful payment'
            ),
            array(
                'col' => 3,
                'tab' => 'general',
                'type' => 'select',
                'prefix' => '<i class="icon icon-tag"></i>',
                'name' => 'CRYPTOPAY_MODULE_OS_REFUSE',
                'label' => $this->l('Order status for refused payments'),
                'options' => array(
                    'query' => array_merge(
                        array(
                            array(
                                'id_order_state' => 0,
                                'id_lang' => (int)Configuration::get('PS_LANG_DEFAULT'),
                                'name' => '')
                        ),
                        OrderState::getOrderStates((int)Configuration::get('PS_LANG_DEFAULT'))
                    ),
                    'id' => 'id_order_state',
                    'name' => 'name'
                ),
                'hint' => 'Order status after unsuccessful payment'
            )
        );

        $form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Configuration'),
                    'icon' => 'icon-cogs'
                ),
                'tabs' => array(
                    'general' => $this->l("General"),
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                    'class' => 'btn btn-default pull-right'
                ),
            )
        );

        foreach ($generic_inputs as $v) {
            $form['form']['input'][] = $v;
        }

        return array($form);
    }

    private function isValid()
    {
        if (!function_exists('curl_version')) {
            return 'CURL PHP extension must be installed and enabled before using this module.';
        } elseif (($this->widgetKey == '') or ($this->callbackSecret == '') or ($this->callbackUrl == '')) {
            return 'Your Cryptopay Shopping Cart details must be configured before using this module.';
        }
        return true;
    }

    private function readConfiguration()
    {
        return array(
            'CRYPTOPAY_MODULE_OS_ENVIRONMENT' => Tools::getValue('CRYPTOPAY_MODULE_OS_ENVIRONMENT', Configuration::get('CRYPTOPAY_MODULE_OS_ENVIRONMENT')),
            'CRYPTOPAY_MODULE_OS_WIDGET_KEY' => Tools::getValue('CRYPTOPAY_MODULE_OS_WIDGET_KEY', Configuration::get('CRYPTOPAY_MODULE_OS_WIDGET_KEY')),
            'CRYPTOPAY_MODULE_OS_CALLBACK_URL' => $this->context->link->getModuleLink('cryptopay', 'callback', array('action' => 'progress')),
            'CRYPTOPAY_MODULE_OS_CALLBACK_SECRET' => Tools::getValue('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET', Configuration::get('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET')),
            'CRYPTOPAY_MODULE_OS_BUTTON_TITLE' => Tools::getValue('CRYPTOPAY_MODULE_OS_BUTTON_TITLE', Configuration::get('CRYPTOPAY_MODULE_OS_BUTTON_TITLE')),
            'CRYPTOPAY_MODULE_OS_SHOW_QR_CODE' => Tools::getValue('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE', Configuration::get('CRYPTOPAY_MODULE_OS_SHOW_QR_CODE')),
            'CRYPTOPAY_MODULE_OS_THEME' => Tools::getValue('CRYPTOPAY_MODULE_OS_THEME', Configuration::get('CRYPTOPAY_MODULE_OS_THEME')),
            'CRYPTOPAY_MODULE_OS_PENDING' => Tools::getValue('CRYPTOPAY_MODULE_OS_PENDING', Configuration::get('CRYPTOPAY_MODULE_OS_PENDING')),
            'CRYPTOPAY_MODULE_OS_COMPLETE' => Tools::getValue('CRYPTOPAY_MODULE_OS_COMPLETE', Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE')),
            'CRYPTOPAY_MODULE_OS_REFUSE' => Tools::getValue('CRYPTOPAY_MODULE_OS_REFUSE', Configuration::get('CRYPTOPAY_MODULE_OS_REFUSE')),
        );
    }
}

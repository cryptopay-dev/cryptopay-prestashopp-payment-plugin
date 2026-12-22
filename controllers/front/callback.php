<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class CryptopayCallbackModuleFrontController extends ModuleFrontController
{
    public $display_column_left = false;
    public $display_column_right = false;
    public $display_header = false;
    public $display_footer = false;
    public $ssl = true;

    /**
     * @see FrontController::postProcess()
     */
    public function postProcess()
    {
        try {
            $request = file_get_contents('php://input');
            $signature = isset($_SERVER['HTTP_X_CRYPTOPAY_SIGNATURE']) ? $_SERVER['HTTP_X_CRYPTOPAY_SIGNATURE'] : '';

            if (!$this->validateCallback($request, $signature)) {
                $this->respond('Webhook validation failed.', 403);
            }

            $body = json_decode($request, true);

            if (!isset($body['type']) || $body['type'] !== 'Invoice') {
                $this->respond('It is not Invoice');
            }

            if (!isset($body['data']['custom_id'], $body['data']['status'])) {
                $this->respond('Order not found');
            }

            $data = $body['data'];
            $orders = $this->module->getOrdersByCustomId($data['custom_id']);
            if (!$orders) {
                $this->respond('Order not found');
            }

            $this->respond($this->updateOrders($orders, $data));
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Cryptopay callback error: ' . $e->getMessage(), 3);
            $this->respond('Webhook receive error.', 500);
        }
    }

    private function updateOrders($orders, $data)
    {
        $is_overpaid = isset($data['status_context']) && $data['status_context'] === 'overpaid';

        if ($data['status'] === 'completed' || $data['status'] === 'unresolved' && $is_overpaid) {
            if (!$this->validateAmount($orders, $data)) {
                $this->rejectAmount($orders, $data);
                return '*invalid amount*';
            }
            foreach ($orders as $order) {
                if (!$this->wasCompleted($order)) {
                    $this->module->changeOrderState($order, Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE'));
                }
            }
            return '*completed*';
        }

        if ($data['status'] === 'refunded') {
            $refuse_state = (int) Configuration::get('CRYPTOPAY_MODULE_OS_REFUSE');
            foreach ($orders as $order) {
                if ((int) $order->current_state !== $refuse_state) {
                    $this->module->changeOrderState($order, $refuse_state);
                }
            }
            return '*refunded*';
        }

        if ($data['status'] === 'cancelled' || $data['status'] === 'unresolved') {
            $this->refusePending($orders);
            return '*cancelled*';
        }

        // "new" needs no action: the order gets the pending state when it is placed
        return '*ignored*';
    }

    /**
     * The invoice amount comes from the buyer's browser, so it must be compared with the order
     */
    private function validateAmount($orders, $data)
    {
        if (!isset($data['price_amount'], $data['price_currency']) || !is_numeric($data['price_amount'])) {
            return false;
        }

        $total = 0;
        foreach ($orders as $order) {
            $currency = new Currency((int) $order->id_currency);
            if ($currency->iso_code !== $data['price_currency']) {
                return false;
            }
            $total += (float) $order->total_paid;
        }

        // The same rounding as in the redirect controller
        $expected = (float) number_format($total, 2, '.', '');
        return $expected <= (float) $data['price_amount'] + 0.000001;
    }

    private function rejectAmount($orders, $data)
    {
        PrestaShopLogger::addLog(
            sprintf(
                'Cryptopay: invoice amount %s %s does not match the order, check the payment manually',
                isset($data['price_amount']) ? (float) $data['price_amount'] : '-',
                isset($data['price_currency']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $data['price_currency']) : '-'
            ),
            3,
            null,
            'Order',
            (int) $orders[0]->id,
            true
        );
        $this->refusePending($orders);
    }

    private function refusePending($orders)
    {
        foreach ($orders as $order) {
            if ($this->module->isPending($order)) {
                $this->module->changeOrderState($order, Configuration::get('CRYPTOPAY_MODULE_OS_REFUSE'));
            }
        }
    }

    /**
     * Order::hasBeenPaid() can not be used here: the state chosen as pending may have the "paid" flag
     */
    private function wasCompleted($order)
    {
        $complete_state = (int) Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE');
        return count($order->getHistory((int) $order->id_lang, $complete_state)) > 0;
    }

    /**
     * Validate the callback request
     */
    private function validateCallback($body, $signature)
    {
        $callbackSecret = (string) Configuration::get('CRYPTOPAY_MODULE_OS_CALLBACK_SECRET');
        if (trim($callbackSecret) === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $body, $callbackSecret);
        return hash_equals($expected, (string) $signature);
    }

    private function respond($message, $code = 200)
    {
        http_response_code($code);
        exit($message);
    }
}

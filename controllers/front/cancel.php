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

class CryptopayCancelModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    /**
     * @see FrontController::initContent()
     */
    public function initContent() {
        parent::initContent();

        $orders = $this->module->getOrdersByCustomId(
            Tools::getValue('customId'),
            (int) $this->context->customer->id
        );
        if (!$orders) {
            Tools::redirect('index.php?controller=history');
            return;
        }

        foreach ($orders as $order) {
            // A paid or already processed order must not be cancelled by a link
            if ($this->module->isPending($order)) {
                $this->module->changeOrderState($order, Configuration::get('PS_OS_CANCELED'));
            }
        }

        Tools::redirect(
            $this->context->link->getPageLink('order-detail', true, null, 'id_order=' . (int) $orders[0]->id)
        );
    }
}

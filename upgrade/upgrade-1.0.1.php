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

/**
 * - Orders placed before this update were sent to Cryptopay with a custom_id without a token.
 *   Remember the last of them, so that their callbacks are still accepted.
 * - Add the "Awaiting Cryptopay payment" state. The chosen states are not changed, the settings page
 *   shows a warning if they are unsafe. Only a non-existent state for paid orders is replaced:
 *   1.0.0 used 25 by default, which does not exist in a standard shop.
 */
function upgrade_module_1_0_1($module)
{
    $last_order_id = (int) Db::getInstance()->getValue('SELECT MAX(`id_order`) FROM `' . _DB_PREFIX_ . 'orders`');

    if (!Configuration::updateGlobalValue(Cryptopay::LEGACY_ORDER_LIMIT, $last_order_id)
        || !$module->getOwnPendingState()) {
        return false;
    }

    if (!$module->orderStateExists(Configuration::get('CRYPTOPAY_MODULE_OS_COMPLETE'))) {
        return Configuration::updateValue('CRYPTOPAY_MODULE_OS_COMPLETE', (int) Configuration::get('PS_OS_PAYMENT'));
    }

    return true;
}

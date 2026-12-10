<?php
/**
 * Copyright since 2022 Younited Credit
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to tech@202-ecommerce.com so we can send you a copy immediately.
 *
 * @author	 202 ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 Younited Credit
 * @license   https://opensource.org/licenses/AFL-3.0  Academic Free License (AFL 3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A webhook secret must never be a publicly known value (SEC-07, SEC-23): any webhook secret equal to one of
 * Younitedpay::KNOWN_WEBHOOK_SECRETS is emptied (every shop, group and global value);
 * the back office then warns the merchant until a real secret is entered.
 *
 * A refund is only possible on an executed payment (SEC-16): the hook refusing it before the credit slip is
 * created is registered.
 *
 * @param YounitedPay $module
 *
 * @return bool
 */
function upgrade_module_2_4_1($module)
{
    $knownSecrets = array_map('pSQL', Younitedpay::KNOWN_WEBHOOK_SECRETS);

    $result = Db::getInstance()->execute(
        'UPDATE `' . _DB_PREFIX_ . 'configuration`
        SET `value` = \'\', `date_upd` = NOW()
        WHERE `name` LIKE \'' . pSQL(Younitedpay::WEBHOOK_SECRET) . '%\'
        AND `value` IN (\'' . implode('\', \'', $knownSecrets) . '\')'
    );

    // Reload the values cached by Configuration during this request
    Configuration::loadConfiguration();

    $hookRegistered = (bool) $module->registerHook('actionBeforeUpdateCancelProductFormHandler');

    return (bool) $result && $hookRegistered;
}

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

namespace YounitedpayAddon\Hook;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Context;
use Shop;
use Younitedpay;
use YounitedpayAddon\API\YounitedClient;
use YounitedpayClasslib\Hook\AbstractHook;

class CommonHook extends AbstractHook
{
    const AVAILABLE_HOOKS = [
        'actionFrontControllerSetMedia',
        'actionAdminControllerSetMedia',
    ];

    public function actionAdminControllerSetMedia($params)
    {
        if (\Tools::getValue('ajax') !== false) {
            return;
        }

        /** @var \AdminController $controller */
        $controller = Context::getContext()->controller;
        if ($controller->controller_name === 'AdminOrders') {
            $controller->addJS(_PS_MODULE_DIR_ . $this->module->name . '/views/js/admin.js');
            \Media::addJsDef([
                'younitedpay' => [
                    'translations' => [
                        'slip_refund' => $this->l('Generate a Credit Slip must be selected to refund with Younited Pay'),
                        'title_slip_refund' => $this->l('Refund with Younited Pay'),
                    ],
                ],
            ]);
        }

        foreach (Shop::getShops() as $oneShop) {
            $idShop = (int) $oneShop['id_shop'];
            if ($this->isModuleEnabledForShop($idShop) === false) {
                continue;
            }
            $hasCredentials = false;
            $shopCodeNotSet = true;
            $countriesWithoutSecret = [];
            foreach (Younitedpay::AVAILABLE_COUNTRIES as $country) {
                $client = new YounitedClient($idShop, Context::getContext()->language->id, [], $country);

                if ($client->isCrendentialsSet() === false) {
                    continue;
                }
                $hasCredentials = true;

                $isProductionMode = (bool) Configuration::get(Younitedpay::PRODUCTION_MODE . '_' . $country, null, null, $idShop);
                $shopCode = Configuration::get(Younitedpay::SHOP_CODE . '_' . $country, null, null, $idShop);
                $shopCodeProduction = Configuration::get(Younitedpay::SHOP_CODE_PRODUCTION . '_' . $country, null, null, $idShop);

                if ($shopCodeNotSet === true) {
                    $shopCodeNotSet = $isProductionMode === false ? empty($shopCode) : empty($shopCodeProduction);
                }

                $webHookSecret = Configuration::get(
                    Younitedpay::WEBHOOK_SECRET . ($isProductionMode === true ? '_PRODUCTION' : '') . '_' . $country,
                    null,
                    null,
                    $idShop
                );
                if (Younitedpay::isWebhookSecretUsable($webHookSecret) === false) {
                    $countriesWithoutSecret[] = $country;
                }
            }
            if ($hasCredentials === true && $shopCodeNotSet === true) {
                $controller->warnings[] = $this->l('Younited Pay Module - Warning - No shop code selected - Please configure your Shop code for Shop N°') . $idShop;
            }
            if (empty($countriesWithoutSecret) === false) {
                $controller->warnings[] = sprintf(
                    $this->l('Younited Pay Module - Warning - No valid webhook secret for %s on Shop N°%s - Order statuses are not updated by Younited until you enter the webhook secret of your Younited Pay account'),
                    implode(', ', $countriesWithoutSecret),
                    $idShop
                );
            }
        }
    }

    /**
     * The module can be disabled on some shops of a multistore: no configuration warning for them.
     *
     * @param int $idShop
     *
     * @return bool
     */
    private function isModuleEnabledForShop($idShop)
    {
        $query = new \DbQuery();
        $query->select('1');
        $query->from('module_shop');
        $query->where('id_module = ' . (int) $this->module->id);
        $query->where('id_shop = ' . (int) $idShop);

        return (bool) \Db::getInstance()->getValue($query);
    }

    public function actionFrontControllerSetMedia($params)
    {
        $controller = Context::getContext()->controller;
        $this->registerMedia($controller);
        switch (true) {
            case $controller instanceof \ProductController:
            case $controller instanceof \CartController:
                $frontModuleLink = Context::getContext()->link->getModuleLink(
                    $this->module->name,
                    'product'
                );
                \Media::addJsDef([
                    'younitedpay' => [
                        'url_product' => $frontModuleLink,
                        'hook_product' => \Configuration::get(Younitedpay::FRONT_HOOK),
                        'type' => $controller instanceof \CartController ? 'cart' : 'product',
                        'id_product' => (int) \Tools::getValue('id_product'),
                    ],
                ]);
                break;
            case $controller instanceof \OrderController:
            case $controller instanceof \TheCheckoutModuleFrontController:
            case class_exists('StEasyCheckoutDefaultModuleFrontController', false)
                && $controller instanceof \StEasyCheckoutDefaultModuleFrontController:
            case $controller instanceof \OnePageCheckoutPSPaymentModuleFrontController:
                $invoiceAddress = new \Address(Context::getContext()->cart->id_address_invoice);
                $langId = Context::getContext()->language->id;
                if (\Validate::isLoadedObject($invoiceAddress) === true) {
                    $countryIsoCode = (new \Country($invoiceAddress->id_country))->iso_code;
                    $langId = \Language::getIdByIso(strtolower($countryIsoCode));
                }
                $frontModuleLink = Context::getContext()->link->getModuleLink(
                    $this->module->name,
                    'product'
                );
                \Media::addJsDef([
                    'younitedpay' => [
                        'url_product' => $frontModuleLink,
                        'hook_product' => \Configuration::get(Younitedpay::FRONT_HOOK),
                        'type' => 'cart',
                        'id_product' => (int) \Tools::getValue('id_product'),
                        'id_lang' => $langId,
                    ],
                ]);
        }
    }

    protected function registerMedia(\FrontController $controller)
    {
        $controller->registerJavascript(
            'younitedpay-main',
            'modules/' . $this->module->name . '/views/js/front/front.js',
            [
                'priority' => 500,
            ]
        );
        $controller->registerStylesheet(
            'younitedpay-main',
            'modules/' . $this->module->name . '/views/css/front.css',
            [
                'priority' => 500,
            ]
        );
    }
}

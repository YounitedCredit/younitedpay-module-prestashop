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

use YounitedpayAddon\Service\ProductService;
use YounitedpayAddon\Utils\ServiceContainer;

class YounitedpayProductModuleFrontController extends ModuleFrontController
{
    /** @var \PaymentModule */
    public $module;

    public function initContent()
    {
        $context = \Context::getContext();

        $idLang = (int) Tools::getValue('id_lang', null);
        $idProduct = (int) Tools::getValue('id_product');
        $idAttribute = (int) Tools::getValue('id_attribute', null);
        $idAttribute = $idAttribute > 0 ? $idAttribute : null;

        $product = new \Product($idProduct);
        $qty = (int) \Tools::getValue('qty', 1);
        if (ProductService::isWidgetQuantityAllowed($qty) === false) {
            // Every quantity is a new amount, so a new API call (SEC-06): no widget out of bounds
            $this->endResponse(json_encode(['content' => '', 'number_offers' => 0]));
        }
        $price = $product->getPrice(true, $idAttribute) * $qty;

        if (Tools::getValue('type') === 'cart') {
            $price = Context::getContext()->cart->getOrderTotal();
        }

        /** @var ProductService $productservice */
        $productservice = ServiceContainer::getInstance()->get(ProductService::class);

        $templateCredit = $productservice->getBestPrice($price, 'widget', $idLang);

        $frontModuleLink = $context->link->getModuleLink(
            $this->module->name,
            'younitedpayproduct'
        );

        $totalOffers = $templateCredit['offers'];

        $numberOffers = empty($totalOffers) === false && is_array($totalOffers) ? count($totalOffers) - 1 : 0;

        $context->smarty->assign(
            [
                'younited_hook' => 'ajax-refresh-product',
                'credit_template' => $templateCredit['template'],
                'product_url' => $frontModuleLink,
                'product_price' => $price,
                'product_offers_total' => empty($totalOffers) === false && is_array($totalOffers)
                    ? count($totalOffers) - 1
                    : 0,
            ]
        );

        $this->endResponse(json_encode([
            'content' => $templateCredit['template'],
            'number_offers' => $numberOffers,
        ]));
    }

    private function endResponse($message)
    {
        if (version_compare(_PS_VERSION_, '1.7.5', '>=')) {
            $this->ajaxRender($message);
            exit;
        } else {
            $this->ajaxDie($message);
        }
    }
}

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

use YounitedpayAddon\Service\PaymentService;
use YounitedpayAddon\Service\ProductService;
use YounitedpayAddon\Utils\ServiceContainer;

class YounitedpayPaymentModuleFrontController extends ModuleFrontController
{
    /** @var \PaymentModule */
    public $module;

    /** Payment types a request may select (SEC-01) */
    const ALLOWED_TYPES = ['PersonalLoan', 'SplitPayment'];

    public function initContent()
    {
        /** @var PaymentService $paymentService */
        $paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        // Maturity and type must be those of an offer proposed for this cart (merchant configuration + API)
        $offer = $this->getRequestedOffer();
        if ($offer === null) {
            $paymentService->logError(
                json_encode([
                    'cart' => (int) $this->context->cart->id,
                    'maturity' => (int) Tools::getValue('maturity'),
                    // Only an allowlisted value is written to the log, never the raw request value (SEC-35)
                    'type' => $this->getRequestedType() !== null ? $this->getRequestedType() : 'not allowed',
                    'down_payment' => Tools::getValue('down_payment') !== false,
                ]),
                'Payment refused: offer not proposed'
            );
            $this->errors[] = $this->l('This payment option is not available for your cart.', 'payment');
            $this->redirectPayment();
        }

        $maturity = (int) $offer['maturity'];
        if ((float) $offer['down_payment_amount'] > 0) {
            // The offer counts the down payment as one installment, the API does not
            --$maturity;
        }
        $type = (string) $offer['type'];

        try {
            // Amount and currency are taken from the cart by the service, never from the request
            $response = $paymentService->createContract($maturity, $type);
        } catch (\Exception $ex) {
            $response = [
                'response' => $ex->getMessage(),
                'success' => false,
            ];
            $paymentService->logError($ex->getMessage(), 'Payment error');
            $paymentService->logError($ex->getTraceAsString(), 'Payment error');
        }

        if ($response['success'] === true) {
            $this->redirect_after = $response['url'];
            $this->redirect();
        }

        $this->errors[] = $this->l('Error during payment, please try again.', 'payment');
        if (isset($response['errors']) && is_array($response['errors'])) {
            // Raw API validation errors stay in the logs; the customer only gets messages written for them (SEC-17)
            $paymentService->logError(json_encode($response['errors']), 'Payment refused by the API');
            if (isset($response['errors']['CustomerInformation.BirthDate'])) {
                $this->errors[] = $this->l('The birth date is not valid. Must be at least 18 years old and at most 80 years old.', 'payment');
            }
        }

        $this->redirectPayment();
    }

    /**
     * @return array|null The offer proposed at checkout matching maturity / type / down_payment of the request
     */
    protected function getRequestedOffer()
    {
        $type = $this->getRequestedType();
        if ($type === null) {
            return null;
        }

        $cart = $this->context->cart;
        if (Validate::isLoadedObject($cart) === false) {
            return null;
        }

        // Same language (country credentials) and amount as the payment option (HookPayment::paymentOptions)
        $invoiceAddress = new Address((int) $cart->id_address_invoice);
        if (Validate::isLoadedObject($invoiceAddress) === false) {
            return null;
        }
        $country = new Country((int) $invoiceAddress->id_country);
        $idLang = (int) Language::getIdByIso($country->iso_code);

        /** @var ProductService $productService */
        $productService = ServiceContainer::getInstance()->get(ProductService::class);

        return $productService->findCheckoutOffer(
            (float) $cart->getOrderTotal(),
            $idLang,
            (int) Tools::getValue('maturity'),
            $type,
            Tools::getValue('down_payment') !== false
        );
    }

    /**
     * @return string|null Payment type of the request, null when it is not one of ALLOWED_TYPES
     */
    protected function getRequestedType()
    {
        $type = Tools::getValue('type', 'PersonalLoan');

        return is_string($type) === true && in_array($type, self::ALLOWED_TYPES, true) === true ? $type : null;
    }

    protected function redirectPayment()
    {
        $orderUrl = Context::getContext()->link->getPageLink(
            'order',
            null,
            null,
            [
                'step' => 4,
            ]
        );
        $this->redirectWithNotifications($orderUrl);
    }
}

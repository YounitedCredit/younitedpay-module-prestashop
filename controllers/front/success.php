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

use YounitedpayAddon\Service\LoggerService;
use YounitedpayAddon\Service\PaymentService;
use YounitedpayAddon\Utils\ServiceContainer;

class YounitedpaySuccessModuleFrontController extends ModuleFrontController
{
    /** @var \PaymentModule */
    public $module;

    /** @var LoggerService */
    private $loggerService;

    /**
     * Customer of the visitor's cookie (0 when anonymous). Read before PaymentModule::validateOrder(),
     * which replaces the context customer with the cart's customer.
     *
     * @var int
     */
    protected $visitorCustomerId = 0;

    /** Prevent init content from Front Controller (case cart created by webhook) */
    public function init()
    {
    }

    public function initContent()
    {
        $this->loggerService = ServiceContainer::getInstance()->get(LoggerService::class);
        $this->visitorCustomerId = (int) Context::getContext()->customer->id;

        $orderUrl = Context::getContext()->link->getPageLink(
            'order',
            null,
            null,
            [
                'step' => 1,
            ]
        );
        $idCartYounited = Tools::getValue('id_cart');

        $cart = new Cart($idCartYounited);

        /** @var PaymentService $paymentService */
        $paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        if (
            Validate::isLoadedObject($cart) === false || $this->module->active == 0 || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0 || $cart->id_customer == 0
        ) {
            $this->errors[] = $this->l('Error with the cart. Please refresh your page.', 'success');
            $paymentService->logError(
                json_encode([
                'isCartLoaded' => Validate::isLoadedObject($cart) === false,
                'isModuleActive' => $this->module->active,
                'idAddressDelivery' => $cart->id_address_delivery,
                'idAddressInvoice' => $cart->id_address_invoice,
                'idCustomer' => $cart->id_customer,
                ]),
                'Error comparing cart while payment'
            );
            $this->redirectWithNotificationsAction(
                $orderUrl,
                'Error with the cart. Please refresh your page.'
            );
        }

        $customer = new Customer($cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            $this->errors[] = $this->l('Error with the customer. Please verify your order.', 'success');
            $paymentService->logError(
                json_encode([
                    'isCustomerLoaded' => Validate::isLoadedObject($customer),
                ]),
                'Error loading Customer'
            );
            $this->redirectWithNotificationsAction(
                $orderUrl,
                'Error with the customer. Please verify your order.'
            );
        }

        if ($cart->orderExists() === true) {
            $this->redirectToOrder($cart, $customer);
        }

        parent::init();

        $amoutCreditRequested = $paymentService->getCreditRequestedAmount($cart);
        if ($amoutCreditRequested === false) {
            $this->errors[] = $this->l(
                'Error: impossible to retrieve amount of payment done on Younited Pay',
                'success'
            );
            $paymentService->logError(
                'Impossible to retrieve amount of payment done on Younited Pay',
                'Error Payment amount'
            );
            $this->redirectWithNotificationsAction(
                $orderUrl,
                'Error: impossible to retrieve amount of payment done on Younited Pay'
            );
        }

        // The API amount is in EUR: a cart switched to another currency must not be compared with it
        if ($paymentService->isCurrencyAllowed($cart) === false) {
            $this->errors[] = $this->l('Not available in this currency (only EUR)', 'success');
            $paymentService->logError('Cart ' . (int) $cart->id . ' is not in an allowed currency', 'Error Cart currency');
            $this->redirectWithNotificationsAction($orderUrl, 'Cart currency not allowed');
        }

        $amountCart = $cart->getOrderTotal(true, \Cart::BOTH);
        if (abs($amoutCreditRequested - $amountCart) > 0.5) {
            $this->errors[] = $this->l(
                'Error: the amount of the contract is different than the total of the cart',
                'success'
            );
            $errorCart = sprintf($this->l('Cart: %s€ - Contract: %s€', 'success'), $amountCart, $amoutCreditRequested);
            $this->errors[] = $errorCart;
            $paymentService->logError(
                'The amount of the contract is different than the total of the cart',
                'Error Cart amount'
            );
            $this->redirectWithNotificationsAction(
                $orderUrl,
                'Error: the amount of the contract is different than the total of the cart'
            );
        }
        parent::initContent();

        try {
            if (Tools::getValue('granted') !== false) {
                if ((bool) Configuration::get(Younitedpay::WEBHOOK_ORDERS, null, null, null, false) === false) {
                    $this->log('WebHook', 'Webhook will not create order.');
                    $this->endResponse('[success]');
                } else {
                    $this->log('WebHook', 'Webhook will create order.');
                }
            }

            $orderCreated = $paymentService->validateOrder($cart, $customer, $amoutCreditRequested);
        } catch (Exception $ex) {
            $paymentService->logError(
                json_encode([
                'message' => $ex->getMessage(),
                'file' => $ex->getFile(),
                'line' => $ex->getLine(),
                ]),
                'Error creating order'
            );
            $orderCreated = false;
        }

        if ($orderCreated === true) {
            $this->redirectToOrder($cart, $customer);

            return true;
        }

        $this->errors[] = $this->l('Error while creating Order. Please try again.', 'success');
        $paymentService->logError(
            json_encode([
                'message' => 'Error creating order',
                'cart' => $cart->id,
                'customer' => $customer->id,
            ]),
            'Error while creating order'
        );
        $this->redirectWithNotificationsAction($orderUrl, 'Error creating order');
    }

    protected function redirectToOrder($cart, $customer)
    {
        $this->stopIfGrantedAction('Redirect to order');

        $linkOrder = $this->getOrderConfirmationLink($cart, $customer);
        if ($linkOrder === null) {
            $this->log('Redirect to order', 'Cart ' . (int) $cart->id . ' does not belong to the visitor, no confirmation link');
            Tools::redirect(Context::getContext()->link->getPageLink('order', null, null, ['step' => 1]));
        }

        $this->redirectWithNotificationsAction($linkOrder, 'Redirect to order');
    }

    /**
     * The confirmation link carries the customer's secure_key: only the owner of the cart receives it (SEC-03)
     *
     * @param Cart $cart
     * @param Customer $customer
     *
     * @return string|null null when the visitor does not own the cart
     */
    protected function getOrderConfirmationLink($cart, $customer)
    {
        if ($this->visitorCustomerId <= 0 || $this->visitorCustomerId !== (int) $cart->id_customer) {
            return null;
        }

        return $this->context->link->getPageLink(
            'order-confirmation',
            null,
            null,
            [
                'id_cart' => $cart->id,
                'id_module' => $this->module->id,
                'id_order' => $this->module->currentOrder,
                'key' => $customer->secure_key,
            ]
        );
    }

    public function redirectWithNotificationsAction($url, $message)
    {
        $this->stopIfGrantedAction($message);
        parent::redirectWithNotifications($url);
    }

    protected function stopIfGrantedAction($message)
    {
        if (Tools::getValue('granted') !== false) {
            $this->log('WebHook - no customer redirect', 'Granted catched: [success] ' . $message);
            $this->endResponse('[success] ' . $message);
        }
    }

    private function log($title, $info)
    {
        $this->loggerService->addLog(
            $info,
            $title,
            'info',
            (new \ReflectionClass($this))->getShortName()
        );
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

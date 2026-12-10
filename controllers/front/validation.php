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

class YounitedpayValidationModuleFrontController extends ModuleFrontController
{
    const PAYMENT_STATUS_INITIALIZED = 'Initialized';
    const PAYMENT_STATUS_APPROVED = 'Approved';
    const PAYMENT_STATUS_ACCEPTED = 'Accepted';
    const PAYMENT_STATUS_EXECUTED = 'Executed';
    const PAYMENT_STATUS_CANCELLED = 'Cancelled';
    const PAYMENT_STATUS_FAILED = 'Failed';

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

    /**
     * Why the order was not created (null when created or already existing), for the webhook answer (SEC-12)
     *
     * @var string|null
     */
    private $orderError = null;

    /**
     * True when the failure may succeed on a later attempt (API, lock, order creation): the webhook answers
     * non-2xx so that Younited sends it again
     *
     * @var bool
     */
    private $orderErrorTransient = false;

    /** Prevent init content from Front Controller (case cart created by webhook) */
    public function init()
    {
    }

    /**
     * Sets controller CSS and JS files.
     * Do not do anything here to prevent Hook actionFrontControllerSetMedia to trigger (useless and can generate issues)
     *
     * @return bool
     */
    public function setMedia()
    {
        return true;
    }

    public function initContent()
    {
        $this->loggerService = ServiceContainer::getInstance()->get(LoggerService::class);
        $this->visitorCustomerId = (int) Context::getContext()->customer->id;

        $idCartYounited = (int) Tools::getValue('id_cart');

        /** @var PaymentService $paymentService */
        $paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        $younitedContract = $paymentService->getContractByCart($idCartYounited);

        $younitedPayment = $paymentService->getApiPaymentById($younitedContract->payment_id, $idCartYounited);

        $younitedPaymentStatus = isset($younitedPayment['status']) ? $younitedPayment['status'] : '';
        $processType = 'Order created with success';

        if (isset($younitedPayment['amount']) && in_array($younitedPaymentStatus, [self::PAYMENT_STATUS_ACCEPTED, self::PAYMENT_STATUS_EXECUTED])) {
            $redirectUrl = $this->processPaymentSuccess($younitedPayment['amount']);
        } elseif (in_array($younitedPaymentStatus, [self::PAYMENT_STATUS_CANCELLED, self::PAYMENT_STATUS_FAILED])) {
            $redirectUrl = $this->processPaymentError($younitedPaymentStatus);
            $processType = 'Error on payment (amount or status mismatch)';
        } elseif (in_array($younitedPaymentStatus, [self::PAYMENT_STATUS_INITIALIZED, self::PAYMENT_STATUS_APPROVED])) {
            $redirectUrl = $this->processPendingPayment();
            $processType = 'Pending payment in status ' . $younitedPaymentStatus;
        } else {
            $processType = 'Payment out of process - no status match (' . $younitedPaymentStatus . ')';
            $redirectUrl = Context::getContext()->link->getPageLink(
                'order',
                null,
                null,
                [
                    'step' => 1,
                ]
            );
        }
        if (Tools::getValue('granted') !== false) {
            return $this->getWebhookAnswer($younitedPaymentStatus, $processType);
        }

        $this->redirectWithNotifications($redirectUrl);
    }

    /**
     * Answer to the notification controller (server-side call): starts with the HTTP code it must send
     *
     * @param string $paymentStatus
     * @param string $processType
     *
     * @return string
     */
    private function getWebhookAnswer($paymentStatus, $processType)
    {
        if ($paymentStatus === '') {
            // The payment could not be read from the API: try again later
            return '503 - Payment not readable, order not created';
        }

        if ($this->orderError !== null) {
            return ($this->orderErrorTransient === true ? '503' : '200') . ' - Order not created: ' . $this->orderError;
        }

        return '200 - ' . $processType;
    }

    /**
     * @param string $reason
     * @param bool $transient
     */
    private function setOrderError($reason, $transient = false)
    {
        $this->orderError = $reason;
        $this->orderErrorTransient = $transient;
    }

    private function processPendingPayment()
    {
        $this->errors[] = $this->l('Error during payment, please try again.', 'validation');

        return Context::getContext()->link->getPageLink(
            'order',
            null,
            null,
            [
                'step' => 4,
            ]
        );
    }

    private function processPaymentError($paymentStatus)
    {
        if ($paymentStatus === self::PAYMENT_STATUS_CANCELLED) {
            $this->errors[] = $this->l('You have cancelled the payment.', 'validation');
        } else {
            $this->errors[] = $this->l('Payment refused, or error occurs during validation. Please try again.', 'validation');
        }

        return Context::getContext()->link->getPageLink(
            'order',
            null,
            null,
            [
                'step' => 4,
            ]
        );
    }

    private function processPaymentSuccess($paymentAmount)
    {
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

        if (Validate::isLoadedObject($cart) === false
            || $this->module->active == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
            || $cart->id_customer == 0
        ) {
            $this->errors[] = $this->l('Error with the cart. Please refresh your page.', 'validation');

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
            $this->setOrderError('cart not valid');

            return $orderUrl;
        }

        $customer = new Customer($cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            $this->errors[] = $this->l('Error with the customer. Please verify your order.', 'validation');

            $paymentService->logError(
                json_encode([
                    'isCustomerLoaded' => Validate::isLoadedObject($customer),
                ]),
                'Error loading Customer'
            );
            $this->setOrderError('customer not valid');

            return $orderUrl;
        }

        if ($cart->orderExists()) {
            return $this->getOrderConfirmationUrl($cart, $customer, $orderUrl);
        }

        parent::init();

        if ($paymentAmount === false) {
            $this->errors[] = $this->l('Error: impossible to retrieve amount of payment done on Younited Pay', 'validation');

            $paymentService->logError(
                'Impossible to retrieve amount of payment done on Younited Pay',
                'Error Payment amount'
            );
            $this->setOrderError('payment amount not readable', true);

            return $orderUrl;
        }

        // The API amount is in EUR: a cart switched to another currency must not be compared with it
        if ($paymentService->isCurrencyAllowed($cart) === false) {
            $this->errors[] = $this->l('Not available in this currency (only EUR)', 'validation');
            $paymentService->logError('Cart ' . (int) $cart->id . ' is not in an allowed currency', 'Error Cart currency');
            $this->setOrderError('currency not allowed');

            return $orderUrl;
        }

        $amountCart = $cart->getOrderTotal(true, \Cart::BOTH);
        if (abs($paymentAmount - $amountCart) > 0.5) {
            $this->errors[] = $this->l(
                'Error: the amount of the contract is different than the total of the cart',
                'success'
            );

            $errorCart = sprintf($this->l('Cart: %s€ - Contract: %s€', 'validation'), $amountCart, $paymentAmount);
            $this->errors[] = $errorCart;

            $paymentService->logError(
                'The amount of the contract is different than the total of the cart',
                'Error Cart amount'
            );
            $this->setOrderError('amount different from the cart total');

            return $orderUrl;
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

            $orderCreated = $paymentService->validateOrder($cart, $customer, $paymentAmount);
        } catch (Exception $ex) {
            $this->loggerService->addLogAPI('Error creating order ' . $ex->getTraceAsString(), 'Error', $this);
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
            return $this->getOrderConfirmationUrl($cart, $customer, $orderUrl);
        }

        $this->errors[] = $this->l('Error while creating Order. Please try again.', 'validation');

        $paymentService->logError(
            json_encode([
                'message' => 'Error creating order',
                'cart' => $cart->id,
                'customer' => $customer->id,
            ]),
            'Error while creating order'
        );
        $this->setOrderError('order creation failed', true);

        return $orderUrl;
    }

    /**
     * The confirmation link carries the customer's secure_key: only the cart owner receives it,
     * anyone else is sent back to the order step 1 without it (SEC-03)
     *
     * @param Cart $cart
     * @param Customer $customer
     * @param string $orderUrl
     *
     * @return string
     */
    protected function getOrderConfirmationUrl($cart, $customer, $orderUrl)
    {
        if ($this->visitorCustomerId <= 0 || $this->visitorCustomerId !== (int) $cart->id_customer) {
            // Server-side call from `notification` (granted): no visitor and the URL is not sent
            if (Tools::getValue('granted') === false) {
                $this->log('Redirect to order', 'Cart ' . (int) $cart->id . ' does not belong to the visitor, no confirmation link');
            }

            return $orderUrl;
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

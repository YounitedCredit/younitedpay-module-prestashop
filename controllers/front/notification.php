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

use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Service\LoggerService;
use YounitedpayAddon\Service\OrderService;
use YounitedpayAddon\Service\PaymentService;
use YounitedpayAddon\Utils\ServiceContainer;
use YounitedpayAddon\Utils\ToolsYounited;
use YounitedPaySDK\Webhook\Webhook;

class YounitedpayNotificationModuleFrontController extends ModuleFrontController
{
    const EVENT_TYPE_PAYMENT_CREATED = 'payment.created';
    const EVENT_TYPE_PAYMENT_UPDATED = 'payment.updated';
    const EVENT_TYPE_REFUND_CREATED = 'refund.created';
    const EVENT_TYPE_PERSONAL_LOAN_CUSTOMER_WITHDRAWAL = 'personal-loan.customer-withdrawal';

    const PAYMENT_STATUS_CANCELLED = 'Cancelled';

    /** @var \PaymentModule */
    public $module;

    /** @var LoggerService */
    public $loggerService;

    /** @var PaymentService */
    public $paymentService;

    /** @var YounitedPayContract */
    public $younitedContract;

    /** @var string */
    private $paymentId;

    /** Prevent init content from Front Controller (case cart created by webhook) */
    public function init()
    {
        return true;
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
        /* @var LoggerService */
        $this->loggerService = ServiceContainer::getInstance()->get(LoggerService::class);

        // Only the URL (query string included) is signed: parameters are never read from the body
        $idCartParameter = ToolsYounited::getQueryValue('id_cart');
        $idCart = (int) $idCartParameter;

        $cart = new Cart($idCart);

        if ($idCartParameter === 'test_webhook') {
            // Allowlist: the country code selects the secret and is never sent back in the answer
            $countryCode = ToolsYounited::getAllowedCountryCode(ToolsYounited::getQueryValue('country_code', 'FR'));
            if ($countryCode === null) {
                $this->loggerService->addLogLimited('Test webhook refused: unknown country code', '[younitedpay notification]', 'test_webhook', $this);
                $this->endResponse('400 - Bad request', false, 400);
            }

            $isoCodeSuffix = '_' . $countryCode;
            $idShop = $this->context->shop->id;
            $isProduction = (bool) \Configuration::get(Younitedpay::PRODUCTION_MODE . $isoCodeSuffix, null, null, $idShop);
            $suffix = $isProduction === true ? '_PRODUCTION' : '';
            $suffix .= $isoCodeSuffix;

            $this->verifyWebhook(
                \Configuration::get(Younitedpay::WEBHOOK_SECRET . $suffix, null, null, $idShop),
                $countryCode
            );

            $this->endResponse('200 - Test complete ! Well done!');
        }

        // Authenticate first (SEC-08): nothing about the cart, contract or order is looked up or answered before
        list($webhook, $verifiedSecret) = $this->authenticateWebhook();

        /* @var PaymentService $this->paymentService */
        $this->paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        /* @var YounitedPayContract $this->younitedContract */
        $this->younitedContract = $this->paymentService->getContractByCart($idCart);

        if (Validate::isLoadedObject($this->younitedContract) === false) {
            $this->endResponse('200 - No contract found with this cart (ID ' . $idCart . ')');
        }

        // No order yet is a normal case: payment.created / payment.updated (Accepted, Executed) create it.
        // Cancel and refund events check for an order themselves (processWebhookEvent).
        // The signature must come from the secret of the contract country, in the shop of the order
        // (or of the cart while the order does not exist yet)
        $idOrder = (int) $this->younitedContract->id_order;
        $idShop = $idOrder > 0 ? (int) (new Order($idOrder))->id_shop : (int) $cart->id_shop;
        $isoCodeSuffix = '_' . strtoupper($this->younitedContract->country_code);
        $isProduction = (bool) \Configuration::get(Younitedpay::PRODUCTION_MODE . $isoCodeSuffix, null, null, $idShop);
        $contractSecret = \Configuration::get(
            Younitedpay::WEBHOOK_SECRET . ($isProduction === true ? '_PRODUCTION' : '') . $isoCodeSuffix,
            null,
            null,
            $idShop
        );
        if ($idShop !== (int) $this->context->shop->id
            || Younitedpay::isWebhookSecretUsable($contractSecret) === false
            || hash_equals((string) $contractSecret, (string) $verifiedSecret) === false
        ) {
            $this->endResponse('200 - Webhook not signed for the shop and country of this cart (ID ' . $idCart . ')');
        }

        /** @var YounitedPaySDK\Model\Webhook\EventNotification $webhookNotification */
        $webhookNotification = $webhook->getEventNotification();

        if (empty($webhookNotification)) {
            $this->endResponse('400 - No parameter caught on webhook', false);
        }

        // Only identifiers, status and amount are logged, never the raw payload
        $this->loggerService->addLogAPI(json_encode([
            'type' => $webhookNotification->getType(),
            'notificationId' => $webhookNotification->getNotificationId(),
            'paymentId' => $webhookNotification->getData()->getPaymentId(),
            'status' => $webhookNotification->getData()->getStatus(),
            'amount' => $webhookNotification->getData()->getAmount(),
        ]), 'Info', $this);

        if (Validate::isLoadedObject($cart) === false
            || $this->module->active == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
            || $cart->id_customer == 0) {
            $this->endResponse('200 - Error with the cart on webhook');
        }

        $this->paymentId = (string) $webhookNotification->getData()->getPaymentId();

        switch ($webhookNotification->getType()) {
            case self::EVENT_TYPE_PAYMENT_UPDATED:
                $status = $webhookNotification->getData()->getStatus();
                $paymentAcceptedOrExecuted = [
                    YounitedpayValidationModuleFrontController::PAYMENT_STATUS_ACCEPTED,
                    YounitedpayValidationModuleFrontController::PAYMENT_STATUS_EXECUTED,
                ];
                if (in_array($status, $paymentAcceptedOrExecuted) === true) {
                    if ($cart->orderExists() === true) {
                        $this->endResponse('200 - Order is already created on this cart', false);
                    }
                    $_POST['id_cart'] = (int) $idCart;
                    $_POST['granted'] = 1;
                    $controller = new YounitedpayValidationModuleFrontController();
                    $this->endValidationResponse($controller->initContent());
                }
                if ($webhookNotification->getData()->getStatus() !== self::PAYMENT_STATUS_CANCELLED) {
                    $this->endResponse('400 - Event type not treat on webhook', false);
                }

                $this->processWebhookEvent($idCart, 'cancel');
                break;
            case self::EVENT_TYPE_REFUND_CREATED:
                $this->processWebhookEvent($idCart, 'refund');
                break;
            case self::EVENT_TYPE_PAYMENT_CREATED:
                $_POST['id_cart'] = (int) $idCart;
                $_POST['granted'] = 1;
                $controller = new YounitedpayValidationModuleFrontController();
                $this->endValidationResponse($controller->initContent());
                break;
            case self::EVENT_TYPE_PERSONAL_LOAN_CUSTOMER_WITHDRAWAL:
                $this->endResponse('400 - Event type not treat on webhook', false);
                break;
            default:
                $this->endResponse('400 - Unknown event type caught on webhook', false);
        }
    }

    /**
     * Authenticate the webhook with the secret of one of the countries of the requested shop, before any lookup
     * (SEC-08). Every refusal gets the same answer; the reason is only logged. 503 only when the shop has no
     * webhook secret at all (says nothing about carts or contracts).
     *
     * @return array [Webhook, string verified secret]
     */
    protected function authenticateWebhook()
    {
        $idShop = (int) $this->context->shop->id;
        $signedUrl = ToolsYounited::getWebhookSignedUrl($this->context->shop);
        $hasSecret = false;
        $reasons = [];

        foreach (Younitedpay::AVAILABLE_COUNTRIES as $country) {
            $isProduction = (bool) \Configuration::get(Younitedpay::PRODUCTION_MODE . '_' . $country, null, null, $idShop);
            $secret = \Configuration::get(
                Younitedpay::WEBHOOK_SECRET . ($isProduction === true ? '_PRODUCTION' : '') . '_' . $country,
                null,
                null,
                $idShop
            );
            if (Younitedpay::isWebhookSecretUsable($secret) === false) {
                continue;
            }
            $hasSecret = true;

            $webhook = new Webhook($secret, 300, $signedUrl);
            $errorResponse = $webhook->getErrorResponse();
            if ($errorResponse === false) {
                return [$webhook, $secret];
            }
            if (strpos($errorResponse, '401') !== 0) {
                // Signature verified with this secret, but the content cannot be read
                $this->endResponse($errorResponse, true, 400);
            }
            $reasons[$country] = $errorResponse;
        }

        // Unauthenticated refusals: limited back-office log (SEC-19)
        if ($hasSecret === false) {
            $this->loggerService->addLogLimited('Webhook refused: no webhook secret configured', '[younitedpay notification]', 'notification_secret', $this);
            $this->endResponse('503 - Webhook secret not configured', false, 503);
        }

        $this->loggerService->addLogLimited('Webhook refused: ' . json_encode($reasons), '[younitedpay notification]', 'notification', $this);
        $this->endResponse('401 - Unauthorized', false, 401);

        // endResponse() ends the request: fail closed if it ever returns
        throw new \LogicException('Webhook not authenticated');
    }

    /**
     * Verify the signature, the freshness (5 minutes, SDK) and the secret of the webhook; stop with an HTTP error otherwise
     *
     * @param mixed $webHookSecret
     * @param string $countryCode One of Younitedpay::AVAILABLE_COUNTRIES (checked by the caller)
     *
     * @return Webhook
     */
    protected function verifyWebhook($webHookSecret, $countryCode)
    {
        if (Younitedpay::isWebhookSecretUsable($webHookSecret) === false) {
            // Empty or publicly known secret: no signature can be trusted (SEC-07).
            // 503 so that Younited sends the webhook again once the merchant entered the secret.
            // No request value in the answer (reflected XSS); the allowlisted country only goes to the log
            $this->loggerService->addLogLimited(
                'Test webhook refused: webhook secret not configured for ' . $countryCode,
                '[younitedpay notification]',
                'test_webhook',
                $this
            );
            $this->endResponse('503 - Webhook secret not configured', false, 503);
        }

        $webhook = new Webhook($webHookSecret, 300, ToolsYounited::getWebhookSignedUrl($this->context->shop));

        if ($webhook->getErrorResponse() !== false) {
            // "401 - Hash not accepted.", "401 - Stale webhook timestamp", "400 - ..."
            $errorResponse = $webhook->getErrorResponse();
            $httpCode = (int) substr($errorResponse, 0, 3);
            // Unauthenticated refusal: limited back-office log (SEC-19)
            $this->loggerService->addLogLimited('Test webhook refused: ' . $errorResponse, '[younitedpay notification]', 'test_webhook', $this);
            $this->endResponse($errorResponse, false, $httpCode >= 400 ? $httpCode : 400);
        }

        return $webhook;
    }

    /**
     * Send the answer of the validation controller with the HTTP code it starts with: a non-2xx code makes
     * Younited send the webhook again when the order could not be created yet (SEC-12)
     *
     * @param string $message "200 - ..." or "503 - ..."
     */
    protected function endValidationResponse($message)
    {
        $httpCode = (int) substr((string) $message, 0, 3);
        if ($httpCode < 200 || $httpCode > 599) {
            $httpCode = 200;
        }

        $this->endResponse($message, $httpCode >= 300, $httpCode);
    }

    protected function endResponse($message, $error = true, $httpCode = 200)
    {
        if ((int) $httpCode !== 200) {
            http_response_code((int) $httpCode);
        }

        // Machine-to-machine answer: never rendered as HTML by a browser
        if (headers_sent() === false) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }

        if ($error) {
            $this->loggerService->addLog($message, '[younitedpay notification]', 'info', $this);
        } else {
            $this->loggerService->addLogAPI($message, '[younitedpay notification]', $this);
        }

        if (version_compare(_PS_VERSION_, '1.7.5', '>=')) {
            $this->ajaxRender($message);
            exit;
        } else {
            $this->ajaxDie($message);
        }
    }

    /**
     * @param int $idCart
     * @param string $updateType
     */
    protected function processWebhookEvent($idCart, $updateType)
    {
        /** @var OrderService $orderService */
        $orderService = ServiceContainer::getInstance()->get(OrderService::class);

        /* @var PaymentService $this->paymentService */
        $this->paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        if ((int) $this->younitedContract->id_order <= 0) {
            $this->endResponse('200 - Error on contract activation, no order found with this cart (ID ' . $idCart . ')');
        }

        if ($this->younitedContract->payment_id !== $this->paymentId) {
            $this->endResponse(sprintf(
                '200 - PaymentId is not anymore on this Cart - IdCart: %s - paymentId: %s - cart paymentId: %s',
                $idCart,
                $this->paymentId,
                $this->younitedContract->payment_id
            ));
        }

        $order = new Order($this->younitedContract->id_order);

        if ($updateType === 'cancel') {
            $newIdState = false !== getenv('_PS_OS_CANCELED_') ? _PS_OS_CANCELED_ : (int) Configuration::get('PS_OS_CANCELED');

            if ((int) $newIdState === $order->current_state) {
                $this->endResponse('200 - Already cancelled (Order ' . $order->id . ')');
            }

            if ($orderService->setCancelOnYounitedContract($order->id_cart) !== true) {
                $this->endResponse('200 - Error on contract cancellation (Cart ID ' . $idCart . ')');
            }

            $this->setCurrentState((int) $newIdState, $order);

            $this->endResponse('200 - Cancellation contract confirmed Cart ID' . $order->id_cart);
        } elseif ($updateType === 'refund') {
            $newIdState = false !== getenv('_PS_OS_REFUND_') ? _PS_OS_REFUND_ : Configuration::get('PS_OS_REFUND');

            if ((int) $newIdState === $order->current_state) {
                $this->endResponse('200 - Already withdraw (Order ' . $order->id . ')');
            }

            if ($orderService->setWithdrawnOnYounitedContract($order->id_cart) !== true) {
                $this->endResponse('200 - Error on contract Withdrawn (Cart ID ' . $order->id_cart . ')');
            }

            $this->setCurrentState((int) $newIdState, $order);

            $this->endResponse('200 - Withdrawn contract confirmed Cart ID' . $order->id_cart);
        }

        $this->endResponse('400 - Event type not treat on webhook', false);
    }

    /**
     * Set current order status
     *
     * @param int $id_order_state
     *
     * @return bool
     */
    private function setCurrentState($id_order_state, $order)
    {
        if (empty($id_order_state) || (int) $id_order_state === (int) $order->current_state) {
            return false;
        }

        try {
            // Update currency to fit with order - Fix PS9 error with ComputingPrecision
            $this->context->currency = new Currency(
                (int) $order->id_currency,
                null,
                (int) $order->id_shop
            );
        } catch (Exception $ex) {
            $this->logError($ex->getMessage(), 'setCurrentState Exception');
            $this->logError($ex->getTraceAsString(), 'setCurrentState Exception');

            return false;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->id_employee = 0;
        $use_existings_payment = !$order->hasInvoice();

        // The hooks fired by this change must not call the API back (SEC-13)
        OrderService::setSyncFromYounited(true);
        try {
            $history->changeIdOrderState((int) $id_order_state, $order, $use_existings_payment);
        } finally {
            OrderService::setSyncFromYounited(false);
        }

        try {
            return $history->add();
        } catch (PrestaShopDatabaseException $e) {
            $this->logError($e->getMessage(), 'setCurrentState PrestaShopDatabaseException');
            $this->logError($e->getTraceAsString(), 'setCurrentState PrestaShopDatabaseException');

            return false;
        } catch (PrestaShopException $e) {
            $this->logError($e->getMessage(), 'setCurrentState PrestaShopException');
            $this->logError($e->getTraceAsString(), 'setCurrentState PrestaShopException');

            return false;
        }
    }

    private function logError($error, $title = 'Error')
    {
        $this->loggerService->addLog(
            $error,
            $title,
            'error',
            $this
        );
    }
}

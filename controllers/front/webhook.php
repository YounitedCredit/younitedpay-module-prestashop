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
use YounitedPaySDK\Client as WebHookClient;
use YounitedPaySDK\Response\AbstractResponse;

class YounitedpayWebhookModuleFrontController extends ModuleFrontController
{
    /** @var \PaymentModule */
    public $module;

    /** api_version stored on contracts created with the v1 API (PaymentService::saveContractInit) */
    const LEGACY_API_VERSION = '2024-01-01';

    /** @var LoggerService */
    public $loggerService;

    /** Prevent init content from Front Controller (case cart created by webhook) */
    public function init()
    {
    }

    /**
     * Legacy (API v1) callback, kept only so that contracts created with the v1 API can still be
     * cancelled or refunded after the merchant switched to v2 (new contracts use v2 and the
     * `notification` controller). It acts on v1 contracts only. Every refusal sends the same answer so
     * this unauthenticated endpoint reveals nothing about carts or contracts; the reason is logged.
     */
    public function initContent()
    {
        /* @var LoggerService */
        $this->loggerService = ServiceContainer::getInstance()->get(LoggerService::class);

        // Only the URL (query string included) is signed: parameters are never read from the body (SEC-36)
        $idCart = (int) ToolsYounited::getQueryValue('id_cart');
        if ($idCart <= 0) {
            $this->denyAccess('no cart id provided');
        }

        /** @var PaymentService $paymentService */
        $paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $paymentService->getContractByCart($idCart);
        if ((int) $younitedContract->id_order <= 0 || empty($younitedContract->country_code)) {
            $this->denyAccess('no order found for cart ' . $idCart);
        }

        if ($younitedContract->api_version !== self::LEGACY_API_VERSION) {
            $this->denyAccess('contract of cart ' . $idCart . ' is not an API v1 contract');
        }

        $idShop = (int) (new Order($younitedContract->id_order))->id_shop;
        $isoCodeSuffix = '_' . strtoupper($younitedContract->country_code);
        $isProduction = (bool) \Configuration::get(Younitedpay::PRODUCTION_MODE . $isoCodeSuffix, null, null, $idShop);
        $suffix = ($isProduction === true ? '_PRODUCTION' : '') . $isoCodeSuffix;

        $webHookSecret = \Configuration::get(Younitedpay::WEBHOOK_SECRET . $suffix, null, null, $idShop);
        if (Younitedpay::isWebhookSecretUsable($webHookSecret) === false) {
            // Fail closed: an HMAC computed with an empty or publicly known key can be forged by anyone
            $this->denyAccess('webhook secret not configured for ' . $younitedContract->country_code);
        }

        $clientSDK = new WebHookClient();
        $clientSDK->setCredential('', $webHookSecret);
        // Signed URL rebuilt on the configured shop domain, not on the Host header (SEC-10)
        $clientSDK->setWebhookUrl(ToolsYounited::getWebhookSignedUrl($this->context->shop));

        /** @var AbstractResponse $response */
        $response = $clientSDK->retrieveCallbackResponse();

        if ($response->getStatusCode() !== 200) {
            $this->denyAccess('signature refused: ' . $response->getReasonPhrase());
        }

        $this->loggerService->addLogAPI('Legacy webhook accepted for cart ' . $idCart, 'Info', $this);

        if (ToolsYounited::getQueryValue('cancel') !== false) {
            $this->updateContractStatus($idCart, 'cancel');
            $this->endResponse('Cancel contract confirmed Cart ID' . $idCart);
        }

        if (ToolsYounited::getQueryValue('widhdrawn') !== false) {
            $this->updateContractStatus($idCart, 'withdrawn');
            $this->endResponse('Withdrawn contract confirmed Cart ID' . $idCart);
        }

        $this->endResponse('No parameter catched on webhook', false);
    }

    /**
     * Same answer for every refusal; the reason only goes to the log
     *
     * @param string $reason
     */
    protected function denyAccess($reason)
    {
        // Unauthenticated refusal: limited back-office log (SEC-19)
        $this->loggerService->addLogLimited('Legacy webhook refused: ' . $reason, '[younitedpay webhook]', 'webhook', $this);
        $this->endResponse('Access denied', false, 401);
    }

    protected function endResponse($message, $error = true, $httpCode = 200)
    {
        // Machine-to-machine answer: never rendered as HTML by a browser
        if (headers_sent() === false) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }

        if ($error) {
            $this->loggerService->addLog($message, '[younitedpay webhook]', 'info', $this);
        }

        http_response_code((int) $httpCode);

        if (version_compare(_PS_VERSION_, '1.7.5', '>=')) {
            $this->ajaxRender($message);
            exit;
        } else {
            $this->ajaxDie($message);
        }
    }

    protected function updateContractStatus($idCart, $typeUpdate)
    {
        /** @var OrderService $orderservice */
        $orderservice = ServiceContainer::getInstance()->get(OrderService::class);

        /** @var PaymentService $paymentService */
        $paymentService = ServiceContainer::getInstance()->get(PaymentService::class);

        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $paymentService->getContractByCart($idCart);

        if ((int) $younitedContract->id_order <= 0) {
            $this->endResponse('Error on contract activation, no order found with this cart (ID ' . $idCart . ')');
        }
        $order = new Order($younitedContract->id_order);

        if ($typeUpdate === 'cancel') {
            $newIdState = false !== getenv('_PS_OS_CANCELED_') ? _PS_OS_CANCELED_ : (int) Configuration::get('PS_OS_CANCELED');
            if ($newIdState === $order->current_state) {
                $this->endResponse('Already canceled (Order ' . $order->id . ')');
            }

            if ($orderservice->setCancelOnYounitedContract($idCart) !== true) {
                $this->endResponse('Error on contract cancelation (Cart ID ' . $idCart . ')');
            }

            $this->setCurrentState((int) $newIdState, $order);
        }

        if ($typeUpdate === 'withdrawn') {
            $newIdState = false !== getenv('_PS_OS_REFUND_') ? _PS_OS_REFUND_ : (int) Configuration::get('PS_OS_CANCELED');
            if ($orderservice->setWithdrawnOnYounitedContract($idCart) !== true) {
                $this->endResponse('Error on contract Withdrawn (Cart ID ' . $idCart . ')');
            }
        }
    }

    /** Set current order status
     * @param int $id_order_state
     */
    public function setCurrentState($id_order_state, $order)
    {
        if (empty($id_order_state) || (int) $id_order_state === (int) $order->current_state) {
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
        $history->add();
    }
}

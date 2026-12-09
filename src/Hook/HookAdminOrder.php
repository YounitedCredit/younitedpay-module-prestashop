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

use Cart;
use Configuration;
use Exception;
use OrderCarrier;
use Tools;
use Younitedpay;
use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Service\LoggerService;
use YounitedpayAddon\Service\OrderService;
use YounitedpayAddon\Utils\ServiceContainer;
use YounitedpayClasslib\Hook\AbstractHook;

class HookAdminOrder extends AbstractHook
{
    /** @var \PaymentModule */
    public $module;

    const AVAILABLE_HOOKS = [
        'displayAdminOrderTabOrder',
        'displayAdminOrderTabLink',
        'displayAdminOrderContentOrder',
        'displayAdminOrderTabContent',
        'actionOrderStatusPostUpdate',
        'actionOrderSlipAdd',
        'actionBeforeUpdateCancelProductFormHandler',
        'actionValidateOrder',
        'displayAdminOrder',
        'displayAdminOrderTop',
    ];

    /** Cancellation of products of an unpaid order: same form as the refunds, but nothing is refunded */
    const ROUTE_PRODUCT_CANCELLATION = 'admin_orders_cancellation';

    public function displayAdminOrderTabOrder($params)
    {
        if ($this->isOrderYounitedPay($params) === false) {
            return;
        }

        $template = _PS_MODULE_DIR_ . $this->module->name . '/views/templates/hook/displayAdminOrderTabOrder.tpl';

        return \Context::getContext()->smarty->fetch($template);
    }

    public function displayAdminOrderTabLink($params)
    {
        return $this->displayAdminOrderTabOrder($params);
    }

    public function displayAdminOrderContentOrder($params)
    {
        return $this->renderTemplate($params);
    }

    public function displayAdminOrderTabContent($params)
    {
        return $this->displayAdminOrderContentOrder($params);
    }

    public function actionOrderStatusPostUpdate($params)
    {
        /** @var \OrderState $orderStatus */
        $orderStatus = $params['newOrderStatus'];

        $order = $this->loadOrder((int) $params['id_order']);

        if ($order->module !== $this->module->name) {
            return;
        }

        // State set by a Younited notification: the payment is already cancelled / refunded at Younited (SEC-13)
        if (OrderService::isSyncFromYounited() === true) {
            return;
        }

        $statusActivating = json_decode((string) Configuration::get(Younitedpay::ORDER_STATE_DELIVERED), true);
        if (is_array($statusActivating) === false) {
            $statusActivating = [];
        }

        /** @var OrderService $orderservice */
        $orderservice = $this->getOrderService();

        if (in_array((string) $orderStatus->id, $statusActivating) === true) {
            $orderservice->activateOrder($order->id, $order->id_shop);

            return;
        }

        $idOrderCanceled = false !== getenv('_PS_OS_CANCELED_') ? _PS_OS_CANCELED_ : (int) Configuration::get('PS_OS_CANCELED');

        if ((int) $idOrderCanceled === (int) $orderStatus->id) {
            $orderservice->cancelContract($order->id, $order->id_shop, '');

            return;
        }

        $idOrderWithdraw = false !== getenv('_PS_OS_REFUND_') ? _PS_OS_REFUND_ : (int) Configuration::get('PS_OS_REFUND');

        if ((int) $idOrderWithdraw === (int) $orderStatus->id) {
            /** @var YounitedPayContract $younitedContract */
            $younitedContract = $orderservice->getYounitedContract($order->id, 'order');
            $amountWithdrawn = $order->getTotalPaid() - $younitedContract->withdrawn_amount;

            $orderservice->withdrawnContract($order->id, $order->id_shop, '', $amountWithdrawn);
        }
    }

    /**
     * @param int $idOrder
     *
     * @return \Order
     */
    protected function loadOrder($idOrder)
    {
        return new \Order((int) $idOrder);
    }

    /**
     * @return OrderService
     */
    protected function getOrderService()
    {
        return ServiceContainer::getInstance()->get(OrderService::class);
    }

    private function renderTemplate($params)
    {
        $order = null;
        if (isset($params['order'])) {
            /** @var \Order $order */
            $order = $params['order'];
        }
        if (isset($params['id_order'])) {
            /** @var \Order $order */
            $order = new \Order((int) $params['id_order']);
        }

        if (\Validate::isLoadedObject($order) === false) {
            return;
        }

        /** @var OrderService $orderservice */
        $orderservice = ServiceContainer::getInstance()->get(OrderService::class);

        $younitedContract = $orderservice->getYounitedContract($order->id_cart);

        if ($order->module != $this->module->name && \Validate::isLoadedObject($younitedContract) === false) {
            return;
        }

        return $orderservice->renderTemplate($order);
    }

    public function actionValidateOrder($params)
    {
        /** @var \Order $order */
        $order = $params['order'];

        if (isset($order->module) === false || $order->module !== 'younitedpay') {
            return true;
        }

        /** @var LoggerService $loggerService */
        $loggerService = ServiceContainer::getInstance()->get(LoggerService::class);

        $countOrders = \Order::getByReference($order->reference)->count();

        // No Younited API call here: the order has no state yet. The merchant reference and the split payment
        // activation are sent by PaymentService::validateOrder() once the order is created (SEC-16)

        /** @var Cart $cart */
        $cart = $params['cart'];

        /** @var LoggerService $loggerService */
        $loggerService = ServiceContainer::getInstance()->get(LoggerService::class);

        if ((int) $order->id_carrier !== (int) $cart->id_carrier && $countOrders > 1) {
            $loggerService->addLog(
                sprintf(
                    'Cannot update - more than one order (split packages) - Do not Updating wrong carrier %s (order) to %s (cart)',
                    $order->id_carrier,
                    $cart->id_carrier
                ),
                'actionValidateOrder',
                'error',
                null
            );

            return true;
        }
        if ((int) $order->id_carrier !== (int) $cart->id_carrier) {
            $loggerService->addLog(
                sprintf(
                    'Updating wrong carrier %s (order) to %s (cart)',
                    $order->id_carrier,
                    $cart->id_carrier
                ),
                'Updating carrier',
                'error',
                null
            );
            $order->id_carrier = $cart->id_carrier;
            $context = \Context::getContext();
            $computingPrecision = _PS_PRICE_COMPUTE_PRECISION_;
            try {
                if (method_exists($context, 'getComputingPrecision') === true) {
                    $computingPrecision = $context->getComputingPrecision();
                }
            } catch (Exception $ex) {
            }

            $order->total_shipping_tax_excl = Tools::ps_round(
                (float) $cart->getPackageShippingCost($cart->id_carrier, false),
                $computingPrecision
            );
            $order->total_shipping_tax_incl = Tools::ps_round(
                (float) $cart->getPackageShippingCost($cart->id_carrier, true),
                $computingPrecision
            );
            $order->total_shipping = $order->total_shipping_tax_incl;

            $order->total_wrapping_tax_excl = Tools::ps_round(
                (float) abs($cart->getOrderTotal(false, Cart::ONLY_WRAPPING, null, $cart->id_carrier)),
                $computingPrecision
            );
            $order->total_wrapping_tax_incl = Tools::ps_round(
                (float) abs($cart->getOrderTotal(true, Cart::ONLY_WRAPPING, null, $cart->id_carrier)),
                $computingPrecision
            );
            $order->total_wrapping = $order->total_wrapping_tax_incl;

            $order->total_paid_tax_excl = Tools::ps_round(
                (float) $cart->getOrderTotal(false, Cart::BOTH, null, $cart->id_carrier),
                $computingPrecision
            );
            $order->total_paid_tax_incl = Tools::ps_round(
                (float) $cart->getOrderTotal(true, Cart::BOTH, null, $cart->id_carrier),
                $computingPrecision
            );
            $order->total_paid = $order->total_paid_tax_incl;

            $idOrderCarrier = (int) $order->getIdOrderCarrier();
            if ($idOrderCarrier > 0) {
                $orderCarrier = new OrderCarrier($idOrderCarrier);
                $orderCarrier->id_carrier = $cart->id_carrier;
                $orderCarrier->shipping_cost_tax_excl = (float) $order->total_shipping_tax_excl;
                $orderCarrier->shipping_cost_tax_incl = (float) $order->total_shipping_tax_incl;
                try {
                    $orderCarrier->save();
                } catch (Exception $ex) {
                    $loggerService->addLog('Error while updating orderCarrier', 'actionValidateOrder');
                    $loggerService->addLog($ex->getMessage(), 'actionValidateOrder');
                }
            }
            try {
                $order->save();
            } catch (Exception $ex) {
                $loggerService->addLog('Error while updating order', 'actionValidateOrder');
                $loggerService->addLog($ex->getMessage(), 'actionValidateOrder');
            }
        }
    }

    public function displayAdminOrderTop($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7', '<')) {
            return;
        }

        if ($this->isOrderYounitedPay($params) === false) {
            return;
        }

        $return = $this->getAdminOrderPageMessages($params);
        $return .= $this->getPartialRefund($params);

        return $return;
    }

    public function displayAdminOrder($params)
    {
        // Since Ps 1.7.7 this hook is displayed at bottom of a page and we should use a hook DisplayAdminOrderTop
        if (version_compare(_PS_VERSION_, '1.7.7', '>=')) {
            return;
        }

        if ($this->isOrderYounitedPay($params) === false) {
            return;
        }

        $return = $this->getAdminOrderPageMessages($params);
        $return .= $this->getPartialRefund($params);

        return $return;
    }

    protected function isOrderYounitedPay($params)
    {
        if (isset($params['order']) && $params['order'] instanceof \Order) {
            /** @var \Order $order */
            $order = $params['order'];
        } elseif (isset($params['id_order'])) {
            $order = new \Order((int) $params['id_order']);
        } else {
            return false;
        }

        return $order->module === $this->module->name;
    }

    public function actionOrderSlipAdd($params)
    {
        if (Tools::isSubmit('doPartialRefundYounitedPay')) {
            /** @var OrderService $orderservice */
            $orderservice = ServiceContainer::getInstance()->get(OrderService::class);

            $params = array_merge(Tools::getAllValues(), $params);
            $amountToRefund = $orderservice->calculatePartialRefund($params);

            return $orderservice->withdrawnContract($params['order']->id, $params['order']->id_shop, '', (float) $amountToRefund);
        }
    }

    /**
     * Refund forms of the order page (PS 1.7.7+: partial refund, standard refund, return of products) are
     * submitted through this hook before anything is written. Only a refund asked through Younited Pay (checkbox
     * "Refund on YounitedPay", the one actionOrderSlipAdd sends to Younited) is checked: any other refund is a
     * manual one, made by the merchant on Younited's side, and PrestaShop records it as usual.
     * Younited refunds only an executed payment: when the contract is not activated, the refund asked through
     * Younited Pay is refused here, so that no credit slip, stock movement or refund is recorded in PrestaShop.
     * The merchant cancels the order instead (SEC-16).
     *
     * The refusal does not rely on an exception alone: PrestaShop 8 swallows any exception thrown by a module in a
     * hook (outside debug mode) and would go on with the refund. The form data, passed by reference, asks for
     * neither a credit slip nor a voucher: the refund command of the core then fails before writing anything.
     *
     * @param array $params form_data (by reference), id (id of the order)
     *
     * @throws \Exception Shown to the merchant as the error of the refund form, where PrestaShop lets it through
     */
    public function actionBeforeUpdateCancelProductFormHandler($params)
    {
        if (isset($params['id']) === false || $this->isYounitedRefundAsked() === false) {
            return;
        }
        if ($this->getCurrentRoute() === self::ROUTE_PRODUCT_CANCELLATION) {
            return;
        }

        $order = $this->loadOrder((int) $params['id']);
        if (isset($order->module) === false || $order->module !== $this->module->name) {
            return;
        }

        $orderService = $this->getOrderService();
        $younitedContract = $orderService->getYounitedContract((int) $order->id, 'order');
        if (OrderService::isRefundableContract($younitedContract) === true) {
            return;
        }

        if (isset($params['form_data']) === true && is_array($params['form_data']) === true) {
            $params['form_data']['credit_slip'] = false;
            $params['form_data']['voucher'] = false;
        }

        $this->getLoggerService()->addLog(
            'Refund refused in the back office: the payment is not executed (contract not activated) or is cancelled',
            'Order ' . (int) $order->id,
            'info',
            $this
        );

        // l() returns HTML-escaped text, escaped again by the back-office templates
        $message = html_entity_decode(
            $this->l('The refund is only possible once the credit is activated (order delivered). To cancel the order, set it to the Canceled status.'),
            ENT_QUOTES,
            'UTF-8'
        );

        if ($this->isModuleErrorShownByHook() === false) {
            $this->addFlashError($message);

            return;
        }

        throw $this->buildRefundRefusedException($message);
    }

    /**
     * Whether the merchant asked the refund through Younited Pay: same checkbox as actionOrderSlipAdd
     *
     * @return bool
     */
    protected function isYounitedRefundAsked()
    {
        return (bool) Tools::isSubmit('doPartialRefundYounitedPay');
    }

    /**
     * Whether an exception thrown in a hook reaches the controller, which shows its message: PrestaShop 1.7.x lets
     * it through and PrestaShop 9 rethrows a ModuleErrorInterface, but PrestaShop 8 swallows it.
     *
     * @return bool
     */
    protected function isModuleErrorShownByHook()
    {
        return version_compare(_PS_VERSION_, '8.0.0', '<') || version_compare(_PS_VERSION_, '9.0.0', '>=');
    }

    /**
     * @param string $message
     */
    protected function addFlashError($message)
    {
        $request = $this->getCurrentRequest();
        if ($request === null || method_exists($request, 'getSession') === false) {
            return;
        }
        $session = $request->getSession();
        if (method_exists($session, 'getFlashBag') === true) {
            $session->getFlashBag()->add('error', $message);
        }
    }

    /**
     * Only an exception implementing ModuleErrorInterface has its message shown to the merchant.
     *
     * @param string $message
     *
     * @return \Exception
     */
    protected function buildRefundRefusedException($message)
    {
        $moduleErrorClass = 'PrestaShop\\PrestaShop\\Core\\Module\\Exception\\ModuleErrorException';
        if (class_exists($moduleErrorClass) === true) {
            return new $moduleErrorClass($message);
        }

        return new \PrestaShopException($message);
    }

    /**
     * Symfony route of the current back-office request, empty when unknown
     *
     * @return string
     */
    protected function getCurrentRoute()
    {
        $request = $this->getCurrentRequest();
        if ($request === null) {
            return '';
        }

        return (string) $request->attributes->get('_route');
    }

    /**
     * Current Symfony request of the back office, null when unknown
     *
     * @return \Symfony\Component\HttpFoundation\Request|null
     */
    protected function getCurrentRequest()
    {
        if (class_exists('PrestaShop\\PrestaShop\\Adapter\\SymfonyContainer') === false) {
            return null;
        }
        $container = \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance();
        if ($container === null || $container->has('request_stack') === false) {
            return null;
        }

        return $container->get('request_stack')->getCurrentRequest();
    }

    /**
     * @return LoggerService
     */
    protected function getLoggerService()
    {
        return ServiceContainer::getInstance()->get(LoggerService::class);
    }

    protected function getPartialRefund($params)
    {
        /** @var OrderService $orderservice */
        $orderservice = ServiceContainer::getInstance()->get(OrderService::class);
        $idOrder = $params['id_order'];

        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $orderservice->getYounitedContract($idOrder, 'order');

        if (!\Validate::isLoadedObject($younitedContract) || (int) $younitedContract->id_order !== $idOrder) {
            return '';
        }

        $context = \Context::getContext();
        $context->smarty->assign('chb_younited_refund', $this->l('Refund on YounitedPay'));

        $template = _PS_MODULE_DIR_ . $this->module->name . '/views/templates/hook/partialRefund.tpl';

        return $context->smarty->fetch($template);
    }

    protected function getAdminOrderPageMessages($params)
    {
        $id_order = $params['id_order'];
        /* To come : Message of refund in progress / or not */
    }
}

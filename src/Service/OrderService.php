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

namespace YounitedpayAddon\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Exception;
use Younitedpay;
use YounitedpayAddon\API\YounitedClient;
use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Repository\PaymentRepository;
use YounitedpayAddon\Utils\ToolsYounited;
use YounitedpayClasslib\Utils\Translate\TranslateTrait;
use YounitedPaySDK\Model\NewAPI\GetPaymentId;
use YounitedPaySDK\Model\NewAPI\Request\CancelPayment;
use YounitedPaySDK\Model\NewAPI\Request\ExecutePayment;
use YounitedPaySDK\Model\NewAPI\Request\RefundPayment;
use YounitedPaySDK\Request\NewAPI\CancelPaymentRequest;
use YounitedPaySDK\Request\NewAPI\ExecutePaymentRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentIdRequest;
use YounitedPaySDK\Request\NewAPI\RefundPaymentRequest;

class OrderService
{
    use TranslateTrait;

    public $module;

    public $context;

    /** @var LoggerService */
    protected $loggerservice;

    /** @var PaymentRepository */
    protected $paymentrepository;

    /** @var YounitedClient */
    protected $client;

    /**
     * True while an order state is changed because of a Younited notification (webhook): the change
     * only mirrors what already happened at Younited, so nothing must be sent back to the API
     *
     * @var bool
     */
    private static $syncFromYounited = false;

    public function __construct(
        LoggerService $loggerservice,
        PaymentRepository $paymentrepository,
        Younitedpay $module
    ) {
        $this->module = $module;
        $this->paymentrepository = $paymentrepository;
        $this->loggerservice = $loggerservice;
        $this->context = \Context::getContext();
    }

    /**
     * @param bool $syncFromYounited
     */
    public static function setSyncFromYounited($syncFromYounited)
    {
        self::$syncFromYounited = (bool) $syncFromYounited;
    }

    /**
     * @return bool
     */
    public static function isSyncFromYounited()
    {
        return self::$syncFromYounited;
    }

    /**
     * If credential are set return success to true, otherwise return the error response
     * Fill the YounitedClient ($this->client)
     *
     * @return array bool success | int status | string response
     */
    protected function buildClient($isoCode = '', $idShop = null)
    {
        if (isset($this->context->cart->id_address_invoice) !== false && empty($isoCode) === true) {
            // If we have one invoice address, we get the country code from it to be sure to trigger the right API call
            $invoiceAddress = new \Address($this->context->cart->id_address_invoice);
            $isoCode = (new \Country($invoiceAddress->id_country))->iso_code;
        }
        if (empty($idShop) === true) {
            $idShop = $this->context->shop->id;
        }
        $this->client = new YounitedClient($idShop, $this->context->language->id, [], $isoCode);
        if ($this->client->isCrendentialsSet() === false) {
            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Please contact the shop owner payment is actually not possible'),
            ];
        }

        return ['success' => true];
    }

    protected function sendRequest($body, $request, $type, $refContract = '')
    {
        try {
            $response = $this->client->sendRequest($body, $request);
        } catch (Exception $ex) {
            $response = [
                'success' => false,
                'response' => $ex->getMessage(),
            ];
        }

        if ($response['success'] === false) {
            $this->loggerservice->addLog(
                $response['response'],
                'error response ' . $type,
                'error - ' . $refContract,
                $this
            );
        } else {
            $this->loggerservice->addLog($type . ' - success', $refContract, 'success', $this);
        }

        return $response;
    }

    /**
     * Cancel the contract - Update the database and make a request to the API
     *
     * @param int $idOrder
     * @param int $idShop
     * @param string $refContract
     */
    public function cancelContract($idOrder, $idShop, $refContract)
    {
        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $this->paymentrepository->getContractByOrder($idOrder);

        // Flags are hydrated as strings ("0" / "1"): cast before comparing (SEC-14)
        if ((bool) $younitedContract->is_canceled === true) {
            $this->logAlreadyDone('cancel contract', $idOrder);

            return true;
        }

        $clientBuildReturn = $this->buildClient($younitedContract->country_code, $idShop);
        if ($clientBuildReturn['success'] !== true) {
            return true;
        }

        $body = (new CancelPayment())
                ->setId($younitedContract->payment_id);

        $request = new CancelPaymentRequest();

        $response = $this->sendRequest($body, $request, 'cancel contract', $younitedContract->payment_id);

        // Recorded only once Younited accepted it, so that a failed call can be sent again
        if (isset($response['success']) && $response['success'] === true) {
            $this->paymentrepository->cancelContract($younitedContract->id_order);
        }

        return true;
    }

    /**
     * Withdraw the contract - Update the database and make a request to the API
     *
     * @param int $idOrder
     * @param int $idShop
     * @param string $refContract
     * @param float $amountWithdraw
     *
     * @return bool False when no refund can be sent: the payment is not executed or is cancelled
     */
    public function withdrawnContract($idOrder, $idShop, $refContract, $amountWithdraw)
    {
        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $this->paymentrepository->getContractByOrder($idOrder);
        if ($refContract === '') {
            $refContract = $younitedContract->id_external_younitedpay_contract;
        }

        // Younited refunds only an executed payment: before that, the order is cancelled, not refunded (SEC-16)
        if (self::isRefundableContract($younitedContract) === false) {
            $this->loggerservice->addLog(
                'No refund sent: the payment is not executed (contract not activated) or is cancelled',
                'Order ' . $idOrder,
                'error',
                $this
            );

            return false;
        }

        // Several partial refunds are legitimate: the guard is the amount left to refund, not is_withdrawn (SEC-14)
        $alreadyWithdrawn = round((float) $younitedContract->withdrawn_amount, 2);
        $refundable = round($this->getRefundableTotal($idOrder) - $alreadyWithdrawn, 2);
        if ($refundable <= 0) {
            $this->logAlreadyDone('withdraw contract', $idOrder);

            return true;
        }

        $amount = round((float) $amountWithdraw, 2);
        if ($amount <= 0) {
            $this->loggerservice->addLog(
                'No refund sent: amount to refund is ' . $amount,
                'Order ' . $idOrder,
                'info',
                $this
            );

            return true;
        }

        if ($amount > $refundable) {
            $this->loggerservice->addLog(
                sprintf('Refund of %s capped to %s (already refunded: %s)', $amount, $refundable, $alreadyWithdrawn),
                'Order ' . $idOrder,
                'info',
                $this
            );
            $amount = $refundable;
        }

        $clientBuildReturn = $this->buildClient($younitedContract->country_code, $idShop);
        if ($clientBuildReturn['success'] !== true) {
            return true;
        }

        // Same refund (same amount after the same refunded total) = same key, so a replay is not refunded twice
        $idempotencyKey = sprintf(
            '%s-%s-%d-%d',
            $younitedContract->id_cart,
            $refContract,
            (int) round($alreadyWithdrawn * 100),
            (int) round($amount * 100)
        );

        $body = (new RefundPayment())
                ->setPaymentId($younitedContract->payment_id)
                ->setAmount((float) $amount)
                ->setIdempotencyKey($idempotencyKey);

        $request = new RefundPaymentRequest();

        $response = $this->sendRequest($body, $request, 'withdraw contract', $younitedContract->payment_id);

        // Recorded only once Younited accepted it, so that a failed call can be sent again
        if (isset($response['success']) && $response['success'] === true) {
            $this->paymentrepository->addWithdrawnAmount($idOrder, $amount);
            $this->paymentrepository->withdrawnContract($younitedContract->id_order);
        }

        return true;
    }

    /**
     * Set the contract saved on table (Younited pay section on BO) to withdrawn
     *
     * @param int $idCart
     */
    public function setWithdrawnOnYounitedContract($idCart)
    {
        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $this->paymentrepository->getContractByCart($idCart);

        return $this->paymentrepository->withdrawnContract($younitedContract->id_order);
    }

    /**
     * Set the contract saved on table (Younited pay section on BO) to withdrawn
     *
     * @param int $idCart
     */
    public function setCancelOnYounitedContract($idCart)
    {
        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $this->paymentrepository->getContractByCart($idCart);

        return $this->paymentrepository->cancelContract($younitedContract->id_order);
    }

    /**
     * Total that can be refunded on the order: what was paid
     *
     * @param int $idOrder
     *
     * @return float
     */
    protected function getRefundableTotal($idOrder)
    {
        $order = new \Order((int) $idOrder);
        $totalPaid = (float) $order->getTotalPaid();
        if ($totalPaid <= 0) {
            $totalPaid = (float) $order->total_paid_tax_incl;
        }

        return round($totalPaid, 2);
    }

    /**
     * @param string $action
     * @param int $idOrder
     */
    protected function logAlreadyDone($action, $idOrder)
    {
        $this->loggerservice->addLog(
            'Nothing sent to Younited: ' . $action . ' already done',
            'Order ' . $idOrder,
            'info',
            $this
        );
    }

    /**
     * @param mixed $params
     *
     * @return float
     */
    public function calculatePartialRefund($params)
    {
        $amount = 0;

        if (empty($params['productList'])) {
            return $amount;
        }

        foreach ($params['productList'] as $product) {
            $amount += $product['amount'];
        }

        if (false == empty($params['partialRefundShippingCost'])) {
            $amount += $params['partialRefundShippingCost'];
        }

        // For prestashop version > 1.7.7
        if (false == empty($params['cancel_product'])) {
            $refundData = $params['cancel_product'];
            $amount += (float) str_replace(',', '.', $refundData['shipping_amount']);
        }

        $amount -= $this->calculatePartialDiscount($params);

        return $amount;
    }

    /**
     * @param mixed $params
     *
     * @return float
     */
    public function calculatePartialDiscount($params)
    {
        // $params differs according PS version
        $amount = 0;

        if (false == empty($params['refund_voucher_off'])) {
            if (false == empty($params['order_discount_price'])) {
                return (float) $params['order_discount_price'];
            }
        }

        if (false == empty($params['cancel_product']['voucher_refund_type'])) {
            if ($params['cancel_product']['voucher_refund_type'] == 1) {
                if ($params['order'] instanceof \Order) {
                    return (float) $params['order']->total_discounts_tax_incl;
                }
            }
        }

        return $amount;
    }

    /**
     * Activate the contract (capture: ExecutePayment) - Update the database and make a request to the API.
     * Every capture goes through here (automatic split payment, "delivered" order states): it is sent only for a
     * paid order (SEC-16)
     *
     * @param int $idOrder
     * @param int $idShop
     *
     * @return bool False when the capture was refused because the order is not paid
     */
    public function activateOrder($idOrder, $idShop)
    {
        /** @var YounitedPayContract younitedContract */
        $younitedContract = $this->paymentrepository->getContractByOrder($idOrder);

        // Flags are hydrated as strings ("0" / "1"): cast before comparing (SEC-14)
        if ((bool) $younitedContract->is_activated === true) {
            $this->logAlreadyDone('activate order', $idOrder);

            return true;
        }

        $order = $this->loadOrder($idOrder);
        if (self::isPaidOrder($order) === false) {
            $this->loggerservice->addLog(
                sprintf(
                    'No capture for order N°%d: order state %d (not paid) - check the order, then activate it manually',
                    (int) $idOrder,
                    (int) $order->current_state
                ),
                'Order ' . (int) $idOrder,
                'error',
                $this
            );

            return false;
        }

        $clientBuildReturn = $this->buildClient($younitedContract->country_code, $idShop);
        if ($clientBuildReturn['success'] !== true) {
            return true;
        }

        $this->loggerservice->addLog(
            'Set payment Id for execution to : ' . $younitedContract->payment_id,
            'Order ' . $idOrder,
            'Error',
            $this
        );

        $body = (new ExecutePayment())
            ->setId((string) $younitedContract->payment_id);

        $request = new ExecutePaymentRequest();

        $response = $this->sendRequest($body, $request->setModel($body), 'activate order', $younitedContract->payment_id);

        // Recorded only once Younited accepted it, so that a failed call can be sent again
        if (isset($response['success']) && $response['success'] === true) {
            $this->paymentrepository->activateContract($idOrder);
        }

        return true;
    }

    /**
     * Whether Younited can refund the payment of this contract: only once it is executed (activated), and as
     * long as it is not cancelled. A refunded contract was executed: PaymentRepository::withdrawnContract()
     * replaces is_activated by is_withdrawn, and a next partial refund is still allowed (SEC-16).
     *
     * @param YounitedPayContract|object|null $younitedContract
     *
     * @return bool
     */
    public static function isRefundableContract($younitedContract)
    {
        if (is_object($younitedContract) === false) {
            return false;
        }

        // Flags are hydrated as strings ("0" / "1"): cast before comparing (SEC-14)
        if ((bool) $younitedContract->is_canceled === true) {
            return false;
        }

        return (bool) $younitedContract->is_activated === true || (bool) $younitedContract->is_withdrawn === true;
    }

    /**
     * A capture is only sent for a paid order. Do not decide from a list of states to exclude: PrestaShop has
     * several unpaid states (PS_OS_ERROR, PS_OS_OUTOFSTOCK_UNPAID...) (SEC-16)
     *
     * @param \Order $order Order read again from the database
     *
     * @return bool
     */
    public static function isPaidOrder($order)
    {
        if ((int) $order->current_state <= 0) {
            return false;
        }
        if (method_exists('Order', 'cleanHistoryCache') === true) {
            // The history may have been read (and cached) before the last state of the order was added
            \Order::cleanHistoryCache();
        }

        return (bool) $order->hasBeenPaid();
    }

    /**
     * Order read again from the database, with its current state
     *
     * @param int $idOrder
     *
     * @return \Order
     */
    protected function loadOrder($idOrder)
    {
        return new \Order((int) $idOrder);
    }

    public function renderTemplate(\Order $order)
    {
        /** @var YounitedPayContract $younitedContract */
        $younitedContract = $this->getYounitedContract($order->id_cart);

        if ((int) $younitedContract->id_order !== (int) $order->id) {
            try {
                \Db::getInstance()->update(
                    YounitedPayContract::$definition['table'],
                    [
                        'id_order' => (int) $order->id,
                    ],
                    'id_cart = ' . (int) $order->id_cart
                );
            } catch (Exception $ex) {
                $this->loggerservice->addLog(
                    'Exception while linking order to younited contract: ' . $ex->getMessage(),
                    $order->reference,
                    'Error',
                    $this
                );
            }
        }
        \Context::getContext()->smarty->assign($this->getContractInformations($younitedContract));

        $template = _PS_MODULE_DIR_ . $this->module->name . '/views/templates/hook/displayAdminOrderContentOrder.tpl';

        return \Context::getContext()->smarty->fetch($template);
    }

    public function getContractInformations($younitedContract)
    {
        $dateState = $younitedContract->date_upd;
        $state = $this->l('Awaiting');
        $stateWithdrawn = false;
        $withdrawnAmount = $younitedContract->withdrawn_amount;
        switch (true) {
            case (bool) $younitedContract->is_activated === true:
                $dateState = $younitedContract->activation_date;
                $state = $this->l('Activated');
                break;

            case (bool) $younitedContract->is_withdrawn === true:
                $dateState = $younitedContract->withdrawn_date;
                $state = $this->l('Withdrawed');
                $stateWithdrawn = true;
                break;

            case (bool) $younitedContract->is_canceled === true:
                $dateState = $younitedContract->canceled_date;
                $state = $this->l('Canceled');
                break;
        }

        if (empty($younitedContract->payment_id) || is_null($younitedContract->payment_id)) {
            $idShop = (new \Order($younitedContract->id_order))->id_shop;
            $clientBuildReturn = $this->buildClient($younitedContract->country_code, $idShop);
            if ($clientBuildReturn['success'] === true) {
                $this->getPaymentIdFromLegacy($younitedContract);
            } else {
                $younitedContract->payment_id = 'Unknown - Error from API';
            }
        }

        return [
            'iso_lang' => \Context::getContext()->language->iso_code,
            'payment' => [
                'id' => $younitedContract->payment_id,
                'api_version' => (int) $younitedContract->api_version <= 0 ? '2024' : $younitedContract->api_version,
                'reference' => $younitedContract->id_external_younitedpay_contract,
                'date' => $younitedContract->date_add,
                'date_state' => $dateState,
                'status' => $state,
                'country_code' => $younitedContract->country_code,
                'withdrawn_amount' => ToolsYounited::formatPrice($withdrawnAmount),
                'is_withdrawn_confirmed' => $stateWithdrawn,
            ],
            'shop_url' => __PS_BASE_URI__,
            'logo_younitedpay_url' => 'modules/younitedpay/views/img/logo-younitedpay.png',
        ];
    }

    /**
     * Get YounitedPayContract by cart or Order
     *
     * @param int $id Id of the cart / order concerned
     * @param string $type Type of object concerned: 'cart' | 'order'
     */
    public function getYounitedContract($id, $type = 'cart')
    {
        if ($type === 'cart') {
            return $this->paymentrepository->getContractByCart($id);
        }
        if ($type === 'order') {
            return $this->paymentrepository->getContractByOrder($id);
        }

        return new YounitedPayContract();
    }

    /**
     * Retrieve paymentId with contract reference (new id)
     *
     * @param YounitedPayContract $younitedContract
     */
    protected function getPaymentIdFromLegacy(YounitedPayContract &$younitedContract)
    {
        $body = (new GetPaymentId())->setContractReference($younitedContract->id_external_younitedpay_contract);
        $response = $this->sendRequest($body, new GetPaymentIdRequest(), 'GetPaymentIdRequest');

        // The API data is in $response['response']; a failed call is never read as a payment id (SEC-30)
        $paymentId = isset($response['success'], $response['response']['paymentId']) && $response['success'] === true
            ? $response['response']['paymentId']
            : null;

        if (is_string($paymentId) === true && $paymentId !== '') {
            $younitedContract->payment_id = $paymentId;
            $this->paymentrepository->updatePaymentId($younitedContract->id_order, $paymentId);
        } else {
            $younitedContract->payment_id = 'Unknown - Not found';
        }
    }
}

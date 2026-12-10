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

use Mockery;
use PHPUnit\Framework\TestCase;
use YounitedpayAddon\Service\OrderService;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-13: an order state set because of a Younited notification only mirrors what Younited already did: the
 * order-status hook must not send cancel / refund / capture back to the API. The same state set by an employee does.
 */
class OrderStatusSyncTest extends TestCase
{
    /** @var \Mockery\MockInterface */
    private $orderService;

    /** @var mixed */
    private $savedDeliveredStates;

    /** @var int */
    private $deliveredState;

    protected function setUp(): void
    {
        $this->orderService = Mockery::mock(OrderService::class);
        $this->savedDeliveredStates = \Configuration::get(\Younitedpay::ORDER_STATE_DELIVERED);
        $this->deliveredState = (int) \Configuration::get('PS_OS_DELIVERED');
        \Configuration::updateValue(\Younitedpay::ORDER_STATE_DELIVERED, json_encode([(string) $this->deliveredState]));
    }

    protected function tearDown(): void
    {
        OrderService::setSyncFromYounited(false);
        \Configuration::updateValue(\Younitedpay::ORDER_STATE_DELIVERED, $this->savedDeliveredStates);
        Mockery::close();
    }

    public function testCancelFromANotificationIsNotSentBack()
    {
        $this->orderService->shouldNotReceive('cancelContract', 'activateOrder', 'withdrawnContract');

        OrderService::setSyncFromYounited(true);
        $this->hook()->actionOrderStatusPostUpdate($this->params((int) \Configuration::get('PS_OS_CANCELED')));

        $this->assertTrue(true);
    }

    public function testRefundFromANotificationIsNotSentBack()
    {
        $this->orderService->shouldNotReceive('cancelContract', 'activateOrder', 'withdrawnContract', 'getYounitedContract');

        OrderService::setSyncFromYounited(true);
        $this->hook()->actionOrderStatusPostUpdate($this->params((int) \Configuration::get('PS_OS_REFUND')));

        $this->assertTrue(true);
    }

    public function testDeliveredStateFromANotificationIsNotSentBack()
    {
        $this->orderService->shouldNotReceive('cancelContract', 'activateOrder', 'withdrawnContract');

        OrderService::setSyncFromYounited(true);
        $this->hook()->actionOrderStatusPostUpdate($this->params($this->deliveredState));

        $this->assertTrue(true);
    }

    public function testCancelByAnEmployeeIsSent()
    {
        $this->orderService->shouldReceive('cancelContract')->once()->with(10, 1, '');

        $this->hook()->actionOrderStatusPostUpdate($this->params((int) \Configuration::get('PS_OS_CANCELED')));

        $this->assertTrue(true);
    }

    public function testDeliveredStateByAnEmployeeAsksTheCapture()
    {
        $this->orderService->shouldReceive('activateOrder')->once()->with(10, 1);

        $this->hook()->actionOrderStatusPostUpdate($this->params($this->deliveredState));

        $this->assertTrue(true);
    }

    public function testOrderOfAnotherModuleIsIgnored()
    {
        $this->orderService->shouldNotReceive('cancelContract', 'activateOrder', 'withdrawnContract');

        $order = $this->order();
        $order->module = 'ps_wirepayment';
        $hook = new HookAdminOrderForTest(\Module::getInstanceByName('younitedpay'), $order, $this->orderService);
        $hook->actionOrderStatusPostUpdate($this->params((int) \Configuration::get('PS_OS_CANCELED')));

        $this->assertTrue(true);
    }

    private function hook()
    {
        return new HookAdminOrderForTest(\Module::getInstanceByName('younitedpay'), $this->order(), $this->orderService);
    }

    private function order()
    {
        return (object) ['id' => 10, 'id_shop' => 1, 'module' => 'younitedpay'];
    }

    private function params($idOrderState)
    {
        return ['id_order' => 10, 'newOrderStatus' => (object) ['id' => $idOrderState]];
    }
}

/**
 * Hook reading a given order and calling a given OrderService
 */
class HookAdminOrderForTest extends HookAdminOrder
{
    private $order;

    private $orderService;

    public function __construct($module, $order, $orderService)
    {
        parent::__construct($module);
        $this->order = $order;
        $this->orderService = $orderService;
    }

    protected function loadOrder($idOrder)
    {
        return $this->order;
    }

    protected function getOrderService()
    {
        return $this->orderService;
    }
}

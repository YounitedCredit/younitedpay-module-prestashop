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

use Mockery;
use PHPUnit\Framework\TestCase;
use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Repository\PaymentRepository;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-16: a split payment is executed (captured) only for a paid order. With a product out of stock, PrestaShop
 * moves an order in payment error to "Out of stock (unpaid)", which is not PS_OS_ERROR.
 */
class ActivateSplitPaymentTest extends TestCase
{
    /** @var \Mockery\MockInterface */
    private $orderService;

    protected function setUp(): void
    {
        $this->orderService = Mockery::mock(OrderService::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testOutOfStockUnpaidOrderIsNotCaptured()
    {
        $this->orderService->shouldNotReceive('activateOrder');

        $service = $this->service($this->order((int) \Configuration::get('PS_OS_OUTOFSTOCK_UNPAID'), 0));

        $this->assertFalse($service->activateSplitPayment($this->splitContract(), $this->orderReference()));
    }

    public function testPaymentErrorOrderIsNotCaptured()
    {
        $this->orderService->shouldNotReceive('activateOrder');

        $service = $this->service($this->order((int) \Configuration::get('PS_OS_ERROR'), 0));

        $this->assertFalse($service->activateSplitPayment($this->splitContract(), $this->orderReference()));
    }

    public function testOrderWithoutStateIsNotCaptured()
    {
        $this->orderService->shouldNotReceive('activateOrder');

        $service = $this->service($this->order(0, 1));

        $this->assertFalse($service->activateSplitPayment($this->splitContract(), $this->orderReference()));
    }

    /**
     * @dataProvider paidStates
     */
    public function testPaidOrderIsCaptured($stateKey)
    {
        $this->orderService->shouldReceive('activateOrder')->once()->with(10, 2);

        $service = $this->service($this->order((int) \Configuration::get($stateKey), 1));

        $this->assertTrue($service->activateSplitPayment($this->splitContract(), $this->orderReference()));
    }

    public function paidStates()
    {
        return [
            'payment accepted' => ['PS_OS_PAYMENT'],
            'out of stock (paid)' => ['PS_OS_OUTOFSTOCK_PAID'],
        ];
    }

    public function testLoanIsNeverCapturedAutomatically()
    {
        $this->orderService->shouldNotReceive('activateOrder');

        $contract = $this->splitContract();
        $contract->type = '12x - ' . YounitedPayContract::TYPE_LOAN_PAYMENT;
        $service = $this->service($this->order((int) \Configuration::get('PS_OS_PAYMENT'), 1));

        $this->assertFalse($service->activateSplitPayment($contract, $this->orderReference()));
        $this->assertSame(0, $service->loadedOrders);
    }

    /**
     * @param int $currentState
     * @param int $paidStatesInHistory Count of paid states in the history, as returned by Order::hasBeenPaid()
     *
     * @return \Mockery\MockInterface
     */
    private function order($currentState, $paidStatesInHistory)
    {
        $order = Mockery::mock(\Order::class);
        $order->id = 10;
        $order->id_shop = 2;
        $order->current_state = (string) $currentState;
        $order->shouldReceive('hasBeenPaid')->andReturn($paidStatesInHistory);

        return $order;
    }

    /**
     * @return \stdClass The order given by the caller (validateOrder): its state is read again from the database
     */
    private function orderReference()
    {
        return (object) ['id' => 10, 'id_shop' => 2];
    }

    /**
     * @return \stdClass Contract as hydrated by ObjectModel
     */
    private function splitContract()
    {
        return (object) [
            'id_order' => '10',
            'type' => '3x - ' . YounitedPayContract::TYPE_SPLIT_PAYMENT,
            'id_external_younitedpay_contract' => 'REF',
        ];
    }

    private function service($order)
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();

        return new PaymentServiceForSplitTest(
            $logger,
            Mockery::mock(PaymentRepository::class),
            Mockery::mock(\Younitedpay::class),
            $order,
            $this->orderService
        );
    }
}

/**
 * PaymentService reading a given order and executing through a given OrderService
 */
class PaymentServiceForSplitTest extends PaymentService
{
    /** @var int */
    public $loadedOrders = 0;

    /** @var \Order */
    private $order;

    /** @var OrderService */
    private $orderService;

    public function __construct(LoggerService $logger, PaymentRepository $repository, \Younitedpay $module, $order, $orderService)
    {
        parent::__construct($logger, $repository, $module);
        $this->order = $order;
        $this->orderService = $orderService;
    }

    protected function loadOrder($idOrder)
    {
        ++$this->loadedOrders;

        return $this->order;
    }

    protected function createOrderService()
    {
        return $this->orderService;
    }
}

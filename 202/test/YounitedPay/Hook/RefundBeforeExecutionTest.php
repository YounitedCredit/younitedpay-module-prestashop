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
use YounitedpayAddon\Service\LoggerService;
use YounitedpayAddon\Service\OrderService;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-16: Younited refunds only an executed payment. On the order page, a refund asked through Younited Pay (checkbox)
 * of an order whose contract is not activated is refused before PrestaShop writes anything (credit slip, stock,
 * refunded quantities), with a message shown to the merchant. Any other refund is a manual one: PrestaShop records it.
 */
class RefundBeforeExecutionTest extends TestCase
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

    public function testRefundOfANonActivatedOrderIsRefused()
    {
        $this->orderService->shouldReceive('getYounitedContract')->with(10, 'order')->andReturn($this->contract('0', '0', '0'));

        $formData = $this->formData();
        $exception = null;
        try {
            $this->hook()->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => &$formData]);
        } catch (\Exception $e) {
            $exception = $e;
        }

        $this->assertNotNull($exception, 'The refund must be refused');
        // Any other exception is swallowed by Hook::exec() outside debug mode, and the refund would go on
        $this->assertInstanceOf('PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface', $exception);
        $this->assertStringNotContainsString('&#039;', $exception->getMessage());
        $this->assertNoDocumentIsGenerated($formData);
    }

    /**
     * PrestaShop 8 swallows the exception of a hook: the form data alone must stop the refund, and the message is
     * shown as a flash error
     */
    public function testRefundIsStoppedWhenTheHookExceptionIsSwallowed()
    {
        $this->orderService->shouldReceive('getYounitedContract')->andReturn($this->contract('0', '0', '0'));

        $hook = $this->hook();
        $hook->moduleErrorShownByHook = false;
        $formData = $this->formData();
        $hook->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => &$formData]);

        $this->assertNoDocumentIsGenerated($formData);
        $this->assertCount(1, $hook->flashErrors);
        $this->assertStringNotContainsString('&#039;', $hook->flashErrors[0]);
    }

    /**
     * The refund command of the core refuses a refund that generates neither a credit slip nor a voucher, before
     * writing anything
     */
    public function testTheCoreRefusesARefundWithoutDocument()
    {
        $commandClass = 'PrestaShop\PrestaShop\Core\Domain\Order\Command\IssuePartialRefundCommand';
        if (class_exists($commandClass) === false) {
            $this->markTestSkipped('PrestaShop < 1.7.7');
        }

        $this->expectException('PrestaShop\PrestaShop\Core\Domain\Order\Exception\InvalidCancelProductException');
        new $commandClass(10, [], '0', false, false, false, 0);
    }

    public function testRefundOfACancelledOrderIsRefused()
    {
        $this->orderService->shouldReceive('getYounitedContract')->andReturn($this->contract('1', '0', '1'));

        $this->expectException('PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface');
        $this->hook()->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => []]);
    }

    public function activatedContracts()
    {
        return [
            'executed' => [$this->contract('1', '0', '0')],
            'already partially refunded' => [$this->contract('0', '1', '0')],
        ];
    }

    /**
     * @dataProvider activatedContracts
     */
    public function testRefundOfAnExecutedOrderGoesOn($contract)
    {
        $this->orderService->shouldReceive('getYounitedContract')->andReturn($contract);

        $formData = $this->formData();
        $this->assertNull($this->hook()->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => &$formData]));
        $this->assertSame($this->formData(), $formData);
    }

    /**
     * Without the checkbox the merchant refunds the customer on Younited's side: PrestaShop records it as usual
     */
    public function testManualRefundIsLeftToPrestaShop()
    {
        $this->orderService->shouldNotReceive('getYounitedContract');

        $hook = $this->hook();
        $hook->younitedRefundAsked = false;
        $formData = $this->formData();

        $this->assertNull($hook->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => &$formData]));
        $this->assertSame($this->formData(), $formData);
        $this->assertCount(0, $hook->flashErrors);
    }

    public function testCancellationOfProductsIsNotARefund()
    {
        $this->orderService->shouldNotReceive('getYounitedContract');

        $hook = $this->hook(HookAdminOrder::ROUTE_PRODUCT_CANCELLATION);

        $this->assertNull($hook->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => []]));
    }

    public function testOrderOfAnotherModuleIsIgnored()
    {
        $this->orderService->shouldNotReceive('getYounitedContract');

        $order = (object) ['id' => 10, 'id_shop' => 1, 'module' => 'ps_wirepayment'];
        $hook = new HookRefundForTest(\Module::getInstanceByName('younitedpay'), $order, $this->orderService, 'admin_orders_partial_refund');

        $this->assertNull($hook->actionBeforeUpdateCancelProductFormHandler(['id' => 10, 'form_data' => []]));
    }

    private function hook($route = 'admin_orders_partial_refund')
    {
        $order = (object) ['id' => 10, 'id_shop' => 1, 'module' => 'younitedpay'];

        return new HookRefundForTest(\Module::getInstanceByName('younitedpay'), $order, $this->orderService, $route);
    }

    private function formData()
    {
        return ['credit_slip' => true, 'voucher' => false, 'shipping_amount' => '0'];
    }

    private function assertNoDocumentIsGenerated(array $formData)
    {
        $this->assertFalse($formData['credit_slip']);
        $this->assertFalse($formData['voucher']);
    }

    /**
     * @return \stdClass Contract as hydrated by ObjectModel: flags are strings
     */
    private function contract($isActivated, $isWithdrawn, $isCanceled)
    {
        return (object) [
            'id_order' => '10',
            'is_activated' => $isActivated,
            'is_withdrawn' => $isWithdrawn,
            'is_canceled' => $isCanceled,
        ];
    }
}

/**
 * Hook reading a given order, route and OrderService
 */
class HookRefundForTest extends HookAdminOrder
{
    private $order;

    private $orderService;

    private $route;

    /** @var bool */
    public $moduleErrorShownByHook = true;

    /** @var bool Checkbox "Refund on YounitedPay" */
    public $younitedRefundAsked = true;

    /** @var array */
    public $flashErrors = [];

    public function __construct($module, $order, $orderService, $route)
    {
        parent::__construct($module);
        $this->order = $order;
        $this->orderService = $orderService;
        $this->route = $route;
    }

    protected function loadOrder($idOrder)
    {
        return $this->order;
    }

    protected function getOrderService()
    {
        return $this->orderService;
    }

    protected function getCurrentRoute()
    {
        return $this->route;
    }

    protected function isYounitedRefundAsked()
    {
        return $this->younitedRefundAsked;
    }

    protected function isModuleErrorShownByHook()
    {
        return $this->moduleErrorShownByHook;
    }

    protected function addFlashError($message)
    {
        $this->flashErrors[] = $message;
    }

    protected function getLoggerService()
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();

        return $logger;
    }
}

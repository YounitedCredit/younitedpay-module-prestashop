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
use YounitedPaySDK\Model\ArrayCollection;
use YounitedPaySDK\Model\NewAPI\Request\ExecutePayment;
use YounitedPaySDK\Model\NewAPI\Request\RefundPayment;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-14: the "already done" guards must match the flags as they are hydrated from the database ("0" / "1"),
 * and a contract action is recorded only when Younited accepted the call.
 * SEC-16: every capture (ExecutePayment) goes through activateOrder(), which refuses an unpaid order.
 * SEC-30: API data is read from the response wrapper, a failed call is never read as data.
 */
class OrderServiceIdempotencyTest extends TestCase
{
    /** @var \Mockery\MockInterface */
    private $repository;

    protected function setUp(): void
    {
        $this->repository = Mockery::mock(PaymentRepository::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testCancelIsSkippedWhenAlreadyCanceled()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_canceled' => '1']));
        $this->repository->shouldNotReceive('cancelContract');

        $service = $this->service(true);
        $service->cancelContract(10, 1, '');

        $this->assertCount(0, $service->sentBodies);
    }

    public function testCancelIsRecordedOnlyWhenAccepted()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_canceled' => '0']));
        $this->repository->shouldReceive('cancelContract')->once()->with(10);

        $service = $this->service(true);
        $service->cancelContract(10, 1, '');

        $this->assertCount(1, $service->sentBodies);
    }

    public function testFailedCancelIsNotRecorded()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_canceled' => '0']));
        $this->repository->shouldNotReceive('cancelContract');

        $service = $this->service(false);
        $service->cancelContract(10, 1, '');

        $this->assertCount(1, $service->sentBodies);
    }

    public function testActivationIsSkippedWhenAlreadyActivated()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_activated' => '1']));
        $this->repository->shouldNotReceive('activateContract');

        $service = $this->service(true);
        $service->activateOrder(10, 1);

        $this->assertCount(0, $service->sentBodies);
    }

    /**
     * Capture asked by a "delivered" order state for an order in payment error or out of stock (unpaid)
     */
    public function testActivationIsRefusedForAnUnpaidOrder()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_activated' => '0']));
        $this->repository->shouldNotReceive('activateContract');

        $service = $this->service(true, 100.0, $this->order((int) \Configuration::get('PS_OS_OUTOFSTOCK_UNPAID'), 0));

        $this->assertFalse($service->activateOrder(10, 1));
        $this->assertCount(0, $service->sentBodies);
    }

    public function testActivationIsRefusedForAnOrderWithoutState()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_activated' => '0']));
        $this->repository->shouldNotReceive('activateContract');

        $service = $this->service(true, 100.0, $this->order(0, 1));

        $this->assertFalse($service->activateOrder(10, 1));
        $this->assertCount(0, $service->sentBodies);
    }

    public function testActivationIsSentForAPaidOrder()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_activated' => '0']));
        $this->repository->shouldReceive('activateContract')->once()->with(10);

        $service = $this->service(true, 100.0, $this->order((int) \Configuration::get('PS_OS_PAYMENT'), 1));

        $this->assertTrue($service->activateOrder(10, 1));
        $this->assertCount(1, $service->sentBodies);
        $this->assertInstanceOf(ExecutePayment::class, $service->sentBodies[0]);
    }

    public function testLegacyPaymentIdIsReadFromTheResponseWrapper()
    {
        $this->repository->shouldReceive('updatePaymentId')->once()->with('10', 'payment-uuid-1');

        $service = $this->service(true);
        $service->nextResponse = ['success' => true, 'response' => new ArrayCollection(['paymentId' => 'payment-uuid-1'])];
        $contract = $this->legacyContract();
        $service->getPaymentIdFromLegacyForTest($contract);

        $this->assertSame('payment-uuid-1', $contract->payment_id);
    }

    /**
     * @dataProvider unusableLegacyResponses
     */
    public function testLegacyPaymentIdIsNotReadFromAnUnusableResponse($response)
    {
        $this->repository->shouldNotReceive('updatePaymentId');

        $service = $this->service(true);
        $service->nextResponse = $response;
        $contract = $this->legacyContract();
        $service->getPaymentIdFromLegacyForTest($contract);

        $this->assertSame('Unknown - Not found', $contract->payment_id);
    }

    public function unusableLegacyResponses()
    {
        return [
            'failed call' => [['success' => false, 'response' => new ArrayCollection(['paymentId' => 'payment-uuid-1'])]],
            'key at the wrong level' => [['success' => true, 'paymentId' => 'payment-uuid-1', 'response' => new ArrayCollection()]],
            'empty id' => [['success' => true, 'response' => new ArrayCollection(['paymentId' => ''])]],
            'not a string' => [['success' => true, 'response' => new ArrayCollection(['paymentId' => ['x']])]],
        ];
    }

    public function testRefundIsSkippedWhenEverythingIsRefunded()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn(
            $this->contract(['is_withdrawn' => '1', 'withdrawn_amount' => '100.000000'])
        );
        $this->repository->shouldNotReceive('addWithdrawnAmount');

        $service = $this->service(true, 100.0);
        $service->withdrawnContract(10, 1, '', 100.0);

        $this->assertCount(0, $service->sentBodies);
    }

    public function notRefundableContracts()
    {
        return [
            'accepted, not executed' => [['is_activated' => '0', 'is_withdrawn' => '0']],
            'cancelled' => [['is_canceled' => '1']],
        ];
    }

    /**
     * SEC-16: Younited refunds only an executed payment, the call would be refused (400 "incorrect status")
     *
     * @dataProvider notRefundableContracts
     */
    public function testRefundIsNotSentBeforeExecution(array $flags)
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract($flags));
        $this->repository->shouldNotReceive('addWithdrawnAmount', 'withdrawnContract');

        $service = $this->service(true, 100.0);

        $this->assertFalse($service->withdrawnContract(10, 1, '', 50.0));
        $this->assertCount(0, $service->sentBodies);
    }

    public function testRefundIsSentOnAnExecutedContract()
    {
        $this->repository->shouldReceive('getContractByOrder')->andReturn($this->contract(['is_activated' => '1']));
        $this->repository->shouldReceive('addWithdrawnAmount')->once()->with(10, 50.0);
        $this->repository->shouldReceive('withdrawnContract')->once()->with(10);

        $service = $this->service(true, 100.0);
        $service->withdrawnContract(10, 1, '', 50.0);

        $this->assertCount(1, $service->sentBodies);
    }

    public function testRefundableContract()
    {
        $this->assertTrue(OrderService::isRefundableContract($this->contract(['is_activated' => '1'])));
        $this->assertTrue(OrderService::isRefundableContract($this->contract(['is_withdrawn' => '1'])));
        $this->assertFalse(OrderService::isRefundableContract($this->contract([])));
        $this->assertFalse(OrderService::isRefundableContract($this->contract(['is_activated' => '1', 'is_canceled' => '1'])));
        $this->assertFalse(OrderService::isRefundableContract(null));
    }

    public function testSecondPartialRefundIsSentAndCappedToTheRest()
    {
        // is_withdrawn is already "1" after the first partial refund: it must not block the next one
        $this->repository->shouldReceive('getContractByOrder')->andReturn(
            $this->contract(['is_withdrawn' => '1', 'withdrawn_amount' => '30.000000'])
        );
        $this->repository->shouldReceive('addWithdrawnAmount')->once()->with(10, 70.0);
        $this->repository->shouldReceive('withdrawnContract')->once()->with(10);

        $service = $this->service(true, 100.0);
        $service->withdrawnContract(10, 1, '', 100.0);

        $this->assertCount(1, $service->sentBodies);
        /** @var RefundPayment $refund */
        $refund = $service->sentBodies[0];
        $this->assertSame(70.0, $refund->getAmount());
        $this->assertSame('5-REF-3000-7000', $refund->getIdempotencyKey());
    }

    /**
     * @param array $flags
     *
     * @return \stdClass Contract as hydrated by ObjectModel: every column is a string
     */
    private function contract(array $flags)
    {
        $contract = (object) [
            'id_order' => '10',
            'id_cart' => '5',
            'payment_id' => 'payment-id',
            'country_code' => 'FR',
            'id_external_younitedpay_contract' => 'REF',
            'is_activated' => '0',
            'is_canceled' => '0',
            'is_withdrawn' => '0',
            'withdrawn_amount' => '0.000000',
        ];
        foreach ($flags as $key => $value) {
            $contract->$key = $value;
        }

        return $contract;
    }

    /**
     * @param int $currentState
     * @param int $paidStatesInHistory As returned by Order::hasBeenPaid()
     *
     * @return \Mockery\MockInterface
     */
    private function order($currentState, $paidStatesInHistory)
    {
        $order = Mockery::mock(\Order::class);
        $order->id = 10;
        $order->current_state = (string) $currentState;
        $order->shouldReceive('hasBeenPaid')->andReturn($paidStatesInHistory);

        return $order;
    }

    /**
     * @return YounitedPayContract Contract created with the v1 API: no payment id yet
     */
    private function legacyContract()
    {
        $contract = new YounitedPayContract();
        $contract->id_order = '10';
        $contract->payment_id = null;
        $contract->id_external_younitedpay_contract = 'REF';

        return $contract;
    }

    private function service($apiSuccess, $refundableTotal = 100.0, $order = null)
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();

        return new OrderServiceForTest(
            $logger,
            $this->repository,
            Mockery::mock(\Younitedpay::class),
            $apiSuccess,
            $refundableTotal,
            $order
        );
    }
}

/**
 * OrderService without API or Order: records the bodies it would send
 */
class OrderServiceForTest extends OrderService
{
    /** @var array */
    public $sentBodies = [];

    /** @var array|null Answer of the next API call, instead of the default one */
    public $nextResponse;

    /** @var \Order|null */
    private $order;

    /** @var bool */
    private $apiSuccess;

    /** @var float */
    private $refundableTotal;

    public function __construct(LoggerService $logger, PaymentRepository $repository, \Younitedpay $module, $apiSuccess, $refundableTotal, $order = null)
    {
        parent::__construct($logger, $repository, $module);
        $this->apiSuccess = $apiSuccess;
        $this->refundableTotal = $refundableTotal;
        $this->order = $order;
    }

    public function getPaymentIdFromLegacyForTest(YounitedPayContract $contract)
    {
        $this->getPaymentIdFromLegacy($contract);
    }

    protected function loadOrder($idOrder)
    {
        return $this->order;
    }

    protected function buildClient($isoCode = '', $idShop = null)
    {
        return ['success' => true];
    }

    protected function sendRequest($body, $request, $type, $refContract = '')
    {
        $this->sentBodies[] = $body;

        if ($this->nextResponse !== null) {
            return $this->nextResponse;
        }

        return ['success' => $this->apiSuccess, 'response' => ''];
    }

    protected function getRefundableTotal($idOrder)
    {
        return $this->refundableTotal;
    }
}

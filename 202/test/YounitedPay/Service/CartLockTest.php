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
use YounitedpayAddon\Repository\PaymentRepository;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-15: the customer return and the webhook arrive together. The check of an existing order and its creation
 * run under a per-cart lock (GET_LOCK): while another request holds it, no order is created.
 */
class CartLockTest extends TestCase
{
    const TEST_CART = 999999904;

    /** @var \Db Second database connection: another request holding the lock */
    private $otherRequest;

    protected function setUp(): void
    {
        $class = \Db::getClass();
        $this->otherRequest = new $class(_DB_SERVER_, _DB_USER_, _DB_PASSWD_, _DB_NAME_, true);
    }

    protected function tearDown(): void
    {
        $this->otherRequest->getValue('SELECT RELEASE_LOCK(\'' . pSQL($this->service()->lockName(self::TEST_CART)) . '\')', false);
        // The connection is closed by Db::__destruct()
        $this->otherRequest = null;
        Mockery::close();
    }

    public function testNoOrderIsCreatedWhileAnotherRequestHoldsTheLock()
    {
        $service = $this->service();
        $this->assertSame(1, (int) $this->otherRequest->getValue(
            'SELECT GET_LOCK(\'' . pSQL($service->lockName(self::TEST_CART)) . '\', 0)',
            false
        ));

        $this->assertFalse($service->validateOrder($this->cart()));
        $this->assertSame(0, $service->lockedValidations);
    }

    public function testOrderIsCreatedUnderTheLockAndTheLockIsReleased()
    {
        $service = $this->service();

        $this->assertTrue($service->validateOrder($this->cart()));
        $this->assertSame(1, $service->lockedValidations);
        $this->assertTrue($service->lockWasHeld, 'the order is created while the lock is held');
        $this->assertSame(1, (int) \Db::getInstance()->getValue(
            'SELECT IS_FREE_LOCK(\'' . pSQL($service->lockName(self::TEST_CART)) . '\')',
            false
        ), 'the lock is released after the validation');
    }

    public function testLockIsReleasedWhenTheValidationFails()
    {
        $service = $this->service();
        $service->failValidation = true;

        try {
            $service->validateOrder($this->cart());
            $this->fail('The validation error is not hidden');
        } catch (\RuntimeException $e) {
            $this->assertSame('validation error', $e->getMessage());
        }

        $this->assertSame(1, (int) \Db::getInstance()->getValue(
            'SELECT IS_FREE_LOCK(\'' . pSQL($service->lockName(self::TEST_CART)) . '\')',
            false
        ));
    }

    private function cart()
    {
        return (object) ['id' => self::TEST_CART, 'id_customer' => 1];
    }

    private function service()
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();
        $repository = Mockery::mock(PaymentRepository::class);
        $repository->shouldReceive('getContractByCart')->andReturn((object) ['id_cart' => (string) self::TEST_CART]);

        return new PaymentServiceForLockTest($logger, $repository, Mockery::mock(\Younitedpay::class));
    }
}

/**
 * PaymentService whose order creation is recorded instead of calling PaymentModule::validateOrder()
 */
class PaymentServiceForLockTest extends PaymentService
{
    /** @var int */
    public $lockedValidations = 0;

    /** @var bool */
    public $lockWasHeld = false;

    /** @var bool */
    public $failValidation = false;

    public function lockName($idCart)
    {
        return $this->getCartLockName($idCart);
    }

    protected function getCartLockTimeout()
    {
        // Do not wait in the tests: a held lock is refused at once
        return 0;
    }

    protected function validateOrderLocked($cart, $younitedContract, $customer, $total)
    {
        ++$this->lockedValidations;
        $this->lockWasHeld = (int) \Db::getInstance()->getValue(
            'SELECT IS_USED_LOCK(\'' . pSQL($this->getCartLockName($cart->id)) . '\') = CONNECTION_ID()',
            false
        ) === 1;

        if ($this->failValidation === true) {
            throw new \RuntimeException('validation error');
        }

        return true;
    }
}

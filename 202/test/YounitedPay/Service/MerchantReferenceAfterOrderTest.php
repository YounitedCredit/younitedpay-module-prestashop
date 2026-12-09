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
 * SEC-16: the merchant reference and the split payment activation are sent once the order exists and the contract
 * is linked to it. confirmContract() resets is_activated: an activation sent before it (from actionValidateOrder)
 * was lost, and the next ExecutePayment was refused by Younited.
 */
class MerchantReferenceAfterOrderTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testMerchantReferenceIsSentAfterTheContractIsLinked()
    {
        $idOrder = (int) \Db::getInstance()->getValue('SELECT MAX(id_order) FROM `' . _DB_PREFIX_ . 'orders`');
        if ($idOrder <= 0) {
            $this->markTestSkipped('No order in the test shop');
        }

        $calls = [];
        $repository = Mockery::mock(PaymentRepository::class);
        $repository->shouldReceive('getOrderIdByCart')->andReturn($idOrder);
        $repository->shouldReceive('confirmContract')->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'confirmContract';

            return true;
        });

        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();
        $module = Mockery::mock(\Younitedpay::class);
        $module->currentOrder = 0;

        $service = new PaymentServiceForMerchantReferenceTest($logger, $repository, $module, $calls);
        $contract = (object) ['id_cart' => 5, 'id_order' => 0, 'payment_id' => 'payment-uuid-1'];

        $this->assertTrue($service->validateLocked((object) ['id' => 5], $contract));
        $this->assertSame(['confirmContract', 'updateMerchantReference'], $calls);
        $this->assertSame($idOrder, $service->sentOrderId);
        $this->assertSame($idOrder, (int) $contract->id_order);
    }
}

class PaymentServiceForMerchantReferenceTest extends PaymentService
{
    /** @var int */
    public $sentOrderId = 0;

    /** @var array */
    private $calls;

    public function __construct(LoggerService $logger, PaymentRepository $repository, \Younitedpay $module, array &$calls)
    {
        parent::__construct($logger, $repository, $module);
        $this->calls = &$calls;
    }

    public function validateLocked($cart, $contract)
    {
        return $this->validateOrderLocked($cart, $contract, null, 0);
    }

    public function updateMerchantReference($younitedContract, $order)
    {
        $this->calls[] = 'updateMerchantReference';
        $this->sentOrderId = (int) $order->id;

        return true;
    }
}

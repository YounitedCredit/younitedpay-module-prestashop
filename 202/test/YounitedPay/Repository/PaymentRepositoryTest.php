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

namespace YounitedpayAddon\Repository;

use PHPUnit\Framework\TestCase;
use YounitedpayAddon\Entity\YounitedPayContract;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-28: a payment id is an UUID, stored as a string (pSQL), never cast to a number
 */
class PaymentRepositoryTest extends TestCase
{
    const TEST_CART = 999999901;

    const TEST_ORDER = 999999902;

    /** @var YounitedPayContract */
    private $contract;

    protected function setUp(): void
    {
        $this->contract = new YounitedPayContract();
        $this->contract->id_cart = self::TEST_CART;
        $this->contract->id_order = self::TEST_ORDER;
        $this->contract->country_code = 'FR';
        $this->contract->api_version = '2024-01-01';
        $this->contract->add();
    }

    protected function tearDown(): void
    {
        $this->contract->delete();
    }

    /**
     * @dataProvider paymentIds
     */
    public function testPaymentIdIsStoredAsIs($paymentId)
    {
        (new PaymentRepository())->updatePaymentId(self::TEST_ORDER, $paymentId);

        $stored = (new PaymentRepository())->getContractByOrder(self::TEST_ORDER);
        $this->assertSame($paymentId, $stored->payment_id);
    }

    public function paymentIds()
    {
        return [
            'uuid' => ['3f2504e0-4f89-41d3-9a0c-0305e82c3301'],
            // A cast to float keeps "1234" and loses the rest
            'uuid starting with digits' => ['1234abcd-0000-4000-8000-000000000000'],
            'quote' => ["id-with-'quote"],
        ];
    }
}

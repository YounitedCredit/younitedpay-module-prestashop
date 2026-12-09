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

namespace YounitedpayAddon\Tests\Controller;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/payment.php';

/**
 * SEC-01 / SEC-35: the payment type of the request only selects an allowed value; a refused value is never used,
 * nor written to the logs as is
 */
class PaymentRequestTypeTest extends TestCase
{
    /** @var array */
    private $request;

    protected function setUp(): void
    {
        $this->request = [$_GET, $_POST];
        $_GET = ['module' => 'younitedpay'];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        list($_GET, $_POST) = $this->request;
    }

    /**
     * @dataProvider types
     */
    public function testRequestedType($type, $expected)
    {
        if ($type !== null) {
            $_GET['type'] = $type;
        }

        $this->assertSame($expected, (new PaymentControllerForTest())->requestedType());
    }

    public function types()
    {
        return [
            'default' => [null, 'PersonalLoan'],
            'loan' => ['PersonalLoan', 'PersonalLoan'],
            'split payment' => ['SplitPayment', 'SplitPayment'],
            'script' => ['<script>alert(1)</script>', null],
            'case' => ['splitpayment', null],
            'array' => [['SplitPayment'], null],
            'empty' => ['', null],
        ];
    }
}

class PaymentControllerForTest extends \YounitedpayPaymentModuleFrontController
{
    public function requestedType()
    {
        return $this->getRequestedType();
    }
}

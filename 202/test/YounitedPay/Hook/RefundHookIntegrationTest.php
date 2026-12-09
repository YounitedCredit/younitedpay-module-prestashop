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

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-16, through the real Hook::exec() of the running PrestaShop version: a refund asked through Younited Pay
 * (checkbox) of an order whose contract is not activated is stopped by the form data (no credit slip, no voucher),
 * whether this version lets the exception of the hook through (1.7.x, 9.x) or swallows it (8.x). A manual refund
 * (no checkbox) is left to PrestaShop.
 */
class RefundHookIntegrationTest extends TestCase
{
    /** @var int */
    private $idOrder = 0;

    /** @var string */
    private $savedModule = '';

    /** @var int */
    private $idContract = 0;

    protected function setUp(): void
    {
        $db = \Db::getInstance();
        $this->idOrder = (int) $db->getValue('SELECT MAX(id_order) FROM `' . _DB_PREFIX_ . 'orders`');
        if ($this->idOrder <= 0) {
            $this->markTestSkipped('No order in the test shop');
        }
        if ((int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'younitedpay_contract` WHERE id_order = ' . $this->idOrder) > 0) {
            $this->markTestSkipped('The newest order already has a Younited contract');
        }

        $this->savedModule = (string) $db->getValue('SELECT module FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $this->idOrder);
        $db->update('orders', ['module' => 'younitedpay'], 'id_order = ' . $this->idOrder);
        $db->insert('younitedpay_contract', [
            'id_cart' => (int) $db->getValue('SELECT id_cart FROM `' . _DB_PREFIX_ . 'orders` WHERE id_order = ' . $this->idOrder),
            'id_order' => $this->idOrder,
            'payment_id' => 'payment-uuid-test',
            'is_confirmed' => 1,
            'is_activated' => 0,
            'is_canceled' => 0,
            'is_withdrawn' => 0,
            'withdrawn_amount' => 0,
            'country_code' => 'FR',
        ]);
        $this->idContract = (int) $db->Insert_ID();
    }

    protected function tearDown(): void
    {
        unset($_POST['doPartialRefundYounitedPay']);
        if ($this->idContract > 0) {
            \Db::getInstance()->delete('younitedpay_contract', 'id_younitedpay_contract = ' . $this->idContract);
        }
        if ($this->idOrder > 0 && $this->savedModule !== '') {
            \Db::getInstance()->update('orders', ['module' => pSQL($this->savedModule)], 'id_order = ' . $this->idOrder);
        }
    }

    public function testFormDataStopsTheRefundWhateverTheVersion()
    {
        $this->assertTrue((bool) \Hook::isModuleRegisteredOnHook(
            \Module::getInstanceByName('younitedpay'),
            'actionBeforeUpdateCancelProductFormHandler',
            (int) \Context::getContext()->shop->id
        ), 'The hook must be registered at install');

        $_POST['doPartialRefundYounitedPay'] = '1';
        $formData = ['credit_slip' => true, 'voucher' => false, 'shipping_amount' => '0'];
        try {
            \Hook::exec('actionBeforeUpdateCancelProductFormHandler', ['form_data' => &$formData, 'id' => $this->idOrder]);
        } catch (\Exception $e) {
            // PrestaShop 1.7.x and 9.x let the refusal through: the controller shows its message
            $this->assertInstanceOf('PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface', $e);
        }

        $this->assertFalse($formData['credit_slip']);
        $this->assertFalse($formData['voucher']);
    }

    public function testManualRefundIsLeftToPrestaShop()
    {
        $formData = ['credit_slip' => true, 'voucher' => false, 'shipping_amount' => '0'];
        \Hook::exec('actionBeforeUpdateCancelProductFormHandler', ['form_data' => &$formData, 'id' => $this->idOrder]);

        $this->assertTrue($formData['credit_slip']);
    }
}

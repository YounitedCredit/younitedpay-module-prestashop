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

use Mockery;
use PHPUnit\Framework\TestCase;
use YounitedpayAddon\Service\LoggerService;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/validation.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/success.php';

/**
 * SEC-03: the order confirmation link carries the customer's secure_key. The return controllers are public and
 * take any id_cart: only the owner of the cart (customer of the visitor's cookie) gets the link.
 */
class OrderConfirmationOwnershipTest extends TestCase
{
    const OWNER = 7;

    const SECURE_KEY = '0123456789abcdef0123456789abcdef';

    const ORDER_URL = 'order-step-1-url';

    /** @var array */
    private $get;

    protected function setUp(): void
    {
        $this->get = $_GET;
        $_GET['module'] = 'younitedpay';
    }

    protected function tearDown(): void
    {
        $_GET = $this->get;
        Mockery::close();
    }

    /**
     * @dataProvider notOwners
     */
    public function testValidationGivesNoKeyToAnotherVisitor($visitorCustomerId)
    {
        $controller = new ValidationControllerForOwnershipTest($visitorCustomerId);

        $url = $controller->confirmationUrl($this->cart(), $this->customer(), self::ORDER_URL);

        $this->assertSame(self::ORDER_URL, $url);
    }

    public function testValidationGivesTheLinkToTheOwner()
    {
        $controller = new ValidationControllerForOwnershipTest(self::OWNER);

        $url = $controller->confirmationUrl($this->cart(), $this->customer(), self::ORDER_URL);

        $this->assertStringContainsString('key=' . self::SECURE_KEY, $url);
    }

    /**
     * @dataProvider notOwners
     */
    public function testSuccessGivesNoKeyToAnotherVisitor($visitorCustomerId)
    {
        $controller = new SuccessControllerForOwnershipTest($visitorCustomerId);

        $this->assertNull($controller->confirmationLink($this->cart(), $this->customer()));
    }

    public function testSuccessGivesTheLinkToTheOwner()
    {
        $controller = new SuccessControllerForOwnershipTest(self::OWNER);

        $this->assertStringContainsString('key=' . self::SECURE_KEY, $controller->confirmationLink($this->cart(), $this->customer()));
    }

    public function notOwners()
    {
        return [
            'anonymous visitor' => [0],
            'another customer' => [self::OWNER + 1],
        ];
    }

    private function cart()
    {
        // Values hydrated from the database are strings
        return (object) ['id' => '5', 'id_customer' => (string) self::OWNER];
    }

    private function customer()
    {
        return (object) ['id' => self::OWNER, 'secure_key' => self::SECURE_KEY];
    }
}

class ValidationControllerForOwnershipTest extends \YounitedpayValidationModuleFrontController
{
    public function __construct($visitorCustomerId)
    {
        parent::__construct();
        $this->visitorCustomerId = (int) $visitorCustomerId;

        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();
        $property = new \ReflectionProperty(\YounitedpayValidationModuleFrontController::class, 'loggerService');
        if (PHP_VERSION_ID < 80100) {
            // Needed before PHP 8.1 only (deprecated since 8.5)
            $property->setAccessible(true);
        }
        $property->setValue($this, $logger);
    }

    public function confirmationUrl($cart, $customer, $orderUrl)
    {
        return $this->getOrderConfirmationUrl($cart, $customer, $orderUrl);
    }
}

class SuccessControllerForOwnershipTest extends \YounitedpaySuccessModuleFrontController
{
    public function __construct($visitorCustomerId)
    {
        parent::__construct();
        $this->visitorCustomerId = (int) $visitorCustomerId;
    }

    public function confirmationLink($cart, $customer)
    {
        return $this->getOrderConfirmationLink($cart, $customer);
    }
}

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

namespace YounitedpayAddon\Utils;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-36: webhook parameters come from the signed URL only, never from a form body.
 * Reflected XSS on notification (test_webhook): only an allowlisted country code is accepted.
 */
class ToolsYounitedRequestTest extends TestCase
{
    /** @var array */
    private $get;

    /** @var array */
    private $post;

    protected function setUp(): void
    {
        $this->get = $_GET;
        $this->post = $_POST;
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->get;
        $_POST = $this->post;
    }

    public function testQueryValueIgnoresTheBody()
    {
        $_GET['widhdrawn'] = '1';
        $_GET['id_cart'] = '12';
        // A signed callback replayed in multipart/form-data with another action and another cart
        $_POST['cancel'] = '1';
        $_POST['id_cart'] = '34';

        $this->assertSame('12', ToolsYounited::getQueryValue('id_cart'));
        $this->assertSame('1', ToolsYounited::getQueryValue('widhdrawn'));
        $this->assertFalse(ToolsYounited::getQueryValue('cancel'));
        // Tools::getValue() reads the body first: this is what the controllers must not use
        $this->assertSame('34', \Tools::getValue('id_cart'));
    }

    public function testQueryValueDefaultAndArrays()
    {
        $_GET['country_code'] = ['FR'];

        $this->assertSame('FR', ToolsYounited::getQueryValue('missing', 'FR'));
        $this->assertSame('FR', ToolsYounited::getQueryValue('country_code', 'FR'));
    }

    public function testAllowedCountryCodes()
    {
        foreach (\Younitedpay::AVAILABLE_COUNTRIES as $country) {
            $this->assertSame($country, ToolsYounited::getAllowedCountryCode(strtolower($country)));
            $this->assertSame($country, ToolsYounited::getAllowedCountryCode($country));
        }
    }

    /**
     * @dataProvider refusedCountryCodes
     */
    public function testRefusedCountryCodes($countryCode)
    {
        $this->assertNull(ToolsYounited::getAllowedCountryCode($countryCode));
    }

    public function refusedCountryCodes()
    {
        return [
            'xss with entities' => ['<img src=x onerror=&#x61;&#x6c;&#x65;&#x72;&#x74;(1)>'],
            'script' => ['<script>alert(1)</script>'],
            'unknown country' => ['DE'],
            'empty' => [''],
            'suffix injection' => ['FR_PRODUCTION'],
            'not a string' => [['FR']],
            'false' => [false],
            'null' => [null],
        ];
    }
}

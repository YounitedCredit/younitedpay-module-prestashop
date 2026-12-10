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
use YounitedpayAddon\Repository\ConfigRepository;
use YounitedpayClasslib\Extensions\ProcessLogger\ProcessLoggerHandler;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-27: the URL of the test notification, which Younited calls and whose answer comes back to the back office,
 * is always the shop's own notification link, never a URL from the request (SSRF)
 */
class TestWebhookUrlTest extends TestCase
{
    /** @var array */
    private $request;

    protected function setUp(): void
    {
        $this->request = [$_GET, $_POST];
    }

    protected function tearDown(): void
    {
        list($_GET, $_POST) = $this->request;
        Mockery::close();
    }

    public function testUrlFromTheRequestIsIgnored()
    {
        $_POST['testWebHookURL'] = 'http://169.254.169.254/latest/meta-data/';
        $_GET['testWebHookURL'] = 'http://attacker.example/';

        $url = $this->service()->getTestWebhookUrl('fr');
        $expected = \Context::getContext()->link->getModuleLink('younitedpay', 'notification', [
            'id_cart' => 'test_webhook',
            'country_code' => 'fr',
        ]);

        $this->assertSame($expected, $url);
        $this->assertStringNotContainsString('169.254', $url);
        $this->assertStringNotContainsString('attacker', $url);
    }

    public function testUrlIsOnTheShopDomain()
    {
        $url = $this->service()->getTestWebhookUrl('IT');
        $shop = \Context::getContext()->shop;

        $this->assertContains(parse_url($url, PHP_URL_HOST), [$shop->domain, $shop->domain_ssl]);
        $this->assertStringContainsString('country_code=it', $url);
    }

    /**
     * @dataProvider refusedCountries
     */
    public function testCountryIsAllowlisted($country)
    {
        $this->assertFalse($this->service()->getTestWebhookUrl($country));
    }

    public function refusedCountries()
    {
        return [
            'not served' => ['DE'],
            'injection' => ['fr&id_cart=1'],
            'empty' => [''],
            'not a string' => [['FR']],
        ];
    }

    private function service()
    {
        return new ConfigService(
            Mockery::mock(ProcessLoggerHandler::class),
            Mockery::mock(ConfigRepository::class),
            \Module::getInstanceByName('younitedpay')
        );
    }
}

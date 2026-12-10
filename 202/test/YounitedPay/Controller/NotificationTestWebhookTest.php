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
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/validation.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/notification.php';
require_once __DIR__ . '/ControllerResponse.php';

/**
 * Reflected XSS on the unauthenticated test_webhook mode of the notification controller: the country code is
 * allowlisted and no request value is sent back. Parameters come from the signed URL only (SEC-35, SEC-36).
 * SEC-07: no signature is checked with an empty or publicly known secret, on the real notification path too.
 */
class NotificationTestWebhookTest extends TestCase
{
    const XSS_COUNTRY_CODE = '<img src=x onerror=&#x61;&#x6c;&#x65;&#x72;&#x74;(1)>';

    const TEST_SECRET = 'unit-test-webhook-secret-not-a-real-one';

    /** @var array */
    private $get;

    /** @var array */
    private $post;

    /** @var array Configuration values to restore, by key */
    private $savedConfiguration = [];

    protected function setUp(): void
    {
        $this->get = $_GET;
        $this->post = $_POST;
        $_GET = ['module' => 'younitedpay'];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $idShop = (int) \Context::getContext()->shop->id;
        foreach ($this->savedConfiguration as $key => $value) {
            if ($value === false) {
                \Configuration::deleteByName($key);
            } else {
                \Configuration::updateValue($key, $value, false, null, $idShop);
            }
        }
        $this->savedConfiguration = [];
        $_GET = $this->get;
        $_POST = $this->post;
    }

    public function testUnknownCountryCodeIsRefusedWithoutEcho()
    {
        $_GET['id_cart'] = 'test_webhook';
        $_GET['country_code'] = self::XSS_COUNTRY_CODE;

        $response = $this->runController();

        $this->assertSame(400, $response->httpCode);
        $this->assertSame('400 - Bad request', $response->body);
    }

    /**
     * The 503 answer is reachable by anyone (a country without secret): it must not contain the request value
     */
    public function testMissingSecretAnswerDoesNotContainTheCountryCode()
    {
        $this->setFrenchWebhookSecret('');
        $_GET['id_cart'] = 'test_webhook';
        $_GET['country_code'] = 'fr';

        $response = $this->runController();

        $this->assertSame(503, $response->httpCode);
        $this->assertSame('503 - Webhook secret not configured', $response->body);
    }

    public function testUnsignedTestWebhookIsRefused()
    {
        $this->setFrenchWebhookSecret(self::TEST_SECRET);
        $_GET['id_cart'] = 'test_webhook';
        $_GET['country_code'] = 'FR';

        $response = $this->runController();

        $this->assertSame(401, $response->httpCode);
        $this->assertStringStartsWith('401 - ', $response->body);
        $this->assertStringNotContainsString('<', $response->body);
    }

    /**
     * id_cart=test_webhook in a form body does not switch to the test mode: the request is authenticated as a
     * real notification (and refused, it is not signed)
     */
    public function testTestModeIsNotReadFromTheBody()
    {
        $this->setFrenchWebhookSecret(self::TEST_SECRET);
        $_POST['id_cart'] = 'test_webhook';
        $_POST['country_code'] = self::XSS_COUNTRY_CODE;

        $response = $this->runController();

        $this->assertSame(401, $response->httpCode);
        $this->assertSame('401 - Unauthorized', $response->body);
    }

    /**
     * @dataProvider unusableSecrets
     */
    public function testRealNotificationIsRefusedWithoutAUsableSecret($secret)
    {
        foreach (\Younitedpay::AVAILABLE_COUNTRIES as $country) {
            $this->setWebhookSecret($country, $secret);
        }
        $_GET['id_cart'] = '1';

        $response = $this->runController();

        $this->assertSame(503, $response->httpCode);
        $this->assertSame('503 - Webhook secret not configured', $response->body);
    }

    /**
     * @dataProvider unusableSecrets
     */
    public function testUnusableSecrets($secret)
    {
        $this->assertFalse(\Younitedpay::isWebhookSecretUsable($secret));
    }

    public function unusableSecrets()
    {
        $secrets = [
            'empty' => [''],
            'blank' => ['   '],
            'unset (false)' => [false],
            'null' => [null],
        ];
        foreach (\Younitedpay::KNOWN_WEBHOOK_SECRETS as $knownSecret) {
            $secrets['publicly known: ' . $knownSecret] = [$knownSecret];
        }

        return $secrets;
    }

    public function testRealSecretIsUsable()
    {
        $this->assertTrue(\Younitedpay::isWebhookSecretUsable(self::TEST_SECRET));
    }

    /**
     * @return ControllerResponse
     */
    private function runController()
    {
        $controller = new NotificationControllerForTest();
        try {
            $controller->initContent();
        } catch (ControllerResponse $response) {
            return $response;
        }

        $this->fail('The controller did not answer');
    }

    /**
     * Test (non production) mode for FR with the given webhook secret, in the current shop
     *
     * @param string $secret
     */
    private function setFrenchWebhookSecret($secret)
    {
        $this->setWebhookSecret('FR', $secret);
    }

    /**
     * Test (non production) mode for a country with the given webhook secret, in the current shop
     *
     * @param string $country
     * @param mixed $secret
     */
    private function setWebhookSecret($country, $secret)
    {
        $idShop = (int) \Context::getContext()->shop->id;
        $productionKey = \Younitedpay::PRODUCTION_MODE . '_' . $country;
        $secretKey = \Younitedpay::WEBHOOK_SECRET . '_' . $country;
        foreach ([$productionKey, $secretKey] as $key) {
            if (array_key_exists($key, $this->savedConfiguration) === false) {
                $this->savedConfiguration[$key] = \Configuration::get($key, null, null, $idShop);
            }
        }

        \Configuration::updateValue($productionKey, 0, false, null, $idShop);
        \Configuration::updateValue($secretKey, $secret, false, null, $idShop);
    }
}

/**
 * Notification controller whose answer is thrown instead of being sent (no exit)
 */
class NotificationControllerForTest extends \YounitedpayNotificationModuleFrontController
{
    protected function endResponse($message, $error = true, $httpCode = 200)
    {
        throw new ControllerResponse($message, $httpCode);
    }
}

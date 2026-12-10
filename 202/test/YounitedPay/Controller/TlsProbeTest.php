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
use YounitedpayAddon\Service\ConfigService;
use YounitedpayAddon\Utils\CacheYounited;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/testcurltls.php';
require_once __DIR__ . '/ControllerResponse.php';

/**
 * SEC-04: the TLS self-test probe is public, but answers only to the one-time token created by the module;
 * any other request gets the page-not-found answer of the shop
 */
class TlsProbeTest extends TestCase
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
        $cache = new CacheYounited();
        foreach (glob($cache->getDirectory() . ConfigService::TLS_PROBE_CACHE_PREFIX . '*') ?: [] as $file) {
            unlink($file);
        }
    }

    public function testTokenOfTheModuleIsAcceptedOnce()
    {
        $token = ConfigService::createTlsProbeToken();

        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $token));
        $this->assertTrue(ConfigService::consumeTlsProbeToken($token));
        $this->assertFalse(ConfigService::consumeTlsProbeToken($token), 'a token is valid once');
    }

    /**
     * @dataProvider refusedTokens
     */
    public function testOtherTokensAreRefused($token)
    {
        ConfigService::createTlsProbeToken();

        $this->assertFalse(ConfigService::consumeTlsProbeToken($token));
    }

    public function refusedTokens()
    {
        return [
            'unknown token' => [str_repeat('a', 32)],
            'missing' => [false],
            'empty' => [''],
            'not hexadecimal' => [str_repeat('z', 32)],
            'path' => ['../../config/settings.inc.php'],
            'array' => [[str_repeat('a', 32)]],
        ];
    }

    public function testExpiredTokenIsRefusedAndRemoved()
    {
        $token = ConfigService::createTlsProbeToken();
        $this->expireToken($token);

        $this->assertFalse(ConfigService::consumeTlsProbeToken($token));
        $this->assertSame([], $this->tokenFiles());
    }

    public function testExpiredTokensAreCleanedWhenANewOneIsCreated()
    {
        $this->expireToken(ConfigService::createTlsProbeToken());
        $this->assertCount(1, $this->tokenFiles());

        $token = ConfigService::createTlsProbeToken();

        $this->assertCount(1, $this->tokenFiles(), 'only the new token is left');
        $this->assertTrue(ConfigService::consumeTlsProbeToken($token));
    }

    public function testProbeWithoutTokenAnswersPageNotFound()
    {
        $response = $this->runProbe();

        $this->assertSame(404, $response->httpCode);
    }

    public function testProbeWithTheTokenAnswersOkOnce()
    {
        $_GET['token'] = ConfigService::createTlsProbeToken();

        $response = $this->runProbe();
        $this->assertSame(200, $response->httpCode);
        $this->assertSame('ok', $response->body);

        $this->assertSame(404, $this->runProbe()->httpCode, 'a replayed token is refused');
    }

    public function testTokenIsReadFromTheUrlOnly()
    {
        $_POST['token'] = ConfigService::createTlsProbeToken();

        $this->assertSame(404, $this->runProbe()->httpCode);
    }

    /**
     * @return ControllerResponse
     */
    private function runProbe()
    {
        $controller = new TlsProbeControllerForTest();
        try {
            $controller->initContent();
        } catch (ControllerResponse $response) {
            return $response;
        }

        $this->fail('The probe did not answer');
    }

    private function expireToken($token)
    {
        $cache = new CacheYounited();
        $cache->setExpiry(-60);
        $cache->set(ConfigService::TLS_PROBE_CACHE_PREFIX . hash('sha256', $token), hash('sha256', $token));
    }

    private function tokenFiles()
    {
        $cache = new CacheYounited();

        return glob($cache->getDirectory() . ConfigService::TLS_PROBE_CACHE_PREFIX . '*') ?: [];
    }
}

/**
 * Probe whose answers are thrown instead of being sent (no exit, no page rendering)
 */
class TlsProbeControllerForTest extends \YounitedpayTestcurltlsModuleFrontController
{
    protected function pageNotFound()
    {
        throw new ControllerResponse('', 404);
    }

    protected function endResponse($message)
    {
        throw new ControllerResponse($message, 200);
    }
}

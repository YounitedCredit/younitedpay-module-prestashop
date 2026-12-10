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
use YounitedpayAddon\Entity\YounitedPayContract;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/controllers/front/webhook.php';
require_once __DIR__ . '/ControllerResponse.php';

/**
 * SEC-36: the legacy webhook only reads id_cart from the signed URL. A signed callback replayed with another
 * id_cart (or action) in a multipart body must act on the cart of the URL, never on the one of the body.
 * SEC-07: a v1 contract whose country has no usable webhook secret is refused before any signature check.
 */
class LegacyWebhookParametersTest extends TestCase
{
    /** Cart id with no Younited contract */
    const UNKNOWN_CART = 999999999;

    /** Cart id of the v1 contract created by a test */
    const V1_CART = 999999903;

    /** @var array */
    private $get;

    /** @var array */
    private $post;

    protected function setUp(): void
    {
        $this->get = $_GET;
        $this->post = $_POST;
        $_GET = ['module' => 'younitedpay'];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->get;
        $_POST = $this->post;
    }

    public function testCartIdInTheBodyIsIgnored()
    {
        $_POST['id_cart'] = '1';
        $_POST['cancel'] = '1';

        $response = $this->runController();

        $this->assertSame(401, $response->httpCode);
        $this->assertSame('Access denied', $response->body);
        $this->assertSame('no cart id provided', $response->reason);
    }

    public function testCartIdOfTheUrlWinsOverTheBody()
    {
        $_GET['id_cart'] = (string) self::UNKNOWN_CART;
        $_POST['id_cart'] = '1';

        $response = $this->runController();

        $this->assertSame(401, $response->httpCode);
        $this->assertSame('Access denied', $response->body);
        $this->assertSame('no order found for cart ' . self::UNKNOWN_CART, $response->reason);
    }

    /**
     * @dataProvider unusableSecrets
     */
    public function testV1ContractWithoutUsableSecretIsRefused($secret)
    {
        $idShop = (int) \Context::getContext()->shop->id;
        $productionKey = \Younitedpay::PRODUCTION_MODE . '_FR';
        $secretKey = \Younitedpay::WEBHOOK_SECRET . '_FR';
        $savedProduction = \Configuration::get($productionKey, null, null, $idShop);
        $savedSecret = \Configuration::get($secretKey, null, null, $idShop);
        \Configuration::updateValue($productionKey, 0, false, null, $idShop);
        \Configuration::updateValue($secretKey, $secret, false, null, $idShop);

        $contract = new YounitedPayContract();
        $contract->id_cart = self::V1_CART;
        $contract->id_order = self::V1_CART;
        $contract->country_code = 'FR';
        $contract->api_version = \YounitedpayWebhookModuleFrontController::LEGACY_API_VERSION;
        $contract->add();

        try {
            $_GET['id_cart'] = (string) self::V1_CART;
            $_GET['cancel'] = '1';

            $response = $this->runController();
        } finally {
            $contract->delete();
            \Configuration::updateValue($productionKey, (int) $savedProduction, false, null, $idShop);
            \Configuration::updateValue($secretKey, $savedSecret === false ? '' : $savedSecret, false, null, $idShop);
        }

        $this->assertSame(401, $response->httpCode);
        $this->assertSame('Access denied', $response->body);
        $this->assertSame('webhook secret not configured for FR', $response->reason);
    }

    public function unusableSecrets()
    {
        $secrets = ['empty' => ['']];
        foreach (\Younitedpay::KNOWN_WEBHOOK_SECRETS as $knownSecret) {
            $secrets['publicly known: ' . $knownSecret] = [$knownSecret];
        }

        return $secrets;
    }

    /**
     * @return ControllerResponse
     */
    private function runController()
    {
        $controller = new LegacyWebhookControllerForTest();
        try {
            $controller->initContent();
        } catch (ControllerResponse $response) {
            return $response;
        }

        $this->fail('The controller did not answer');
    }
}

/**
 * Legacy webhook controller whose answer is thrown instead of being sent (no exit), with the refusal reason
 */
class LegacyWebhookControllerForTest extends \YounitedpayWebhookModuleFrontController
{
    protected function denyAccess($reason)
    {
        throw new ControllerResponse('Access denied', 401, $reason);
    }

    protected function endResponse($message, $error = true, $httpCode = 200)
    {
        throw new ControllerResponse($message, $httpCode);
    }
}

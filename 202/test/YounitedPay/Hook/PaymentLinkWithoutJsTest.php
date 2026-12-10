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

use Mockery;
use PHPUnit\Framework\TestCase;
use YounitedpayAddon\Repository\ConfigRepository;
use YounitedpayAddon\Service\ConfigService;
use YounitedpayAddon\Service\LoggerService;
use YounitedpayAddon\Service\ProductService;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-37: the payment link built by the server identifies the preselected offer completely, so that the payment
 * controller finds it without front.js (third-party checkout modules), split payment and down payment included.
 */
class PaymentLinkWithoutJsTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    public function testSplitPaymentLink()
    {
        $this->assertSame(
            ['maturity' => 3, 'type' => 'SplitPayment'],
            HookPayment::getPaymentLinkParameters($this->offers()[0])
        );
    }

    public function testDownPaymentLink()
    {
        $this->assertSame(
            ['maturity' => 4, 'type' => 'SplitPayment', 'down_payment' => 1],
            HookPayment::getPaymentLinkParameters($this->offers()[1])
        );
    }

    public function testLoanLink()
    {
        $this->assertSame(
            ['maturity' => 12, 'type' => 'PersonalLoan'],
            HookPayment::getPaymentLinkParameters($this->offers()[2])
        );
    }

    /**
     * Each offer, preselected at checkout, is found again by the payment controller from the link alone
     * (same reading of the parameters as YounitedpayPaymentModuleFrontController::getRequestedOffer())
     */
    public function testEveryPreselectedOfferIsFoundFromItsLink()
    {
        $productService = $this->productService();

        foreach ($this->offers() as $offer) {
            $parameters = HookPayment::getPaymentLinkParameters($offer);

            $found = $productService->findCheckoutOffer(
                1500.0,
                1,
                (int) $parameters['maturity'],
                (string) $parameters['type'],
                isset($parameters['down_payment'])
            );

            $this->assertSame($offer, $found, 'offer ' . $offer['maturity'] . 'x ' . $offer['type']);
        }
    }

    /**
     * Why the link must carry every parameter: with the maturity only, the payment controller looks for a
     * PersonalLoan without down payment, and refuses split and down payment offers when front.js does not run
     */
    public function testMaturityOnlyLinkDoesNotFindSplitOrDownPaymentOffers()
    {
        $productService = $this->productService();

        foreach ([$this->offers()[0], $this->offers()[1]] as $offer) {
            $this->assertNull(
                $productService->findCheckoutOffer(1500.0, 1, (int) $offer['maturity'], 'PersonalLoan', false)
            );
        }
    }

    /**
     * Offers as returned by ProductService::returnOffer(): amounts are formatted strings and the maturity of an
     * offer with a down payment counts the down payment as one installment
     *
     * @return array
     */
    private function offers()
    {
        return [
            ['maturity' => 3, 'type' => 'SplitPayment', 'down_payment_amount' => '0'],
            ['maturity' => 4, 'type' => 'SplitPayment', 'down_payment_amount' => '375'],
            ['maturity' => 12, 'type' => 'PersonalLoan', 'down_payment_amount' => '0'],
        ];
    }

    private function productService()
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();
        $configService = Mockery::mock(ConfigService::class);
        $configService->configRepository = Mockery::mock(ConfigRepository::class);

        return new ProductServiceWithOffers($logger, $configService, Mockery::mock(\Younitedpay::class), $this->offers());
    }
}

/**
 * ProductService returning fixed checkout offers (no API call)
 */
class ProductServiceWithOffers extends ProductService
{
    /** @var array */
    private $offers;

    public function __construct(LoggerService $logger, ConfigService $configService, \Younitedpay $module, array $offers)
    {
        parent::__construct($logger, $configService, $module);
        $this->offers = $offers;
    }

    public function getBestPrice($product_price, $selectedHook = 'widget', $idLang = null)
    {
        return ['template' => '', 'offers' => $this->offers, 'range_offers' => [], 'selectedOffer' => 0];
    }
}

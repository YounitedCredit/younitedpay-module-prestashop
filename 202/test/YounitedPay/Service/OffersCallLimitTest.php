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
use YounitedpayAddon\Utils\CacheYounited;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-06: the per-minute cap of GetPaymentOptions calls protects the API quota from the public widget, but an
 * anonymous visitor reaching it must not remove Younited Pay from the checkout. The widget quantity is bounded
 * everywhere it is read.
 */
class OffersCallLimitTest extends TestCase
{
    /** @var string */
    private $counterKey;

    protected function setUp(): void
    {
        $this->counterKey = 'offers_calls_' . (int) \Context::getContext()->shop->id;
        $this->removeCounter();
    }

    protected function tearDown(): void
    {
        $this->removeCounter();
        Mockery::close();
    }

    /**
     * CacheStorage::remove() gives a full path to cleanCacheDirectory(), which expects a file name pattern:
     * the counter file is deleted directly
     */
    private function removeCounter()
    {
        $cache = new CacheYounited();
        $file = $cache->getDirectory() . $this->counterKey . $cache->getExtension();
        if (is_file($file) === true) {
            unlink($file);
        }
    }

    public function testCheckoutIsNotCappedNorCounted()
    {
        $service = $this->service(false);

        $this->assertTrue($service->isOffersCallAllowedForTest(ProductService::CHECKOUT_HOOK));
        $this->assertSame(0, $service->counterReads);
    }

    /**
     * @dataProvider widgetHooks
     */
    public function testWidgetIsCapped($selectedHook)
    {
        $service = $this->service(false);

        $this->assertFalse($service->isOffersCallAllowedForTest($selectedHook));
        $this->assertSame(1, $service->counterReads);
    }

    public function widgetHooks()
    {
        return [
            'product controller' => ['widget'],
            'product page hook' => ['displayProductPriceBlock'],
            'cart page hook' => ['displayShoppingCartFooter'],
        ];
    }

    /**
     * Real counter (cache file) at the cap: the widget is refused, the checkout still gets its offers and does
     * not consume the widget budget
     */
    public function testCheckoutStillWorksWhenTheWidgetReachedTheCap()
    {
        $this->waitForStableMinute();
        $minute = date('YmdHi');
        $cache = new CacheYounited();
        $cache->set($this->counterKey, ['minute' => $minute, 'calls' => ProductService::MAX_OFFERS_CALLS_PER_MINUTE]);

        $service = $this->service(null);

        $this->assertFalse($service->isOffersCallAllowedForTest('widget'));
        $this->assertTrue($service->isOffersCallAllowedForTest(ProductService::CHECKOUT_HOOK));

        $counter = $cache->get($this->counterKey);
        $this->assertSame($minute, $counter['content']['minute']);
        // One more for the logged refusal of the widget, nothing for the checkout
        $this->assertSame(ProductService::MAX_OFFERS_CALLS_PER_MINUTE + 1, (int) $counter['content']['calls']);
    }

    public function testWidgetCallsAreCountedUntilTheCap()
    {
        $this->waitForStableMinute();
        $service = $this->service(null);

        for ($call = 1; $call <= ProductService::MAX_OFFERS_CALLS_PER_MINUTE; ++$call) {
            $this->assertTrue($service->isOffersCallAllowedForTest('widget'), 'call ' . $call);
        }
        $this->assertFalse($service->isOffersCallAllowedForTest('widget'));
    }

    /**
     * @dataProvider quantities
     */
    public function testWidgetQuantityIsBounded($qty, $allowed)
    {
        $this->assertSame($allowed, ProductService::isWidgetQuantityAllowed($qty));
    }

    public function quantities()
    {
        return [
            'zero' => [0, false],
            'negative' => [-5, false],
            'one' => [1, true],
            'bound' => [ProductService::MAX_WIDGET_QUANTITY, true],
            'over the bound' => [ProductService::MAX_WIDGET_QUANTITY + 1, false],
            'huge' => [1000000, false],
            'string from the request' => ['12', true],
        ];
    }

    /**
     * The counter is per minute: do not start a test in the last seconds of a minute
     */
    private function waitForStableMinute()
    {
        $second = (int) date('s');
        if ($second >= 55) {
            sleep(61 - $second);
        }
    }

    /**
     * @param bool|null $capAllows Answer of the cap, null for the real counter
     *
     * @return ProductServiceForLimitTest
     */
    private function service($capAllows)
    {
        $logger = Mockery::mock(LoggerService::class);
        $logger->shouldIgnoreMissing();
        $configService = Mockery::mock(ConfigService::class);
        $configService->configRepository = Mockery::mock(ConfigRepository::class);

        return new ProductServiceForLimitTest($logger, $configService, Mockery::mock(\Younitedpay::class), $capAllows);
    }
}

/**
 * ProductService exposing the cap decision; the counter can be replaced by a fixed answer
 */
class ProductServiceForLimitTest extends ProductService
{
    /** @var int */
    public $counterReads = 0;

    /** @var bool|null */
    private $capAllows;

    public function __construct(LoggerService $logger, ConfigService $configService, \Younitedpay $module, $capAllows)
    {
        parent::__construct($logger, $configService, $module);
        $this->capAllows = $capAllows;
    }

    public function isOffersCallAllowedForTest($selectedHook)
    {
        return $this->isOffersCallAllowedFor($selectedHook);
    }

    protected function isOffersCallAllowed()
    {
        ++$this->counterReads;

        return $this->capAllows === null ? parent::isOffersCallAllowed() : $this->capAllows;
    }
}

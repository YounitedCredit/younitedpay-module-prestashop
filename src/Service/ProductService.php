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

if (!defined('_PS_VERSION_')) {
    exit;
}

use Younitedpay;
use YounitedpayAddon\API\YounitedClient;
use YounitedpayAddon\Repository\ConfigRepository;
use YounitedpayAddon\Utils\CacheYounited;
use YounitedpayAddon\Utils\ToolsYounited;
use YounitedPaySDK\Model\NewAPI\PaymentOptionItem;
use YounitedPaySDK\Model\NewAPI\Request\GetOffers;
use YounitedPaySDK\Request\NewAPI\GetPaymentOptionsRequest;

class ProductService
{
    /** Maximum GetPaymentOptions calls per minute and per shop, see isOffersCallAllowed() */
    const MAX_OFFERS_CALLS_PER_MINUTE = 120;

    /** Highest quantity for which the widget asks offers (SEC-06): every quantity is a new amount, so a new API call */
    const MAX_WIDGET_QUANTITY = 100;

    /** Hook name used by the checkout (payment option, payment controller): never capped, see isOffersCallAllowed() */
    const CHECKOUT_HOOK = 'payment';

    public $module;

    /** @var \Context */
    private $context;

    /** @var LoggerService */
    protected $loggerservice;

    /** @var ConfigRepository */
    protected $configRepository;

    /** @var ConfigService */
    protected $configService;

    /** @var string */
    protected $selectedHook;

    public function __construct(
        LoggerService $loggerservice,
        ConfigService $configService,
        Younitedpay $module
    ) {
        $this->module = $module;
        $this->loggerservice = $loggerservice;
        $this->context = \Context::getContext();
        $this->configRepository = $configService->configRepository;
        $this->configService = $configService;
    }

    public function getBestPrice($product_price, $selectedHook = 'widget', $idLang = null)
    {
        $this->selectedHook = $selectedHook;
        if (\Tools::getValue('action') === 'refresh') {
            return $this->noOffers();
        }

        $client = new YounitedClient($this->context->shop->id, $idLang !== null ? $idLang : $this->context->language->id);
        if ($client->isCrendentialsSet() === false || $this->configRepository->checkIPWhitelist() === false || $client->shopCode === '') {
            return $this->noOffers();
        }

        /** @var \Currency $currency */
        $currency = new \Currency($this->context->cart->id_currency);
        if (array_search($currency->iso_code, Younitedpay::AVAILABLE_CURRENCIES) === false) {
            return $this->noOffers();
        }

        $productPrice = (float) \Tools::ps_round($product_price, 2);

        /** @var CacheYounited $cachestorage */
        $cachestorage = new CacheYounited();
        // One key for exist / isExpired / get / set (SEC-06): shop, language (country credentials) and amount
        $cacheKey = sprintf(
            'offers_%d_%d_%s',
            (int) $this->context->shop->id,
            (int) ($idLang !== null ? $idLang : $this->context->language->id),
            number_format($productPrice, 2, '.', '')
        );
        $cacheExists = $cachestorage->exist($cacheKey) && $cachestorage->isExpired($cacheKey) === false;

        $isRangeEnabled = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_RANGE_OFFERS);
        $minRange = $this->configRepository->getConfig(Younitedpay::MIN_RANGE_OFFERS, 0);
        $maxRange = $this->configRepository->getConfig(Younitedpay::MAX_RANGE_OFFERS, 0);
        $intervalRange = $this->configRepository->getConfig(Younitedpay::INTERVAL_RANGE_OFFERS, 1);
        $minInstall = (int) $this->configRepository->getConfig(Younitedpay::MIN_RANGE_INSTALMENT, 12);
        $maxInstall = (int) $this->configRepository->getConfig(Younitedpay::MAX_RANGE_INSTALMENT, 72);
        $widgetBorder = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_WIDGET_BORDERS, false);
        $loanPaymentMode = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_LOAN_PAYMENT, true);

        if ($loanPaymentMode === false) {
            $isRangeEnabled = false;
        }

        $offers = [];
        $rangeOffers = [];
        $isRangeForced = false;
        if ($cacheExists === true) {
            // An answer without offers is cached too: otherwise every request for that amount calls the API again
            $cacheInformations = $cachestorage->get($cacheKey);
            if (isset($cacheInformations['content']['offers'], $cacheInformations['content']['ranges']) === true) {
                $offers = $cacheInformations['content']['offers'];
                $rangeOffers = $cacheInformations['content']['ranges'];
                if (isset($cacheInformations['content']['range_enabled'])) {
                    $isRangeEnabled = (bool) $cacheInformations['content']['range_enabled'];
                    $isRangeForced = (bool) $cacheInformations['content']['range_forced'];
                }
            } else {
                $cacheExists = false;
            }
        }

        if ($cacheExists === false) {
            $maturities = $this->getAllMaturities($productPrice, $isRangeEnabled);

            if (count($maturities) > 5 && $isRangeEnabled === false) {
                $minInstall = (int) $maturities[0]['maturity'];
                $isRangeEnabled = true;
                $isRangeForced = true;
            }

            $maturitiesConfig = explode(',', $this->getMaturitiesConfiguration($maturities));
            $maturityRange = array_map('intval', $maturitiesConfig);
            sort($maturityRange);

            $configMaturities = ['List' => '24,36'];
            if ($isRangeEnabled && $isRangeForced === false) {
                $configMaturities = [
                    'Range' => [
                        'Min' => $minInstall > $maturityRange[0] ? $maturityRange[0] : $minInstall,
                        'Max' => $maxInstall,
                        'Step' => 1,
                    ],
                ];
            } else {
                $configMaturities = [
                    'List' => $this->getMaturitiesConfiguration($maturities),
                ];
            }

            if ($this->isApiCallNeeded($configMaturities, $productPrice) === false) {
                return $this->noOffers();
            }

            if ($this->isOffersCallAllowedFor($selectedHook) === false) {
                return $this->noOffers();
            }

            $body = (new GetOffers())->setShopCode($client->shopCode)->setAmount((string) $productPrice);
            if (isset($configMaturities['List'])) {
                $body->setMaturityList($configMaturities['List']);
            }
            if (isset($configMaturities['Range'])) {
                $body
                    ->setMaturityRangeStep($configMaturities['Range']['Step'])
                    ->setMaturityRangeMin($configMaturities['Range']['Min'])
                    ->setMaturityRangeMax($configMaturities['Range']['Max']);
            }

            $request = new GetPaymentOptionsRequest();

            try {
                $response = $client->sendRequest($body, $request);
            } catch (\Error $err) {
                $response = ['success' => false];
            } catch (\Exception $ex) {
                $response = ['success' => false];
            }

            if ($response['success'] === false) {
                return $this->noOffers();
            }

            $offers = $this->getValidOffers($response['response'], array_column($maturities, 'maturity'));

            if (count($offers) <= 5 && $isRangeForced) {
                $isRangeEnabled = false;
                $isRangeForced = false;
            }

            $rangeOffers = $isRangeEnabled === false ? [] : $this->getRangeOffers(
                $response['response'],
                $productPrice,
                $minRange,
                $maxRange,
                $intervalRange,
                $maturityRange
            );

            if (count($rangeOffers) === 0 && count($offers) > 0 && $isRangeEnabled) {
                $offers = [];
            }

            if (count($offers) <= 0 && count($rangeOffers) > 0) {
                $offers[] = $rangeOffers[0];
                $offers[] = $rangeOffers[count($rangeOffers) - 1];
            }

            $cachestorage->set($cacheKey, [
                'offers' => $offers,
                'ranges' => $rangeOffers,
                'range_enabled' => $isRangeEnabled,
                'range_forced' => $isRangeForced,
            ]);
        }

        $selectedOffer = 0;
        if (empty($offers) === false) {
            if ((int) $offers[0]['maturity'] < $minInstall) {
                $minInstall = (int) $offers[0]['maturity'];
            }
            foreach ($offers as $key => $oneOffer) {
                if ((int) $oneOffer['maturity'] === 36) {
                    $selectedOffer = $key;
                }
                if ((int) $oneOffer['maturity'] === 24 && $selectedOffer === 0) {
                    $selectedOffer = $key;
                }
            }
            if ($selectedOffer === 0) {
                $selectedOffer = count($offers) - 1;
            }
        }
        if (empty($rangeOffers) === false) {
            if ((int) $rangeOffers[count($rangeOffers) - 1]['maturity'] < $maxInstall) {
                $maxInstall = (int) $rangeOffers[count($rangeOffers) - 1]['maturity'];
            }
            if ((int) $rangeOffers[0]['maturity'] !== $minInstall) {
                $minInstall = (int) $rangeOffers[0]['maturity'];
            }
        }

        $template = 'module:younitedpay/views/templates/front/credit_propositions.tpl';

        $this->context->smarty->assign([
            'shop_url' => __PS_BASE_URI__,
            'iso_code' => \Context::getContext()->language->iso_code,
            'logo_younitedpay_url' => 'modules/younitedpay/views/img/logo-younitedpay.png',
            'logo_younitedpay_black_url' => 'modules/younitedpay/views/img/logo-younited-white-black.png',
            'logo_slider_black_url' => 'modules/younitedpay/views/img/range_slider_black.svg',
            'hook_younited' => $selectedHook,
            'offers' => $offers,
            'range_offers' => $rangeOffers,
            'show_ranges' => (int) $isRangeEnabled,
            'range_forced' => (int) $isRangeForced,
            'min_range' => (int) $minRange,
            'max_range' => (int) $maxRange,
            'selected_offer' => (int) $selectedOffer,
            'min_install' => $minInstall,
            'max_install' => $maxInstall,
            'widget_borders' => $widgetBorder,
        ]);

        return [
            'template' => $this->module->fetch($template),
            'offers' => $offers,
            'range_offers' => $rangeOffers,
            'selectedOffer' => $selectedOffer,
        ];
    }

    /**
     * Cap of the widget GetPaymentOptions calls per minute and per shop (SEC-06): the widget endpoint is public,
     * and this protects the merchant's Younited rate limit whatever the caller IP (an IP is not an identity, SEC-05).
     * Over the cap, no widget offers are shown until the next minute; amounts already cached are still served.
     * The checkout (CHECKOUT_HOOK) is not counted nor capped: it needs a cart with an address, and its amounts
     * are cached like the others.
     *
     * @param string $selectedHook
     *
     * @return bool
     */
    protected function isOffersCallAllowedFor($selectedHook)
    {
        // The checkout is never capped: an anonymous visitor reaching the widget cap must not remove
        // Younited Pay from the checkout of the other customers (SEC-06)
        if ($selectedHook === self::CHECKOUT_HOOK) {
            return true;
        }

        return $this->isOffersCallAllowed();
    }

    /**
     * Same bound everywhere the widget reads a quantity from the request (SEC-06)
     *
     * @param int $qty
     *
     * @return bool
     */
    public static function isWidgetQuantityAllowed($qty)
    {
        return (int) $qty >= 1 && (int) $qty <= self::MAX_WIDGET_QUANTITY;
    }

    /**
     * Counter of the widget calls of the current minute, per shop (one cache file)
     *
     * @return bool
     */
    protected function isOffersCallAllowed()
    {
        $cachestorage = new CacheYounited();
        // One counter file per shop, holding the current minute
        $counterKey = 'offers_calls_' . (int) $this->context->shop->id;
        $minute = date('YmdHi');
        $counter = $cachestorage->get($counterKey);
        $calls = isset($counter['content']['minute'], $counter['content']['calls']) && $counter['content']['minute'] === $minute
            ? (int) $counter['content']['calls']
            : 0;

        if ($calls >= self::MAX_OFFERS_CALLS_PER_MINUTE) {
            if ($calls === self::MAX_OFFERS_CALLS_PER_MINUTE) {
                $this->loggerservice->addLog(
                    'Offers calls limit reached (' . self::MAX_OFFERS_CALLS_PER_MINUTE . ' per minute): widget hidden until next minute',
                    'GetPaymentOptions',
                    'error',
                    $this
                );
                $cachestorage->set($counterKey, ['minute' => $minute, 'calls' => $calls + 1]);
            }

            return false;
        }

        $cachestorage->set($counterKey, ['minute' => $minute, 'calls' => $calls + 1]);

        return true;
    }

    protected function noOffers()
    {
        $isRangeEnabled = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_RANGE_OFFERS);
        $minRange = $this->configRepository->getConfig(Younitedpay::MIN_RANGE_OFFERS, 0);
        $maxRange = $this->configRepository->getConfig(Younitedpay::MAX_RANGE_OFFERS, 0);
        $minInstall = (int) $this->configRepository->getConfig(Younitedpay::MIN_RANGE_INSTALMENT, 12);
        $maxInstall = (int) $this->configRepository->getConfig(Younitedpay::MAX_RANGE_INSTALMENT, 72);
        $widgetBorder = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_WIDGET_BORDERS, false);

        $this->context->smarty->assign([
            'shop_url' => __PS_BASE_URI__,
            'iso_code' => \Context::getContext()->language->iso_code,
            'logo_younitedpay_url' => 'modules/younitedpay/views/img/logo-younitedpay.png',
            'logo_younitedpay_black_url' => 'modules/younitedpay/views/img/logo-younited-white-black.png',
            'logo_slider_black_url' => 'modules/younitedpay/views/img/range_slider_black.svg',
            'hook_younited' => $this->selectedHook,
            'offers' => [],
            'range_offers' => [],
            'show_ranges' => (int) $isRangeEnabled,
            'min_range' => (int) $minRange,
            'max_range' => (int) $maxRange,
            'selected_offer' => 0,
            'min_install' => $minInstall,
            'max_install' => $maxInstall,
            'widget_borders' => $widgetBorder,
        ]);

        return [
            'template' => $this->module->fetch('module:younitedpay/views/templates/front/credit_propositions.tpl'),
            'offers' => [],
            'range_offers' => [],
        ];
    }

    protected function getValidOffers($offers, $maturities)
    {
        $validOffers = [];
        $maturitiesIn = [];
        foreach ($offers as $offer) {
            /** @var PaymentOptionItem $offer */
            $maturityIn = (int) \Tools::ps_round($offer->getMaturityInMonths());
            if ($offer->getDownPaymentAmount() > 0) {
                ++$maturityIn;
            }
            if (in_array($maturityIn, $maturities) === true && in_array($maturityIn, $maturitiesIn) === false) {
                $maturitiesIn[] = $maturityIn;
                $validOffers[] = $this->returnOffer($offer);
            }
        }
        $this->sortOffers($validOffers);

        return $validOffers;
    }

    protected function getRangeOffers($offers, $productPrice, $minAmount, $maxAmount, $intervalRange, $maturityRange)
    {
        if ((int) $productPrice < (int) $minAmount) {
            return [];
        }

        if ((int) $productPrice > (int) $maxAmount && (int) $maxAmount > 0) {
            return [];
        }

        $validOffers = [];
        foreach ($offers as $offer) {
            if ((int) $offer->getMaturityInMonths() % (int) $intervalRange !== 0 && !in_array((int) $offer->getMaturityInMonths(), $maturityRange)) {
                continue;
            }

            $validOffers[] = $this->returnOffer($offer);
        }
        $this->sortOffers($validOffers);

        return $validOffers;
    }

    private function sortOffers(&$validOffers)
    {
        usort($validOffers, function ($a, $b) {
            return $a['maturity'] > $b['maturity'] ? 1 : -1;
        });
    }

    /**
     * Return offer for templates
     */
    protected function returnOffer(PaymentOptionItem $offer)
    {
        $data = [
            'maturity' => (int) $offer->getMaturityInMonths(),
            'installment_amount' => ToolsYounited::formatPrice($offer->getMonthlyInstallmentAmount()),
            'initial_amount' => ToolsYounited::formatPrice($offer->getRequestedAmount()),
            'down_payment_amount' => ToolsYounited::formatPrice($offer->getDownPaymentAmount()),
            'total_amount' => ToolsYounited::formatPrice($offer->getCreditTotalAmount()),
            'interest_total' => ToolsYounited::formatPrice($offer->getInterestsTotalAmount()),
            'fee_total' => ToolsYounited::formatPrice(0),
            'taeg' => ToolsYounited::formatPrice($offer->getAnnualPercentageRate()),
            'tdf' => ToolsYounited::formatPrice($offer->getAnnualDebitRate()),
            'type' => $offer->getType(),
            'installment' => [],
        ];

        $feeTotal = 0;
        if (is_array($offer->getInstallmentDetails()) === true) {
            foreach ($offer->getInstallmentDetails() as $installmentDetails) {
                $data['installment'][] = [
                    'installmentNumber' => (int) $installmentDetails->getInstallmentNumber(),
                    'dueDate' => $installmentDetails->getDueDate(),
                    'loanAmount' => ToolsYounited::formatPrice($installmentDetails->getLoanAmount()),
                    'feeAmount' => ToolsYounited::formatPrice($installmentDetails->getFeeAmount()),
                    'totalAmount' => ToolsYounited::formatPrice($installmentDetails->getTotalAmount()),
                ];
                if ($installmentDetails->getFeeAmount() > 0) {
                    $feeTotal += $installmentDetails->getFeeAmount();
                }
            }
            $data['fee_total'] = ToolsYounited::formatPrice($feeTotal);
        }

        if ($offer->getDownPaymentAmount() > 0) {
            ++$data['maturity'];
            $data['total_amount'] = $data['initial_amount'];
            $data['initial_amount'] = ToolsYounited::formatPrice($offer->getCreditTotalAmount());
        }

        return $data;
    }

    /**
     * Find, among the offers proposed at checkout for this amount, the one asked by the customer.
     * Offers come from the API filtered by the merchant configuration (maturities, loan / split payment),
     * exactly as the payment option shows them (HookPayment).
     *
     * @param float $amount Cart total
     * @param int $idLang Language used to select the country credentials
     * @param int $maturity Maturity sent by the payment option (an offer with down payment counts one more)
     * @param string $type PersonalLoan | SplitPayment
     * @param bool $withDownPayment
     *
     * @return array|null The offer, or null if no proposed offer matches
     */
    public function findCheckoutOffer($amount, $idLang, $maturity, $type, $withDownPayment)
    {
        $bestPrice = $this->getBestPrice($amount, self::CHECKOUT_HOOK, $idLang);
        $offers = array_merge(
            isset($bestPrice['offers']) ? $bestPrice['offers'] : [],
            isset($bestPrice['range_offers']) ? $bestPrice['range_offers'] : []
        );

        foreach ($offers as $offer) {
            $offerHasDownPayment = (float) $offer['down_payment_amount'] > 0;
            if ((int) $offer['maturity'] === (int) $maturity
                && (string) $offer['type'] === (string) $type
                && $offerHasDownPayment === (bool) $withDownPayment
            ) {
                return $offer;
            }
        }

        return null;
    }

    public function getAllMaturities($productPrice, $isRangeEnabled)
    {
        if ($isRangeEnabled === true) {
            // If range is enabled, return all maturities instead of filtering by price
            return $this->configRepository->getAllMaturities();
        }

        return $this->configRepository->getAllMaturities($productPrice);
    }

    public function isWhiteListedIP()
    {
        return $this->configRepository->checkIPWhitelist();
    }

    public function getMaturitiesConfiguration($maturities)
    {
        if (empty($maturities)) {
            return '36,24';
        }

        $splitPaymentMode = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_SPLIT_PAYMENT, false);
        $loanPaymentMode = (bool) $this->configRepository->getConfig(Younitedpay::SHOW_LOAN_PAYMENT, true);

        $config = [];
        foreach ($maturities as $oneMaturity) {
            if ($splitPaymentMode === false && $oneMaturity['type'] === 'S') {
                continue;
            }
            if ($loanPaymentMode === false && $oneMaturity['type'] === 'L') {
                continue;
            }

            $maturity = (int) $oneMaturity['maturity'];
            $config[] = $maturity;
        }

        return implode(',', $config);
    }

    /**
     * Check if we will have an API call for more than 10 euros / months
     * Will return true at first maturity that match the criteria to make the API call
     *
     * @param mixed $configMaturities List or ranges of maturities
     * @param float $productPrice
     *
     * @return bool
     */
    private function isApiCallNeeded($configMaturities, $productPrice)
    {
        $maturities = [];
        if (isset($configMaturities['List'])) {
            $maturities = explode(',', $configMaturities['List']);
        } else {
            $maturities = [$configMaturities['Range']['Min'], $configMaturities['Range']['Max']];
        }
        foreach ($maturities as $oneMaturity) {
            if ((int) $oneMaturity > 0) {
                $monthInstallment = (int) $productPrice / (int) $oneMaturity;
                if ((int) $monthInstallment >= 10) {
                    return true;
                }
            }
        }

        return false;
    }
}

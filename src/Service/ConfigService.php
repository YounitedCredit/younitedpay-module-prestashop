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

use Configuration;
use Language;
use Younitedpay;
use YounitedpayAddon\API\YounitedClient;
use YounitedpayAddon\Logger\ApiLogger;
use YounitedpayAddon\Repository\ConfigRepository;
use YounitedpayAddon\Utils\CacheYounited;
use YounitedpayClasslib\Extensions\ProcessLogger\ProcessLoggerHandler;
use YounitedpayClasslib\Utils\Translate\TranslateTrait;
use YounitedPaySDK\Model\NewAPI\Request\GetOffers;
use YounitedPaySDK\Model\NewAPI\WebHookIntegration;
use YounitedPaySDK\Request\NewAPI\GetMerchantRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentOptionsRequest;
use YounitedPaySDK\Request\NewAPI\ShopsRequest;
use YounitedPaySDK\Request\NewAPI\WebHooksIntegrationRequest;

class ConfigService
{
    use TranslateTrait;

    public $module;

    private $curl;

    /** @var \Context */
    private $context;

    /** @var ProcessLoggerHandler */
    protected $logger;

    /** @var ConfigRepository */
    public $configRepository;

    const DEF_MATURITIES = [10, 12, 24];

    /** Lifetime of a TLS self-test token, in seconds */
    const TLS_PROBE_TOKEN_TTL = 60;

    /** Cache key prefix of the TLS self-test tokens */
    const TLS_PROBE_CACHE_PREFIX = 'tls_probe_';

    public function __construct(
        ProcessLoggerHandler $logger,
        ConfigRepository $configRepository,
        Younitedpay $module
    ) {
        $this->module = $module;
        $this->logger = $logger;
        $this->context = \Context::getContext();
        $this->configRepository = $configRepository;
    }

    /**
     * Check TLS version 1.2 compability : CURL request to server
     */
    public function isTlsActive()
    {
        $return = [
            'status' => false,
            'error_message' => '',
        ];

        // The probe only answers to a one-time token created here (SEC-04)
        $token = self::createTlsProbeToken();
        $tls_server = $this->context->link->getModuleLink($this->module->name, 'testcurltls', ['token' => $token]);
        $response = $this->callCURL($tls_server);
        $curl = $this->curl;
        // Already consumed when the probe answered; removed here when the call failed
        (new CacheYounited())->remove(self::getTlsProbeCacheKey($token));

        if (trim($response) != 'ok') {
            $return['status'] = false;
            $curl_info = curl_getinfo($curl);
            if ($curl_info['http_code'] == 401) {
                $return['error_message'] = '401 Unauthorised - check htaccess and rights in server.';
            } else {
                $return['error_message'] = curl_error($curl);
            }

            $this->logger->openLogger();
            $this->logger->logError(
                $return['error_message'],
                (new \ReflectionClass($this))->getShortName(),
                null,
                'configuration - TLS test'
            );
            $this->logger->closeLogger();

            $return['error_message'] = $this->l('TLS call failed');
        } else {
            $return['status'] = true;
        }

        return $return;
    }

    /**
     * One-time token of the TLS self-test: the testcurltls probe answers "ok" only with it, so that the public
     * endpoint reveals nothing to other callers (SEC-04)
     *
     * @return string 32 hexadecimal characters
     */
    public static function createTlsProbeToken()
    {
        self::removeExpiredTlsProbeTokens();

        $bytes = function_exists('random_bytes') === true ? random_bytes(16) : openssl_random_pseudo_bytes(16);
        $token = bin2hex($bytes);

        $cache = new CacheYounited();
        $cache->setExpiry(self::TLS_PROBE_TOKEN_TTL);
        $cache->set(self::getTlsProbeCacheKey($token), hash('sha256', $token));

        return $token;
    }

    /**
     * Check a token of the TLS self-test and invalidate it: valid once, during TLS_PROBE_TOKEN_TTL seconds
     *
     * @param mixed $token Token of the request
     *
     * @return bool
     */
    public static function consumeTlsProbeToken($token)
    {
        if (is_string($token) === false || preg_match('/^[0-9a-f]{32}$/D', $token) !== 1) {
            return false;
        }

        $cache = new CacheYounited();
        $key = self::getTlsProbeCacheKey($token);
        if ($cache->exist($key) === false) {
            return false;
        }

        $isExpired = $cache->isExpired($key);
        $data = $cache->get($key);
        $cache->remove($key);

        return $isExpired === false
            && isset($data['content'])
            && is_string($data['content'])
            && hash_equals($data['content'], hash('sha256', $token));
    }

    /**
     * @param string $token Hexadecimal token (checked by the caller)
     *
     * @return string
     */
    protected static function getTlsProbeCacheKey($token)
    {
        return self::TLS_PROBE_CACHE_PREFIX . hash('sha256', (string) $token);
    }

    /**
     * Tokens of TLS tests that did not reach the probe
     */
    protected static function removeExpiredTlsProbeTokens()
    {
        $cache = new CacheYounited();
        foreach (glob($cache->getDirectory() . self::TLS_PROBE_CACHE_PREFIX . '*' . $cache->getExtension()) ?: [] as $file) {
            $key = basename($file, $cache->getExtension());
            if ($cache->isExpired($key) === true) {
                $cache->remove($key);
            }
        }
    }

    /**
     * Make a best price request to test if the API is connected
     *
     * @return array string message | array maturityList | bool status
     */
    public function isApiConnected()
    {
        $message = [];
        $shopCodeList = [];
        $maturityList = [];
        $status = [];
        $merchantCountryCode = [];
        $paymentsAvailables = [
            'loanPayment' => false,
            'splitPayment' => false,
        ];
        foreach (Younitedpay::AVAILABLE_COUNTRIES as $availableCountry) {
            $countryCode = strtolower($availableCountry);
            $langId = (int) Language::getIdByIso($countryCode);

            $client = new YounitedClient($this->context->shop->id, $langId);
            $client->setTestConfig($this->context->shop->id, $langId);
            $status[$countryCode] = [];

            if ($client->isCrendentialsSet() === false) {
                $message[$countryCode][] = '[' . $availableCountry . '] ' . $this->l('No credential saved');
                $status[$countryCode][] = 'no_credentials';
                continue;
            }

            if (empty($client->shopCode) === true) {
                $message[$countryCode][] = '[' . $availableCountry . '] ' . $this->l('No Shop Code saved');
                $status[$countryCode][] = 'no_shop_code';
            }

            $shopCodeList[$countryCode] = $this->getShopCodes($client);
            if (empty($shopCodeList[$countryCode]) === true) {
                $message[$countryCode][] = '[' . $availableCountry . '] ' . $this->l('Credentials error');
                $status[$countryCode][] = 'api_error';
                $client->shopCode = '';
            }

            $merchant[$countryCode] = $this->getMerchant($client);
            if (!empty($merchant[$countryCode]['countryCode']) && $countryCode !== strtolower($merchant[$countryCode]['countryCode'])) {
                $message[$countryCode][] = '[' . $availableCountry . '] ' . $this->l('Country Code error');
                $status[$countryCode][] = 'country_code_error';
                $merchantCountryCode[$countryCode] = $merchant[$countryCode]['countryCode'];
            }

            $body = (new GetOffers())->setShopCode($client->shopCode)
                ->setAmount('1500')
                ->setMaturityRangeStep(1)
                ->setMaturityRangeMin(1)
                ->setMaturityRangeMax(84);

            $request = new GetPaymentOptionsRequest();

            if (empty($client->shopCode) === false) {
                /** @var mixed $response */
                $response = $client->sendRequest($body, $request);

                if (empty($response) === true || $response['success'] === false) {
                    $message[$countryCode][] = '[' . $availableCountry . '] ' . $this->l('Offers response error');
                    $status[$countryCode][] = 'maturities_error';
                }
                if (empty($status[$countryCode]) === false) {
                    continue;
                }
                foreach ($response['response'] as $oneOffer) {
                    $maturity = (int) $oneOffer->getMaturityInMonths();
                    if (in_array($maturity, $maturityList) === false) {
                        $maturityList[] = $maturity;
                    }
                    $type = $oneOffer->getType() !== null ? $oneOffer->getType() : 'Loan';
                    if ($type === 'SplitPayment') {
                        $paymentsAvailables['splitPayment'] = true;
                    } else {
                        $paymentsAvailables['loanPayment'] = true;
                    }
                }
            }
        }

        if (empty($shopCodeList)) {
            return [
                'message' => $message,
                'maturityList' => self::DEF_MATURITIES,
                'shopCodeList' => $shopCodeList,
                'status' => $status,
                'merchantCountryCode' => $merchantCountryCode,
                'splitPaymentAvailable' => $paymentsAvailables['splitPayment'],
                'loanPaymentAvailable' => $paymentsAvailables['loanPayment'],
            ];
        }

        foreach ($status as $countryCode => $statusDetail) {
            if (empty($statusDetail)) {
                $status[$countryCode] = ['ok'];
                $message[$countryCode] = ['[' . strtoupper($countryCode) . '] ' . $this->l('Connexion Ok')];
            }
        }

        return [
            'message' => $message,
            'maturityList' => count($maturityList) > 0 ? $this->sortOffers($maturityList) : self::DEF_MATURITIES,
            'shopCodeList' => $shopCodeList,
            'status' => $status,
            'merchantCountryCode' => $merchantCountryCode,
            'splitPaymentAvailable' => $paymentsAvailables['splitPayment'],
            'loanPaymentAvailable' => $paymentsAvailables['loanPayment'],
        ];
    }

    public function callCURL($url)
    {
        if (defined('CURL_SSLVERSION_TLSv1_2') == false) {
            define('CURL_SSLVERSION_TLSv1_2', 6);
        }

        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($curl, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);

        $response = curl_exec($curl);
        $this->curl = $curl;

        $apiLogger = ApiLogger::getInstance();
        if ((bool) Configuration::get(Younitedpay::IS_FILE_LOGGER_ACTIVE) === true) {
            $apiLogger->log($this, $response, 'Config Response', false);
        }

        return $response;
    }

    public function checkSpecifications($isProductionMode)
    {
        $curlInfos = curl_version();
        $versionOpenSSL = defined('OPENSSL_VERSION_NUMBER') ? OPENSSL_VERSION_NUMBER : -1;
        $versionSSLCURL = $curlInfos !== false ? $curlInfos['version'] . ' ' . $curlInfos['ssl_version'] : '';

        $sslActivated = $this->isSslActive();
        $tlsCallCurl = $this->isTlsActive();
        $infoSSLTLS = $versionOpenSSL !== -1 && $sslActivated === true
        ? $this->l('SSL enabled')
        : $this->l('SSL not enabled on all the shop');
        $infoSSLTLS .= $tlsCallCurl['error_message'] !== '' ? ' - ' . $tlsCallCurl['error_message'] : '';

        $isApiConnected = $this->isApiConnected();

        $isApiConnectedStatus = false;
        $isApiConnectedMsg = [];
        $isApiConnectedSts = [];
        $isApiConnectedEnv = [];
        foreach (Younitedpay::AVAILABLE_COUNTRIES as $availableCountry) {
            $countryCode = strtolower($availableCountry);
            $isApiConnectedMsg[] = implode(' - ', $isApiConnected['message'][$countryCode]);
            $isApiConnectedSts[] = implode(' - ', $isApiConnected['status'][$countryCode]);
            $isApiConnectedEnv[] = ($isProductionMode[$countryCode] ? 'PROD' : 'TEST');
            if (in_array('no_credentials', $isApiConnected['status'][$countryCode]) || $isApiConnectedStatus) {
                continue;
            }
            $isApiConnectedStatus = in_array('ok', $isApiConnected['status'][$countryCode]);
        }

        return [
            'maturityList' => $isApiConnected['maturityList'],
            'shopCodeList' => $isApiConnected['shopCodeList'],
            'splitPaymentAvailable' => $isApiConnected['splitPaymentAvailable'],
            'loanPaymentAvailable' => $isApiConnected['loanPaymentAvailable'],
            'merchantCountryCode' => $isApiConnected['merchantCountryCode'],
            'connected' => $isApiConnectedStatus,
            'status' => $isApiConnected['status'],
            'specs' => [
                [
                    'name' => 'CURL',
                    'info' => $versionSSLCURL !== '' ? 'version v.' . $versionSSLCURL : $this->l('not installed'),
                    'ok' => $curlInfos !== false,
                ],
                [
                    'name' => 'SSL & TLS v1.2',
                    'info' => $infoSSLTLS,
                    'ok' => $versionOpenSSL !== -1 && $sslActivated === true && $tlsCallCurl['status'],
                ],
                [
                    'name' => $this->l('Encrypt functions'),
                    'info' => '',
                    'ok' => (bool) function_exists('hash_hmac'),
                ],
                [
                    'name' => $this->l('Connected to API'),
                    'info' => $isApiConnectedMsg,
                    'ok' => $isApiConnectedSts,
                    'env' => $isApiConnectedEnv,
                ],
            ],
        ];
    }

    public function getOrderStates()
    {
        $statesStatus = \OrderState::getOrderStates($this->context->language->id);

        $orderStates = ['selected' => [], 'unselected' => []];

        $idShop = \Context::getContext()->shop->id;
        $selectedOrders = Configuration::get(Younitedpay::ORDER_STATE_DELIVERED, null, null, $idShop);
        $aOrdersSel = json_decode($selectedOrders, true);
        if ($aOrdersSel == null || is_array($aOrdersSel) === false) {
            $aOrdersSel = [
                defined('_PS_OS_DELIVERED_')
                ? _PS_OS_DELIVERED_
                : Configuration::get('_PS_OS_DELIVERED_', null, null, $idShop),
            ];
        }

        foreach ($statesStatus as $aState) {
            if (!$aState['hidden'] && !$aState['deleted']) {
                $sSelected = in_array($aState['id_order_state'], $aOrdersSel) !== false ? 'selected' : 'unselected';
                $orderStates[$sSelected][] = [
                    'value' => $aState['id_order_state'],
                    'label' => $aState['name'],
                ];
            }
        }

        return [
            'unselected' => $orderStates['unselected'],
            'selected' => $orderStates['selected'],
        ];
    }

    public function isSslActive()
    {
        $idShop = \Context::getContext()->shop->id;

        return Configuration::get('PS_SSL_ENABLED', null, null, $idShop)
            && Configuration::get('PS_SSL_ENABLED_EVERYWHERE', null, null, $idShop);
    }

    public function getAllMaturities()
    {
        return $this->configRepository->getAllMaturities();
    }

    /**
     * Save maturities from configuration
     *
     * @param array $maturities
     * @param int $idShop
     */
    public function saveAllMaturities($maturities, $idShop)
    {
        $this->configRepository->saveAllMaturities($maturities, $idShop);
    }

    /**
     * Return Shop Codes list from API
     *
     * @param YounitedClient $client
     */
    public function getShopCodes($client)
    {
        if ($client->isCrendentialsSet() === false) {
            return [];
        }

        $request = new ShopsRequest();

        /** @var mixed $response */
        $response = $client->sendRequest(null, $request);

        if (empty($response) === true || $response['success'] === false) {
            return [];
        }
        $shopCodes = $response['response'];

        $shopCodesNames = [];
        foreach ($shopCodes as $oneShopCode) {
            if (isset($oneShopCode['name']) && isset($oneShopCode['code'])) {
                $shopCodesNames[] = [
                    'name' => $oneShopCode['name'],
                    'code' => $oneShopCode['code'],
                ];
            }
        }

        return $shopCodesNames;
    }

    /**
     * Return Merchant informations from API
     *
     * @param YounitedClient $client
     */
    public function getMerchant($client)
    {
        if ($client->isCrendentialsSet() === false) {
            return [];
        }

        $request = new GetMerchantRequest();

        /** @var mixed $response */
        $response = $client->sendRequest(null, $request);

        if (empty($response) === true || $response['success'] === false) {
            return [];
        }

        return $response['response'];
    }

    /**
     * Ask Younited to call the test mode of this shop's notification endpoint.
     * The URL is built here, never taken from the request: Younited calls it and returns the answer (SSRF, SEC-27).
     */
    public function testWebhook()
    {
        $country = strtoupper((string) \Tools::getValue('country'));
        $notificationUrl = $this->getTestWebhookUrl($country);
        if ($notificationUrl === false) {
            return false;
        }

        $client = new YounitedClient($this->context->shop->id, $this->context->language->id, [], $country);

        if ($client->isCrendentialsSet() === false || $client->shopCode === '') {
            return false;
        }

        $model = (new WebHookIntegration())->setWebhookUrl($notificationUrl);

        $response = $client->sendRequest($model, new WebHooksIntegrationRequest());
        $responseWebHook = $response;
        if (isset($response['response']['responseStatusCode'])) {
            $statutResponse = (int) substr($response['response']['responseBody'], 0, 3);
            $responseWebHook = [
                'status' => $statutResponse,
                'success' => $statutResponse === 200,
                'response' => $response['response']['responseBody'],
            ];
        }

        return json_encode($responseWebHook);
    }

    /**
     * URL sent to Younited for the test notification: always the shop's own notification link, never a URL from
     * the request (SSRF, SEC-27)
     *
     * @param mixed $country
     *
     * @return string|false false when the country is not one of Younitedpay::AVAILABLE_COUNTRIES
     */
    public function getTestWebhookUrl($country)
    {
        $country = is_string($country) === true ? strtoupper($country) : '';
        if (in_array($country, Younitedpay::AVAILABLE_COUNTRIES, true) === false) {
            return false;
        }

        return $this->context->link->getModuleLink($this->module->name, 'notification', [
            'id_cart' => 'test_webhook',
            'country_code' => strtolower($country),
        ]);
    }

    private function sortOffers($validOffers)
    {
        usort($validOffers, function ($a, $b) {
            return $a > $b ? 1 : -1;
        });

        return $validOffers;
    }

    /**
     * Check if at least one country is not in Production mode
     *
     * @param mixed $isProductionMode
     *
     * @return bool
     */
    public function isProductionModeAllcountries($isProductionMode)
    {
        foreach (Younitedpay::AVAILABLE_COUNTRIES as $availableCountry) {
            $countryCode = strtolower($availableCountry);
            if ($isProductionMode[$countryCode] === false) {
                return false;
            }
        }

        return true;
    }

    public function updateMaturitiesType()
    {
        $maturitiesInTypeLong = \Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'younitedpay_configuration` WHERE `type` IN ("LoanPayment", "SplitPayment")');
        if (empty($maturitiesInTypeLong) === true) {
            return;
        }
        \Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'younitedpay_configuration` SET `type` = "L" WHERE `type` = "LoanPayment"');
        \Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'younitedpay_configuration` SET `type` = "S" WHERE `type` = "SplitPayment"');
    }
}

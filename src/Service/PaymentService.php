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
use Customer;
use Younitedpay;
use YounitedpayAddon\API\YounitedClient;
use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Entity\YounitedPayPayment;
use YounitedpayAddon\Logger\ApiLogger;
use YounitedpayAddon\Model\CustomerExperience;
use YounitedpayAddon\Repository\PaymentRepository;
use YounitedpayClasslib\Utils\Translate\TranslateTrait;
use YounitedPaySDK\Adapter\PostPaymentAdapter;
use YounitedPaySDK\Model\Address;
use YounitedPaySDK\Model\ArrayCollection;
use YounitedPaySDK\Model\Basket;
use YounitedPaySDK\Model\BasketItem;
use YounitedPaySDK\Model\InitializeContract;
use YounitedPaySDK\Model\MerchantOrderContext;
use YounitedPaySDK\Model\MerchantUrls;
use YounitedPaySDK\Model\NewAPI\Request\GetPayment;
use YounitedPaySDK\Model\NewAPI\Request\UpdateMerchantReference;
use YounitedPaySDK\Model\NewAPI\TechnicalInformation;
use YounitedPaySDK\Model\PersonalInformation;
use YounitedPaySDK\Request\InitializeContractRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentRequest;
use YounitedPaySDK\Request\NewAPI\PostPaymentsRequest;
use YounitedPaySDK\Request\NewAPI\UpdateMerchantReferenceRequest;

class PaymentService
{
    use TranslateTrait;
    const PAYMENT_STATUS_ACCEPTED = 'Accepted';
    const PAYMENT_STATUS_EXECUTED = 'Executed';

    /** Maximum length of an address line sent to Younited, in characters */
    const ADDRESS_LINE_LENGTH = 38;

    /**
     * Mobile numbers by country: international prefix, national trunk prefix, number without prefix
     * (FR: 9 digits after the 0; IT: mobile numbers start with 3, 9 or 10 digits)
     */
    const CELL_PHONE_FORMATS = [
        'FR' => ['prefix' => '33', 'trunk' => '0', 'number' => '/^[67]\d{8}$/'],
        'IT' => ['prefix' => '39', 'trunk' => '', 'number' => '/^3\d{8,9}$/'],
    ];

    /** Seconds to wait for a concurrent order validation of the same cart (SEC-15) */
    const CART_LOCK_TIMEOUT = 20;

    public $module;

    /** @var \Context */
    private $context;

    /** @var YounitedClient */
    private $client;

    /** @var LoggerService */
    protected $loggerservice;

    /** @var PaymentRepository */
    protected $paymentrepository;

    /** @var string */
    protected $cellPhone;

    /** @var string */
    public $errorMessage;

    /** @var string */
    public $countryCode;

    /** @var float|string Cart total, sent as a JSON number (the SDK setter documents a string) */
    public $totalAmount;

    /** @var string */
    public $type;

    /** @var int */
    public $maturity;

    public function __construct(
        LoggerService $loggerservice,
        PaymentRepository $paymentrepository,
        Younitedpay $module
    ) {
        $this->module = $module;
        $this->loggerservice = $loggerservice;
        $this->paymentrepository = $paymentrepository;
        $this->context = \Context::getContext();
    }

    /**
     * Create contract payment with maturity choosed
     * The amount is always the cart total computed here, never a value coming from the request
     */
    public function createContract($maturity, $type = 'SplitPayment')
    {
        $cart = $this->context->cart;
        if (\Validate::isLoadedObject($cart) === false || (int) $cart->id_customer <= 0) {
            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Error with the cart. Please refresh your page.'),
            ];
        }

        // The API only works in EUR: the currency check of the payment option is bypassed by a direct call
        if ($this->isCurrencyAllowed($cart) === false) {
            $this->logError('Cart ' . (int) $cart->id . ' is not in an allowed currency', 'Payment refused');

            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Not available in this currency (only EUR)'),
            ];
        }

        $totalAmount = (float) $cart->getOrderTotal(true, \Cart::BOTH);
        if ($totalAmount <= 0) {
            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Error with the cart. Please refresh your page.'),
            ];
        }

        $customerAddress = new \Address($cart->id_address_invoice);
        $country = new \Country($customerAddress->id_country);
        $this->countryCode = strtoupper($country->iso_code);
        $langId = (int) \Language::getIdByIso($country->iso_code);
        $this->type = $type;
        $this->totalAmount = $totalAmount;
        $this->maturity = (int) $maturity;

        $isPhoneInternational = $this->isInternationalPhone($customerAddress);

        if ($isPhoneInternational === false) {
            return [
                'response' => $this->errorMessage,
                'status' => 0,
                'success' => false,
            ];
        }

        $client = new YounitedClient($this->context->shop->id, $langId, [], $this->countryCode);
        $this->client = $client;
        if ($client->isCrendentialsSet() === false || $client->shopCode === '') {
            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Please contact the shop owner payment is actually not possible'),
            ];
        }

        try {
            $response = $this->sendContractRequest($maturity, $totalAmount, $customerAddress, $client, $type);
        } catch (\PrestaShopDatabaseException $e) {
            $this->logError($e->getMessage(), 'sendContractRequest PrestaShopDatabaseException');
            $this->logError($e->getTraceAsString(), 'sendContractRequest PrestaShopDatabaseException');

            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Please contact the shop owner payment is actually not possible'),
            ];
        } catch (\PrestaShopException $e) {
            $this->logError($e->getMessage(), 'sendContractRequest PrestaShopException');
            $this->logError($e->getTraceAsString(), 'sendContractRequest PrestaShopException');

            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Please contact the shop owner payment is actually not possible'),
            ];
        } catch (\Exception $e) {
            $this->logError($e->getMessage(), 'sendContractRequest Exception');
            $this->logError($e->getTraceAsString(), 'sendContractRequest Exception');

            return [
                'success' => false,
                'status' => 0,
                'response' => $this->l('Please contact the shop owner payment is actually not possible'),
            ];
        }

        if ($response['success'] === false) {
            $this->logError('Bad response : ' . json_encode($response));

            return $response;
        }

        return $this->treatResponse($response);
    }

    /**
     * Younited Pay only works with the currencies of Younitedpay::AVAILABLE_CURRENCIES (EUR)
     *
     * @param \Cart $cart
     *
     * @return bool
     */
    public function isCurrencyAllowed($cart)
    {
        $currency = new \Currency((int) $cart->id_currency);

        return \Validate::isLoadedObject($currency) === true
            && in_array(strtoupper($currency->iso_code), Younitedpay::AVAILABLE_CURRENCIES, true) === true;
    }

    /**
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     * @throws \Exception
     */
    protected function sendContractRequest($maturity, $totalAmount, $customerAddress, YounitedClient $client, $type = 'PersonalLoan')
    {
        $customer = $this->context->customer;
        $country = new \Country($customerAddress->id_country);

        $birthdate = null;
        if (empty($customer->birthday) === false && $customer->birthday !== '0000-00-00') {
            $date = new \DateTimeImmutable($customer->birthday);
            $today = new \DateTimeImmutable('today');

            $minBirthdate = $today->modify('-80 years');
            $maxBirthdate = $today->modify('-18 years');

            if ($date > $minBirthdate && $date <= $maxBirthdate) {
                $birthdate = $date->format('Y-m-d');
            }
        }

        list($adresseStreet, $additionalAdress) = self::splitStreetLines(
            $customerAddress->address1,
            $customerAddress->address2,
            $customerAddress->other
        );

        $gender = self::getGenderCode($customer->id_gender);

        $address = (new Address())
            ->setStreetNumber('')
            ->setStreetName($adresseStreet)
            ->setAdditionalAddress($additionalAdress)
            ->setCity($customerAddress->city)
            ->setPostalCode($customerAddress->postcode)
            ->setCountryCode($country->iso_code);

        $personalInformation = (new PersonalInformation())
            ->setFirstName($customer->firstname)
            ->setLastName($customer->lastname)
            ->setGenderCode($gender)
            ->setEmailAddress($customer->email)
            ->setCellPhoneNumber($this->cellPhone)
            ->setBirthDate($birthdate)
            ->setAddress($address);

        $cartItems = $this->context->cart->getProducts();

        $basketItems = [];
        foreach ($cartItems as $productInCart) {
            $basketItems[] = (new BasketItem())
                ->setItemName($productInCart['name'])
                ->setQuantity((int) $productInCart['cart_quantity'])
                ->setUnitPrice((float) $productInCart['price']);
        }

        $basket = (new Basket())
            ->setBasketAmount((float) $totalAmount)
            ->setItems($basketItems);

        $merchantUrls = (new MerchantUrls())
            ->setOnApplicationFailedRedirectUrl($this->getLink('error'))
            ->setOnApplicationSucceededRedirectUrl($this->getLink('success'))
            ->setOnGrantedWebhookUrl($this->getLink('success', ['granted' => 1]))
            ->setOnCanceledWebhookUrl($this->getLink('webhook', ['cancel' => 1]))
            ->setOnWithdrawnWebhookUrl($this->getLink('webhook', ['widhdrawn' => 1]));

        $merchantOrderContext = (new MerchantOrderContext())
            ->setChannel('ONLINE')
            ->setMerchantReference((string) $this->context->cart->id);

        $body = (new InitializeContract())
            ->setRequestedMaturity((int) $maturity)
            ->setPersonalInformation($personalInformation)
            ->setBasket($basket)
            ->setMerchantUrls($merchantUrls)
            ->setMerchantOrderContext($merchantOrderContext);

        // Contracts are only created with API v2 (POST /payments): the v1 InitializeContract model above is the
        // adapter's input. No v1 fallback; the legacy `webhook` controller only serves contracts created before.
        $request = new InitializeContractRequest();

        $webhookUrl = $this->getLink('notification', ['id_cart' => $this->context->cart->id]);
        $redirectUrl = $this->getLink('validation', ['id_cart' => $this->context->cart->id]);
        /** @var PostPaymentAdapter $request */
        $request = $this->convertOldRequest($request->setModel($body), $client->shopCode, $webhookUrl, $redirectUrl);

        return $client->sendRequest($body, $request);
    }

    /**
     * @throws \Exception
     */
    private function convertOldRequest($oldRequest, $shopCode, $webhookUrl, $redirectUrl)
    {
        $technicalInformation = (new TechnicalInformation())->setWebhookNotificationUrl($webhookUrl);

        $customExperience = new CustomerExperience();
        $customExperience->setCustomerRedirectUrl($redirectUrl);

        if ($this->type === 'SplitPayment') {
            $customExperience->setExecutionMode('MANUAL');
        }

        /** @var PostPaymentsRequest $adapter */
        $adapter = (new PostPaymentAdapter())
            ->setShopCode($shopCode)
            ->setType($this->type)
            ->setInstallmentCount($this->maturity)
            ->setPurchaseAmount($this->totalAmount)
            ->setTechnicalInformation($technicalInformation)
            ->setCustomExperience($customExperience)
            ->convertInitializeContract($oldRequest);

        // Personal data (name, contact, birth date, address, basket) is masked before logging
        $this->loggerservice->addLogAPI(
            'New contract body:' . json_encode(ApiLogger::redact(json_decode((string) $adapter->getBody(), true))),
            'Info',
            $this
        );

        return $adapter;
    }

    protected function treatResponse($response)
    {
        /** @var ArrayCollection $responseObject */
        $responseObject = $response['response'];

        $contractRef = '';
        $paymentId = '';

        if (false === empty($responseObject['contractReference']) && false === empty($responseObject['redirectUrl'])) {
            $urlPayment = $responseObject['redirectUrl'];
            $contractRef = $responseObject['contractReference'];

            $this->saveContractInit($contractRef);
        } else {
            $urlPayment = $responseObject['paymentLink'];
            $paymentId = $responseObject['paymentId'];

            $getPaymentResponse = $this->getApiPaymentById($paymentId, 0, $this->countryCode);

            if ($getPaymentResponse !== false) {
                if (isset($getPaymentResponse['personalLoanPaymentDetails']['loanReference'])) {
                    $contractRef = $getPaymentResponse['personalLoanPaymentDetails']['loanReference'];
                }
                if (isset($getPaymentResponse['splitPaymentDetails']['loanReference'])) {
                    $contractRef = $getPaymentResponse['splitPaymentDetails']['loanReference'];
                }
                $apiVersion = $getPaymentResponse['apiVersion'];

                $this->saveContractInit($contractRef, $paymentId, $apiVersion);
            } else {
                $this->saveContractInit($contractRef, $paymentId, '2025-01-01');
            }
        }

        $this->savePaymentAttempt($contractRef, $paymentId);

        $response['url'] = $urlPayment;

        return $response;
    }

    /**
     * Cell phone sent to Younited: the first phone of the address (mobile first) that is a valid mobile number of the
     * address country, in international format. The phone is optional: Younited asks for it when none is sent.
     *
     * @param \Address $customerAddress
     *
     * @return bool Always true (no phone is not an error)
     */
    public function isInternationalPhone(\Address $customerAddress)
    {
        $this->cellPhone = '';
        $country = new \Country((int) $customerAddress->id_country);

        foreach ([$customerAddress->phone_mobile, $customerAddress->phone] as $phone) {
            $cellPhone = self::normalizeCellPhone($phone, $country->iso_code);
            if ($cellPhone !== '') {
                $this->cellPhone = $cellPhone;
                break;
            }
        }

        return true;
    }

    /**
     * Mobile number in international format (+<prefix><number>) for a country of Younitedpay::AVAILABLE_COUNTRIES,
     * from an international (+33 / 0033) or a national (06...) input, with or without separators (SEC-21)
     *
     * @param mixed $phone
     * @param string $countryIso Country of the address
     *
     * @return string '' when the number is not a valid mobile number of this country
     */
    public static function normalizeCellPhone($phone, $countryIso)
    {
        $formats = self::CELL_PHONE_FORMATS;
        $countryIso = strtoupper((string) $countryIso);
        if (is_string($phone) === false || isset($formats[$countryIso]) === false) {
            return '';
        }
        $format = $formats[$countryIso];

        $phone = preg_replace('/[\s.\-()\/]/', '', $phone);
        if (strpos($phone, '00') === 0) {
            $phone = '+' . substr($phone, 2);
        }

        if (strpos($phone, '+') === 0) {
            if (strpos($phone, '+' . $format['prefix']) !== 0) {
                return '';
            }
            $number = substr($phone, strlen($format['prefix']) + 1);
        } else {
            $number = $format['trunk'] !== '' && strpos($phone, $format['trunk']) === 0
                ? substr($phone, strlen($format['trunk']))
                : $phone;
        }

        return preg_match($format['number'], $number) === 1 ? '+' . $format['prefix'] . $number : '';
    }

    /**
     * Street on 38 characters, the rest (with the address complement) on 38 more characters. Lengths are in
     * characters (UTF-8), never in bytes: a byte cut breaks a character and then json_encode (SEC-21)
     *
     * @param string $address1
     * @param string $address2
     * @param string $other
     *
     * @return array [street, additional address]
     */
    public static function splitStreetLines($address1, $address2, $other)
    {
        $street = (string) $address1;
        $additional = '';
        if (mb_strlen($street, 'UTF-8') > self::ADDRESS_LINE_LENGTH) {
            $additional = mb_substr($street, self::ADDRESS_LINE_LENGTH, null, 'UTF-8') . ' ';
            $street = mb_substr($street, 0, self::ADDRESS_LINE_LENGTH, 'UTF-8');
        }
        $additional .= $address2 . ' ' . $other;

        if (mb_strlen($additional, 'UTF-8') > self::ADDRESS_LINE_LENGTH) {
            $additional = mb_substr($additional, 0, self::ADDRESS_LINE_LENGTH, 'UTF-8');
        }

        return [$street, $additional];
    }

    /**
     * Gender code from the PrestaShop gender of the customer: its type (0 male, 1 female), not its id, which
     * depends on the shop. IDs from the database are strings: cast before comparing (SEC-21)
     *
     * @param mixed $idGender
     *
     * @return string FEMALE or MALE
     */
    public static function getGenderCode($idGender)
    {
        if ((int) $idGender <= 0) {
            return 'MALE';
        }
        $gender = new \Gender((int) $idGender);

        return \Validate::isLoadedObject($gender) === true && (int) $gender->type === 1 ? 'FEMALE' : 'MALE';
    }

    protected function saveContractInit($contractRef, $contractPaymentId = null, $apiVersion = '2024-01-01')
    {
        /** @var YounitedPayContract $contractYounited */
        $contractYounited = $this->getContractByCart($this->context->cart->id);
        $contractYounited->payment_id = $contractPaymentId;
        $contractYounited->id_cart = $this->context->cart->id;
        $contractYounited->id_external_younitedpay_contract = $contractRef;
        $contractYounited->is_confirmed = false;
        $contractYounited->is_activated = false;
        $contractYounited->is_withdrawn = false;
        $contractYounited->is_canceled = false;
        $contractYounited->confirmation_date = '';
        $contractYounited->activation_date = '';
        $contractYounited->withdrawn_date = '';
        $contractYounited->withdrawn_amount = 0;
        $contractYounited->canceled_date = '';
        $type = $this->type === 'SplitPayment' ? YounitedPayContract::TYPE_SPLIT_PAYMENT : YounitedPayContract::TYPE_LOAN_PAYMENT;
        $contractYounited->type = $this->maturity . 'x - ' . $type;
        $contractYounited->api_version = $apiVersion;
        $contractYounited->client_id = substr($this->client->clientId, 0, 4) . '****' . substr($this->client->clientId, -4, 4);
        $invoiceAddress = new \Address($this->context->cart->id_address_invoice);
        $contractYounited->country_code = (new \Country($invoiceAddress->id_country))->iso_code;
        $contractYounited->save();
    }

    public function savePaymentAttempt($contractRef, $paymentId)
    {
        $younitedPayment = new YounitedPayPayment();
        $younitedPayment->payment_id = $paymentId;
        $younitedPayment->id_cart = $this->context->cart->id;
        $younitedPayment->id_external_younitedpay_contract = $contractRef;
        $younitedPayment->date_add = date('Y-m-d H:i:s');
        $younitedPayment->save();
    }

    /**
     * Get api payment by id
     *
     * @param string $paymentId
     *
     * @return bool|mixed False if nothing requested on the api payment id or error | Api Payment of id requested
     */
    public function getApiPaymentById($paymentId, $idCart = 0, $countryCode = '')
    {
        $idCart = $idCart > 0 ? $idCart : $this->context->cart->id;
        $younitedContract = $this->getContractByCart($idCart);
        $countryCode = $countryCode !== '' ? $countryCode : $younitedContract->country_code;
        $client = new YounitedClient($this->context->shop->id, $this->context->language->id, [], $countryCode);
        if ($client->isCrendentialsSet() === false) {
            return false;
        }

        $getPaymentRequestModel = (new GetPayment())->setId($paymentId);
        $getPaymentRequest = (new GetPaymentRequest())->setModel($getPaymentRequestModel);
        $getPaymentResponse = $client->sendRequest($getPaymentRequestModel, $getPaymentRequest);

        if ($getPaymentResponse['success'] === true) {
            $getPaymentResponse['response']['apiVersion'] = $getPaymentRequest->getApiVersion();

            return $getPaymentResponse['response'];
        }

        return false;
    }

    /**
     * Update Merchant Reference
     *
     * @param YounitedPayContract $younitedContract
     * @param \Order $order
     *
     * @return bool False if nothing requested on the api payment id or error | True if operation succeeded
     */
    public function updateMerchantReference($younitedContract, $order)
    {
        $paymentId = $younitedContract->payment_id;
        $merchantReference = $order->reference . '-' . $order->id;
        $idShop = isset($order->id_shop) ? $order->id_shop : ($this->context->shop->id > 0 ? $this->context->shop->id : 1);
        $client = new YounitedClient($idShop, $this->context->language->id, [], $younitedContract->country_code);
        if ($client->isCrendentialsSet() === false) {
            $this->loggerservice->addLogAPI('No credentials set for this shop :' . $idShop, 'Info', $this);

            return false;
        }
        $this->loggerservice->addLogAPI('Using credentials for shop N°' . $idShop, 'Info', $this);
        $this->loggerservice->addLogAPI('With paymentId: ' . $paymentId, 'Info', $this);

        try {
            if ((int) $younitedContract->id_order <= 0) {
                \Db::getInstance()->update(
                    'younitedpay_contract',
                    ['id_order' => $order->id],
                    'id_cart = ' . (int) $order->id_cart
                );
            }
            $updateMerchantReferenceRequestModel = (new UpdateMerchantReference())
                ->setPaymentId($paymentId)
                ->setMerchantReference($merchantReference);
            $updateMerchantReferenceRequest = (new UpdateMerchantReferenceRequest())->setModel($updateMerchantReferenceRequestModel);
            $updateMerchantReferenceResponse = $client->sendRequest($updateMerchantReferenceRequestModel, $updateMerchantReferenceRequest);
            if ($updateMerchantReferenceResponse['success'] === true) {
                // Only once the order has its state: activateSplitPayment() captures a paid order only (SEC-16)
                $this->activateSplitPayment($younitedContract, $order);
            } else {
                $this->logError(
                    sprintf(
                        'Error while updating merchant reference for contract reference: %s - Please activate it manually via dashboard or Shipped in order',
                        $younitedContract->id_external_younitedpay_contract
                    ),
                    'Error automatic Split payment activation'
                );
            }
        } catch (\Exception $ex) {
            $this->loggerservice->addLogAPI('[updateMerchantReference] Exception - ' . $ex->getMessage(), 'Info', $this);
            $this->loggerservice->addLogAPI('[updateMerchantReference] Trace - ' . $ex->getTraceAsString(), 'Info', $this);

            return false;
        }

        if ($updateMerchantReferenceResponse['success'] === true) {
            return true;
        }

        return false;
    }

    /**
     * Confirm that amount of cart and amount paid is the same
     *
     * @param \Cart $cart
     *
     * @return bool|float False if nothing requested on the cart or error | Amount of requested Credit for the cart
     */
    public function getCreditRequestedAmount($cart)
    {
        $younitedContract = $this->getContractByCart($cart->id);
        if (empty($younitedContract->id_cart) === true || $younitedContract->id_cart === 0) {
            return false;
        }

        $client = new YounitedClient($this->context->shop->id, $this->context->language->id, [], $younitedContract->country_code);
        if ($client->isCrendentialsSet() === false) {
            return false;
        }

        $getPaymentResponse = $this->getApiPaymentById($younitedContract->payment_id, $cart->id, $younitedContract->country_code);

        if (false === empty($getPaymentResponse) && $getPaymentResponse['amount'] && $getPaymentResponse['status']) {
            $statusOrderDone = [self::PAYMENT_STATUS_ACCEPTED, self::PAYMENT_STATUS_EXECUTED];
            if (in_array($getPaymentResponse['status'], $statusOrderDone) === false) {
                return false;
            }

            return (float) $getPaymentResponse['amount'];
        }

        return false;
    }

    /**
     * Validate and create Order when we have confirmation by API return
     *
     * @param \Cart $cart
     * @param \Customer $customer
     * @param float $total - amount paid given by Younited API
     *
     * @return bool Result of validation (false also when the cart lock could not be taken: retry later)
     */
    public function validateOrder($cart, $customer = null, $total = 0)
    {
        $younitedContract = $this->getContractByCart($cart->id);
        if (empty($younitedContract->id_cart) === true || $younitedContract->id_cart === 0) {
            return false;
        }

        // The customer return (validation / success) and the webhook arrive together: the check of an
        // existing order and its creation must not run concurrently for the same cart (SEC-15)
        $lockName = $this->getCartLockName($cart->id);
        if ($this->acquireCartLock($lockName) === false) {
            $this->logError('Cart ' . (int) $cart->id . ' is locked by another order validation', 'Order validation in progress');

            return false;
        }

        try {
            return $this->validateOrderLocked($cart, $younitedContract, $customer, $total);
        } finally {
            $this->releaseCartLock($lockName);
        }
    }

    /**
     * Create the order of the cart, or return the existing one. Must be called with the cart lock held.
     *
     * @param \Cart $cart
     * @param YounitedPayContract $younitedContract
     * @param \Customer|null $customer
     * @param float $total
     *
     * @return bool
     */
    protected function validateOrderLocked($cart, $younitedContract, $customer, $total)
    {
        // Read again under the lock: another request may have created the order while we waited
        $idExistingOrder = $this->paymentrepository->getOrderIdByCart((int) $cart->id);
        if ($idExistingOrder > 0) {
            $this->module->currentOrder = $idExistingOrder;
            if ((int) $younitedContract->id_order > 0) {
                return true;
            }

            // Order created but contract not linked (interrupted request): link it now
            $confirmed = $this->paymentrepository->confirmContract((int) $cart->id, $idExistingOrder);
            $order = new \Order($idExistingOrder);
            if (\Validate::isLoadedObject($order) === true) {
                $younitedContract->id_order = (int) $idExistingOrder;
                $this->updateMerchantReference($younitedContract, $order);
            }

            return $confirmed;
        }

        $extra_vars = [
            'transaction_id' => $younitedContract->id_external_younitedpay_contract,
            '{shop_domain}' => Configuration::get('PS_SHOP_DOMAIN'),
        ];

        $defaultDelivered = false !== getenv('_PS_OS_PAYMENT_') ? _PS_OS_PAYMENT_ : Configuration::getGlobalValue('PS_OS_PAYMENT');

        if (\Validate::isLoadedObject($customer) === false) {
            $customer = new Customer($cart->id_customer);
        }

        $orderCreated = $this->module->validateOrder(
            $cart->id,
            (int) $defaultDelivered,
            (float) $total,
            $this->l('Payment via Younited Pay') . ' (' . $younitedContract->country_code . ')',
            null,
            $extra_vars,
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );

        if ($orderCreated === true) {
            $confirmed = $this->paymentrepository->confirmContract((int) $cart->id, $this->module->currentOrder);

            // After confirmContract(), which resets is_activated: the merchant reference, then the split payment
            // activation, are sent once the order has its final state, never from actionValidateOrder (SEC-16)
            $order = new \Order((int) $this->module->currentOrder);
            if (\Validate::isLoadedObject($order) === true) {
                $younitedContract->id_order = (int) $order->id;
                $this->updateMerchantReference($younitedContract, $order);
            }

            return $confirmed;
        }

        return false;
    }

    /**
     * MySQL lock names are server-wide (max 64 characters): scope them to this shop database
     *
     * @param int $idCart
     *
     * @return string
     */
    protected function getCartLockName($idCart)
    {
        return 'ypay_' . md5(_DB_NAME_ . _DB_PREFIX_) . '_' . (int) $idCart;
    }

    /**
     * Wait for the cart lock: a concurrent validation finishes and this one then finds its order
     *
     * @param string $lockName
     *
     * @return bool
     */
    protected function acquireCartLock($lockName)
    {
        $result = \Db::getInstance()->getValue(
            'SELECT GET_LOCK(\'' . pSQL($lockName) . '\', ' . (int) $this->getCartLockTimeout() . ')',
            false
        );

        return (int) $result === 1;
    }

    /**
     * @return int Seconds to wait for the lock of a cart
     */
    protected function getCartLockTimeout()
    {
        return self::CART_LOCK_TIMEOUT;
    }

    /**
     * @param string $lockName
     */
    protected function releaseCartLock($lockName)
    {
        \Db::getInstance()->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')', false);
    }

    /**
     * Execute a split payment automatically, only for a paid order: PrestaShop puts the order in PS_OS_ERROR
     * (or PS_OS_OUTOFSTOCK_UNPAID with a product out of stock) when the amount paid differs from the cart total (SEC-16)
     *
     * @param YounitedPayContract $younitedContract
     * @param \Order $order
     *
     * @return bool True if the activation was requested
     */
    public function activateSplitPayment($younitedContract, $order)
    {
        if (strpos((string) $younitedContract->type, '- S') === false) {
            $this->loggerservice->addLog('Not in split Payment - no automatic activation');

            return false;
        }

        // Only a paid order is captured. Excluding PS_OS_ERROR is not enough: with a product out of stock,
        // PrestaShop moves an order in payment error to PS_OS_OUTOFSTOCK_UNPAID (SEC-16).
        // OrderService::activateOrder() checks it again, for the captures that do not come from here.
        $orderToCapture = $this->loadOrder((int) $order->id);
        $currentState = (int) $orderToCapture->current_state;
        if (OrderService::isPaidOrder($orderToCapture) === false) {
            $this->loggerservice->addLog(
                sprintf(
                    'No automatic activation for order N°%d: order state %d (not paid) - check the order, then activate it manually',
                    $order->id,
                    $currentState
                ),
                'Order ' . $order->id,
                'error',
                $this
            );

            return false;
        }

        $this->loggerservice->addLog(
            sprintf(
                'Automatic contract activation for order N°%d and reference: %s',
                $order->id,
                $younitedContract->id_external_younitedpay_contract
            ),
            null,
            'Info',
            $this
        );
        /** @var OrderService $orderService */
        $orderService = $this->createOrderService();
        $orderService->activateOrder($order->id, $order->id_shop);

        return true;
    }

    /**
     * Order read again from the database, with its current state
     *
     * @param int $idOrder
     *
     * @return \Order
     */
    protected function loadOrder($idOrder)
    {
        return new \Order((int) $idOrder);
    }

    /**
     * @return OrderService
     */
    protected function createOrderService()
    {
        return new OrderService($this->loggerservice, $this->paymentrepository, $this->module);
    }

    /**
     * Set contract link to order to activated
     * Launched by Webhook
     *
     * @param int $idOrder - Id Of order concerned
     */
    public function setContractActivated($idOrder)
    {
        return $this->paymentrepository->activateContract($idOrder);
    }

    /**
     * Get Contract linked to the cart
     *
     * @param int $idCart Id of cart concerned
     *
     * @return YounitedPayContract
     */
    public function getContractByCart($idCart)
    {
        return $this->paymentrepository->getContractByCart((int) $idCart);
    }

    /**
     * Get Contract linked to the Order
     *
     * @param int $idOrder Id of Order concerned
     *
     * @return YounitedPayContract
     */
    public function getContractByOrder($idOrder)
    {
        return $this->paymentrepository->getContractByOrder((int) $idOrder);
    }

    protected function getLink($controller, $params = [])
    {
        $params['id_cart'] = $this->context->cart->id;

        return $this->context->link->getModuleLink(
            $this->module->name,
            $controller,
            $params
        );
    }

    public function logError($error, $title = 'Error')
    {
        $this->loggerservice->addLog(
            $error,
            $title,
            'error',
            $this
        );
    }
}

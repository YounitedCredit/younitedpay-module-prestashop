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
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'younitedpay/vendor/autoload.php';

use PrestaShop\PrestaShop\Core\Module\WidgetInterface;
use YounitedpayAddon\Entity\YounitedPayAvailability;
use YounitedpayAddon\Entity\YounitedPayContract;
use YounitedpayAddon\Entity\YounitedPayPayment;
use YounitedpayAddon\Hook\HookDispatcher;
use YounitedpayAddon\Service\ProductService;
use YounitedpayAddon\Utils\ModuleInitialiser;
use YounitedpayAddon\Utils\PaymentModuleTrait;
use YounitedpayAddon\Utils\ServiceContainer;
use YounitedpayAddon\Utils\ToolsYounited;
use YounitedpayClasslib\Extensions\ProcessLogger\ProcessLoggerExtension;

class Younitedpay extends PaymentModule implements WidgetInterface
{
    use PaymentModuleTrait {
        PaymentModuleTrait::__construct as private __pmConstruct;
        PaymentModuleTrait::install as private pmInstall;
        PaymentModuleTrait::uninstall as private pmUninstall;
    }

    /** @var string This module requires at least PHP version */
    public $php_version_required = '5.6';

    public $context;

    /**
     * List of ModuleFrontController used in this Module
     * Module::install() register it, after that you can edit it in BO (for rewrite if needed)
     *
     * @var array
     */
    public $controllers = [];

    /**
     * List of objectModel used in this Module
     *
     * @var array
     */
    public $objectModels = [
        YounitedPayContract::class,
        YounitedPayPayment::class,
        YounitedPayAvailability::class,
    ];

    public $extensions = [
        ProcessLoggerExtension::class,
    ];

    public $moduleAdminControllers = [
        [
            'name' => [
                'en' => 'Younited Pay',
                'fr' => 'Younited Pay',
            ],
            'class_name' => 'AdminYounitedParentMain',
            'parent_class_name' => 'CONFIGURE',
            'visible' => false,
        ],
        [
            'name' => [
                'en' => 'Younited Pay',
                'fr' => 'Younited Pay',
            ],
            'class_name' => 'AdminYounitedParent',
            'parent_class_name' => 'AdminYounitedParentMain',
            'visible' => false,
        ],
        [
            'name' => [
                'en' => 'Settings',
                'fr' => 'Configuration',
                'es' => 'Configuración',
            ],
            'class_name' => 'AdminYounitedpayConfiguration',
            'parent_class_name' => 'AdminYounitedParent',
            'visible' => true,
        ],
        [
            'name' => [
                'en' => 'Logs',
                'fr' => 'Logs',
                'es' => 'Registros',
            ],
            'class_name' => 'AdminYounitedpayProcessLogger',
            'parent_class_name' => 'AdminYounitedParent',
            'visible' => true,
        ],
        [
            'name' => [
                'en' => 'Contracts',
                'fr' => 'Contrats',
                'es' => 'Contratos',
            ],
            'class_name' => 'AdminYounitedpayContracts',
            'parent_class_name' => 'AdminYounitedParent',
            'visible' => true,
        ],
        [
            'name' => [
                'en' => 'Payments',
                'fr' => 'Paiements',
                'es' => 'Pagos',
            ],
            'class_name' => 'AdminYounitedpayPayments',
            'parent_class_name' => 'AdminYounitedParent',
            'visible' => true,
        ],
        [
            'name' => [
                'en' => 'FAQ',
                'fr' => 'FAQ',
                'es' => 'Sección de preguntas',
            ],
            'class_name' => 'AdminYounitedpayHelp',
            'parent_class_name' => 'AdminYounitedParent',
            'visible' => true,
        ],
    ];

    /* DEFAULT CONFIG */

    const CLIENT_SECRET = 'YOUNITEDPAY_CLIENT_SECRET';

    const CLIENT_ID = 'YOUNITEDPAY_CLIENT_ID';

    const SHOP_CODE = 'YOUNITEDPAY_SHOP_CODE';

    const CLIENT_SECRET_PRODUCTION = 'YOUNITEDPAY_CLIENT_SECRET_PRODUCTION';

    const CLIENT_ID_PRODUCTION = 'YOUNITEDPAY_CLIENT_ID_PRODUCTION';

    const SHOP_CODE_PRODUCTION = 'YOUNITEDPAY_SHOP_CODE_PRODUCTION';

    const PRODUCTION_MODE = 'YOUNITEDPAY_PRODUCTION_MODE';

    const OAUTH_TOKEN = 'YOUNITEDPAY_OAUTH_TOKEN';

    const ORDER_STATE_DELIVERED = 'YOUNITEDPAY_ORDER_STATE_DELIVERED';

    const WEBHOOK_SECRET = 'YOUNITEDPAY_WEBHOOK_SECRET';

    const WEBHOOK_SECRET_PRODUCTION = 'YOUNITEDPAY_WEBHOOK_SECRET_PRODUCTION';

    /* FR CONFIG */

    const CLIENT_SECRET_FR = 'YOUNITEDPAY_CLIENT_SECRET_FR';

    const CLIENT_ID_FR = 'YOUNITEDPAY_CLIENT_ID_FR';

    const SHOP_CODE_FR = 'YOUNITEDPAY_SHOP_CODE_FR';

    const CLIENT_SECRET_PRODUCTION_FR = 'YOUNITEDPAY_CLIENT_SECRET_PRODUCTION_FR';

    const CLIENT_ID_PRODUCTION_FR = 'YOUNITEDPAY_CLIENT_ID_PRODUCTION_FR';

    const SHOP_CODE_PRODUCTION_FR = 'YOUNITEDPAY_SHOP_CODE_PRODUCTION_FR';

    const PRODUCTION_MODE_FR = 'YOUNITEDPAY_PRODUCTION_MODE_FR';

    const OAUTH_TOKEN_FR = 'YOUNITEDPAY_OAUTH_TOKEN_FR';

    const ORDER_STATE_DELIVERED_FR = 'YOUNITEDPAY_ORDER_STATE_DELIVERED_FR';

    const WEBHOOK_SECRET_FR = 'YOUNITEDPAY_WEBHOOK_SECRET_FR';

    const WEBHOOK_SECRET_PRODUCTION_FR = 'YOUNITEDPAY_WEBHOOK_SECRET_PRODUCTION_FR';

    /* IT CONFIG */

    const CLIENT_SECRET_IT = 'YOUNITEDPAY_CLIENT_SECRET_IT';

    const CLIENT_ID_IT = 'YOUNITEDPAY_CLIENT_ID_IT';

    const SHOP_CODE_IT = 'YOUNITEDPAY_SHOP_CODE_IT';

    const CLIENT_SECRET_PRODUCTION_IT = 'YOUNITEDPAY_CLIENT_SECRET_PRODUCTION_IT';

    const CLIENT_ID_PRODUCTION_IT = 'YOUNITEDPAY_CLIENT_ID_PRODUCTION_IT';

    const SHOP_CODE_PRODUCTION_IT = 'YOUNITEDPAY_SHOP_CODE_PRODUCTION_IT';

    const PRODUCTION_MODE_IT = 'YOUNITEDPAY_PRODUCTION_MODE_IT';

    const OAUTH_TOKEN_IT = 'YOUNITEDPAY_OAUTH_TOKEN_IT';

    const ORDER_STATE_DELIVERED_IT = 'YOUNITEDPAY_ORDER_STATE_DELIVERED_IT';

    const WEBHOOK_SECRET_IT = 'YOUNITEDPAY_WEBHOOK_SECRET_IT';

    const WEBHOOK_SECRET_PRODUCTION_IT = 'YOUNITEDPAY_WEBHOOK_SECRET_PRODUCTION_IT';

    /* ES CONFIG */

    const CLIENT_SECRET_ES = 'YOUNITEDPAY_CLIENT_SECRET_ES';

    const CLIENT_ID_ES = 'YOUNITEDPAY_CLIENT_ID_ES';

    const SHOP_CODE_ES = 'YOUNITEDPAY_SHOP_CODE_ES';

    const CLIENT_SECRET_PRODUCTION_ES = 'YOUNITEDPAY_CLIENT_SECRET_PRODUCTION_ES';

    const CLIENT_ID_PRODUCTION_ES = 'YOUNITEDPAY_CLIENT_ID_PRODUCTION_ES';

    const SHOP_CODE_PRODUCTION_ES = 'YOUNITEDPAY_SHOP_CODE_PRODUCTION_ES';

    const PRODUCTION_MODE_ES = 'YOUNITEDPAY_PRODUCTION_MODE_ES';

    const OAUTH_TOKEN_ES = 'YOUNITEDPAY_OAUTH_TOKEN_ES';

    const ORDER_STATE_DELIVERED_ES = 'YOUNITEDPAY_ORDER_STATE_DELIVERED_ES';

    const WEBHOOK_SECRET_ES = 'YOUNITEDPAY_WEBHOOK_SECRET_ES';

    const WEBHOOK_SECRET_PRODUCTION_ES = 'YOUNITEDPAY_WEBHOOK_SECRET_PRODUCTION_ES';

    /* GENERAL CONFIG */

    const DEFAULT_COUNTRY_CODE = 'YOUNITEDPAY_DEFAULT_COUNTRY_CODE';

    const COUNTRY_CODE = 'YOUNITEDPAY_COUNTRY_CODE';

    const FRONT_HOOK = 'YOUNITEDPAY_FRONT_HOOK';

    const FRONT_HOOK_CART = 'YOUNITEDPAY_FRONT_HOOK_CART';

    const IP_WHITELIST_CONTENT = 'YOUNITEDPAY_IP_WHITELIST_CONTENT';

    const IP_WHITELIST_ENABLED = 'YOUNITEDPAY_IP_WHITELIST_ENABLED';

    const SHOW_MONTHLY = 'YOUNITEDPAY_SHOW_MONTHLY';

    const IS_FILE_LOGGER_ACTIVE = 'YOUNITEDPAY_IS_FILE_LOGGER_ACTIVE';

    /** Full offers responses in the log files (back-office option only, never a request parameter: SEC-04) */
    const FULL_OFFERS_LOGS = 'YOUNITEDPAY_FULL_OFFERS_LOGS';

    const SHOW_RANGE_OFFERS = 'YOUNITEDPAY_SHOW_RANGE_OFFERS';

    const SHOW_SPLIT_PAYMENT = 'YOUNITEDPAY_SHOW_SPLIT_PAYMENT';

    const SHOW_LOAN_PAYMENT = 'YOUNITEDPAY_SHOW_LOAN_PAYMENT';

    const INTERVAL_RANGE_OFFERS = 'YOUNITEDPAY_INTERVAL_RANGE_OFFERS';

    const SHOW_WIDGET_BORDERS = 'YOUNITEDPAY_SHOW_WIDGET_BORDERS';

    const WEBHOOK_ORDERS = 'YOUNITEDPAY_WEBHOOK_ORDERS';

    const MIN_RANGE_INSTALMENT = 'YOUNITEDPAY_MIN_RANGE_INSTALMENT';

    const MAX_RANGE_INSTALMENT = 'YOUNITEDPAY_MAX_RANGE_INSTALMENT';

    const MIN_RANGE_OFFERS = 'YOUNITEDPAY_MIN_RANGE_OFFERS';

    const MAX_RANGE_OFFERS = 'YOUNITEDPAY_MAX_RANGE_OFFERS';

    const PREFERRED_ISO_CODE = 'FR';

    const USE_NEW_API = 'YOUNITEDPAY_USE_NEW_API';

    const NEED_TO_CLEAR_CACHE = 'YOUNITEDPAY_NEED_TO_CLEAR_CACHE';

    const AVAILABLE_CURRENCIES = [
        'EUR',
    ];

    const AVAILABLE_COUNTRIES = [
        'FR',
        'IT',
    ];

    /** Webhook secrets known by anyone (placeholder literals): never usable as a secret (SEC-07, SEC-23) */
    const KNOWN_WEBHOOK_SECRETS = [
        'webhook_secret',
    ];

    /**
     * A webhook secret can only be used to verify signatures if it is set and not publicly known
     *
     * @param mixed $secret
     *
     * @return bool
     */
    public static function isWebhookSecretUsable($secret)
    {
        return is_string($secret) === true
            && trim($secret) !== ''
            && in_array($secret, self::KNOWN_WEBHOOK_SECRETS, true) === false;
    }

    public function __construct()
    {
        $this->module_key = '377c7012595081f07e321dcfa1213539';
        $this->name = 'younitedpay';
        $this->version = '@version@';
        $this->author = '202 ecommerce';
        $this->tab = 'payments_gateways';
        $this->ps_versions_compliancy = [
            'min' => '1.7',
            'max' => _PS_VERSION_,
        ];
        $this->need_instance = 1;

        $this->__pmConstruct();

        $this->secure_key = ToolsYounited::hash($this->name);
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall this module?');
        $this->displayName = $this->l('Younited Pay - Instant Credit Payment solutions');
        $this->description = $this->l('Enhance your customer experience with Instant Credit and boost your conversion.');
        $this->hookDispatcher = new HookDispatcher($this); // @phpstan-ignore-line
        $this->hooks = array_merge($this->hooks, $this->hookDispatcher->getAvailableHooks());
    }

    public function getContent()
    {
        Tools::redirectAdmin(Context::getContext()->link->getAdminLink('AdminYounitedpayConfiguration'));
    }

    public function isUsingNewTranslationSystem()
    {
        return false;
    }

    public function install()
    {
        $result = $this->pmInstall();
        $this->registerOrderStates();

        $orderDelivered = Configuration::get('PS_OS_DELIVERED');

        Configuration::updateGlobalValue(self::ORDER_STATE_DELIVERED, json_encode([$orderDelivered]));
        Configuration::updateGlobalValue(self::FRONT_HOOK, 'disabled');
        Configuration::updateGlobalValue(self::IS_FILE_LOGGER_ACTIVE, false);
        Configuration::updateGlobalValue(self::FULL_OFFERS_LOGS, false);

        $moduleInitialiser = new ModuleInitialiser();
        $moduleInitialiser->addIndexes();

        return $result;
    }

    /**
     * Remove all Data from Module Except Contracts table
     */
    public function uninstall()
    {
        $this->objectModels = [
            YounitedPayAvailability::class,
        ];

        return $this->pmUninstall();
    }

    public function renderWidget($hookName, array $configuration)
    {
        $price = isset($configuration['amount']) ? (float) $configuration['amount'] : 0;

        $context = $this->context;

        $idShop = $context->shop->id;
        $isShownProducts = (bool) \Configuration::get(Younitedpay::SHOW_MONTHLY, null, null, $idShop, false);

        if ($price === 0 || $isShownProducts === false) {
            return '';
        }

        /** @var ProductService $productservice */
        $productservice = ServiceContainer::getInstance()->get(ProductService::class);

        if ($productservice->isWhiteListedIP() === false) {
            return '';
        }

        $templateCredit = $productservice->getBestPrice($price, 'widget');

        $frontModuleLink = $context->link->getModuleLink(
            $this->name,
            'younitedpayproduct'
        );

        $context->smarty->assign(
            [
                'younited_hook' => 'widget',
                'credit_template' => $templateCredit['template'],
                'product_url' => $frontModuleLink,
                'product_price' => $price,
            ]
        );

        return $templateCredit['template'];
    }

    public function getWidgetVariables($hookName, array $configuration)
    {
    }

    public function addRadioCurrencyRestrictionsForModule(array $shops = [])
    {
        if (!$shops) {
            $shops = Shop::getShops(true, null, true);
        }

        $moduleInitialiser = new ModuleInitialiser();

        return $moduleInitialiser->addCurrencyRestrictions($shops, self::AVAILABLE_CURRENCIES, $this->id);
    }

    /**
     * Handle Hooks loaded on extension
     *
     * @param string $name Hook name
     * @param array $arguments Hook arguments
     *
     * @return mixed
     */
    public function __call($name, $arguments)
    {
        if ($result = $this->handleExtensionsHook(
            $name,
            !empty($arguments[0]) ? $arguments[0] : []
        )) {
            if (false === empty($result)) {
                return $result;
            }
        }
    }
}

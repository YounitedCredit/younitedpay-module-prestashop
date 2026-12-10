# CONTEXT.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

The Younited Pay payment module for PrestaShop (`PaymentModule` + `WidgetInterface`). It offers instant-credit / split-payment options at checkout and shows monthly-instalment widgets on product and cart pages. It is developed by 202 ecommerce for Younited Credit.

- **The module's technical name is `younitedpay`.** Paths are hardcoded to `_PS_MODULE_DIR_ . 'younitedpay/...'` (for example in `src/Utils/ServiceContainer.php` and in templates). The code only runs when it is mounted or symlinked as `modules/younitedpay`. A checkout under any other directory name, like this one, cannot be installed or run as-is.
- This repo lives inside a PrestaShop 9 checkout. The parent `CLAUDE.md` (`.ai/CONTEXT.md`, `.ai/STRUCTURE.md`) describes PrestaShop core, not this module.
- Compatibility claims: PHP ≥ 5.6 and PS ≥ 1.7 (`ps_versions_compliancy`). Code must still pass the CI lint under PHP 5.6, 7.4 and 8.1, so avoid syntax newer than PHP 5.6 (no typed properties, no `??=`, no arrow functions, etc.).
- Contribution rules from the README: open PRs against `develop` and never bump the module version. `$this->version` is the literal `@version@`. The zip workflow replaces it with `TARGETVERSION` from `202/build.xml`.

## Commands

Dependencies: `composer install` (runs `202/before_autoload.sh` as `pre-autoload-dump`). That script patches several vendor files for PHP 5.6 compatibility and an SDK typo. `vendor/` is gitignored except `vendor/totpsclasslib`, which is committed (the 202 ecommerce classlib, namespace `YounitedpayClasslib\`).

```bash
# Coding standard (PrestaShop CS config; excludes vendor, 202, test, logs)
vendor/bin/php-cs-fixer fix                      # apply fixes
vendor/bin/php-cs-fixer fix --dry-run --diff     # what CI runs

# PHPStan level 5, needs PrestaShop sources from a Docker volume (folder must be named younitedpay)
docker run -tid --rm -v ps-volume:/var/www/html --name temp-ps prestashop/prestashop:1.7.8.7
docker run --rm --volumes-from temp-ps -v $PWD:/var/www/html/modules/younitedpay -e _PS_ROOT_DIR_=/var/www/html \
  --workdir=/var/www/html/modules/younitedpay phpstan/phpstan:0.12 analyse \
  --configuration=/var/www/html/modules/younitedpay/202/phpstan/phpstan.neon

# PHPUnit runs inside a PrestaShop container that installs the module first
docker run -tid --rm -v $PWD:/var/www/html/modules/younitedpay --name temp-unittest-ps 202ecommerce/prestashop:1.7.8.5
docker exec -t temp-unittest-ps sh /var/www/html/modules/younitedpay/202/docker/run_for_unittest.sh
# single test, inside the container:
vendor/bin/phpunit -c 202/phpunit.xml --filter GetBestPriceRequestTest

# License headers (see 202/readme.md)
php vendor/bin/header-stamp --license=202/license/license-php.txt --exclude=202,vendor,node_modules,tests,translations \
  --extensions=php --display-report --header-discrimination-string="Younited"
```

Tests live in `202/test/`. They run through `202/phpunit.xml` (bootstrap `202/phpunit_bootstrap.php`) and need a real PrestaShop install. `202/test/YounitedPay/YounitedPayAuth.php` is gitignored and holds the sandbox credentials. `docker-compose.yml` builds a dev shop on port 8080 from `202/docker/`.

## Architecture

**Entry point:** `younitedpay.php` (class `Younitedpay`). It holds every `Configuration` key as a class constant, the admin tab definitions (`$moduleAdminControllers`), the ObjectModels and the install/uninstall logic. Install, uninstall, tab and ObjectModel table creation are delegated to `src/Utils/PaymentModuleTrait.php` and the classlib.

**Hooks:** `src/Hook/HookDispatcher.php` (classlib `AbstractHookDispatcher`) collects the hook classes `CommonHook`, `HookAdminOrder`, `HookFrontProduct` and `HookPayment`. Each public method named after a hook is registered automatically. To add a hook, add a method to the right class, not to `younitedpay.php`.

**Services:** `src/Utils/ServiceContainer.php` is a singleton that builds its own Symfony `ContainerBuilder` from `config/front/services.yml` or `config/admin/services.yml`, depending on whether the current controller is a `FrontController`. Both files import `config/common.yml`, which is where services are declared. Use `ServiceContainer::getInstance()->get(Foo::class)`, not PrestaShop's container.

**Layers (namespace `YounitedpayAddon\` → `src/`):**
- `API/YounitedClient.php` wraps the `202ecommerce/younitedpay-sdk` (`YounitedPaySDK\`). It picks the credentials, caches the OAuth token through `Utils/CacheYounited`, and logs requests through `Logger/ApiLogger`.
- `Service/*` holds the business logic: `ProductService` (best price and widget templates), `PaymentService` (contract init/confirm), `OrderService` (order state changes, refunds, activation/cancel calls), `ConfigService`, `LoggerService`.
- `Repository/*` holds raw DB access. `Entity/*` holds the ObjectModels: `YounitedPayContract`, `YounitedPayPayment` and `YounitedPayAvailability`. Uninstall keeps the contract and payment tables.

**Per-country, per-mode credentials:** config keys are built as `BASE_KEY` + (`_PRODUCTION` if production mode) + `_<ISO>` (FR/IT/ES), with the ISO coming from the explicit country code or the language. If no credentials are found, the code falls back to `DEFAULT_COUNTRY_CODE` (see `YounitedClient::setApiCredentials`). Every new credential-like setting must follow this suffix scheme and be read per shop (`$idShop`).

**Front controllers (`controllers/front/`) and the payment flow:**
1. `payment` creates the Younited contract and redirects the customer to Younited.
2. The customer returns to `success`, `validation` or `error`. These create or validate the order (`PaymentModule::validateOrder`) or cancel it.
3. `notification` is the current webhook endpoint (it also has a `test_webhook` mode). `webhook` is the legacy one (cancel/withdrawn). Both verify signatures through the SDK client with the per-country webhook secret.
4. `product` is the AJAX endpoint that renders the instalment widget. `testcurltls` is a TLS connectivity probe.

All of these endpoints are unauthenticated and reachable by the public.

**Admin:** `controllers/admin/AdminYounitedpay{Configuration,Contracts,Payments,ProcessLogger,Help}`. Templates are in `views/templates/admin/`. Order-page integration (activation on a configured "delivered" state, partial refunds through `actionOrderSlipAdd`) is in `HookAdminOrder`.

**Upgrades:** `upgrade/upgrade-X.Y.Z.php`. Translations use the legacy system (`isUsingNewTranslationSystem()` returns false) with `translations/{fr,es,it}.php` and `$this->l()`.

## Invariants

`202/ai/docs/INVARIANTS.md` lists the functional and business rules the module must keep: rules `SEC-01`…`SEC-38` (Blocking or *Hardening*; the `SEC-` prefix is historical) and a pre-commit checklist. Follow it when writing code. After every change and before every commit, run the `invariants-precommit` skill (`.claude/skills/invariants-precommit/`), which applies those rules to the diff.

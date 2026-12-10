# Younited Pay PrestaShop module Invariants

Functional and business rules that must stay true in the module. Check them **after every change and
before every commit**. Breaking one leads to a logic flaw, and often to a vulnerability. This file is
self-contained: it is the only reference for these rules. Each rule says what must stay true and, in the
*Why* column, what goes wrong when it does not.

If a change breaks an invariant, the change is not ready to commit. When a rule cannot be respected,
write the reason in the commit message and get a second review.

Rule IDs (`SEC-xx`) are stable: reference them in commit messages and reviews. The `SEC-` prefix is
historical and kept so that existing references stay valid. A new rule takes the next
free number, in the section where it belongs (IDs are not in order inside a section). To change a rule, edit
this file in the same commit as the code that needs it.

## Levels

- **Blocking** (default): a change that breaks the rule is `NOT READY`.
- **Hardening**: written in a rule as *Hardening:*. It is a stricter target, reported as "to harden" in reviews,
  but it does not block a commit. A part of a rule is Hardening when the blocking part already prevents the attack
  described in *Why*, and the stricter target only reduces the remaining risk.

A review (pre-commit or full module) reports Blocking violations and Hardening gaps separately, and never
presents a Hardening gap as blocking.

---

## 1. Trust boundaries — every front controller is public

All `controllers/front/*` endpoints are unauthenticated and reachable by anyone. Treat every request
value (`Tools::getValue`, `$_GET`, `$_POST`, headers, cookies, webhook body) as attacker-controlled.

| ID | Rule | Why |
| --- | --- | --- |
| SEC-01 | **Money and offer parameters are computed server-side.** Amount comes from `$cart->getOrderTotal(true, Cart::BOTH)`; maturity and payment type come from the offer found among the offers proposed for this cart. A request value may only *select* among server-allowed values, and anything else is refused. | A buyer could otherwise choose the financed amount, or an offer the merchant does not sell. |
| SEC-37 | **No feature depends on JavaScript for a value the server checks.** A link or form built server-side carries every parameter the target controller validates (e.g. the payment link carries `maturity`, `type` and `down_payment` of the preselected offer). JS may replace these values, never be the only one to add them. Test the flow without the module's JS (third-party checkout modules) for every offer kind: loan, split payment, down payment. | A strict server check plus a JS-only parameter refuses legitimate payments as soon as the script does not run (third-party checkout modules). |
| SEC-02 | **Business gates are enforced in the controller/service, not only in a hook.** Currency, country, min/max amount, enabled offers: a direct call to the controller must hit the same checks as the checkout display. | Hooks only control what is displayed; calling the controller URL directly bypasses them. |
| SEC-03 | **Ownership before disclosure.** Any response that carries `secure_key`, an order reference, a confirmation link or invoice access requires `cart->id_customer === context->customer->id` (or a guest cookie bound to that cart). Never put `secure_key` in a URL built for a caller whose ownership was not proven. | `secure_key` opens the order confirmation and, depending on the PS version, the invoice: leaking it for any `id_cart` exposes every customer. |
| SEC-35 | **No request value is sent back by a public endpoint.** Answers of front controllers (`ajaxRender`, `ajaxDie`, `die`, `echo`, `endResponse`) are fixed texts or server data, never a value read from the request, even upper-cased or cast to string (an
`(int)` value and a field of a payload whose signature was verified count as server data). Machine-to-machine answers (webhooks, probes) are sent as `Content-Type: text/plain; charset=utf-8` with `X-Content-Type-Options: nosniff`. A request value used as a key (country code, type, hook name, config-key suffix) is checked against an allowlist (e.g. `ToolsYounited::getAllowedCountryCode()`) **before** any use, log included. In Smarty, escape for the output context: `htmlall` in HTML, `javascript` inside a `<script>` string, `url` in a URL. *Hardening:* JSON answers (widget endpoint `product`) sent as `application/json`. | A request value in a `text/html` answer is a reflected XSS on the shop domain; `strtoupper()` does not help, HTML entities stay valid in upper case. |
| SEC-04 | **No debug, test or diagnostic switch is reachable anonymously.** Verbose logging and probes are back-office options or are gated by an employee session / admin token; a technical probe called by the shop itself answers only to a one-time token created by the module, and gives every other caller the shop's page-not-found answer. No `?debug=`-style request parameters. A public test mode is accepted only when it is authenticated like the real flow (the `notification` `test_webhook` mode verifies the webhook signature) and its parameters are allowlisted (SEC-35). | Public switches let anyone fill the disk or the log table, or fingerprint the module. |
| SEC-05 | **The client IP is read with `Tools::getRemoteAddr()` only.** It is PrestaShop's own resolution, proxies included: the module never reads `REMOTE_ADDR` or `X-Forwarded-For` itself. The IP whitelist is a test gate that limits who sees Younited Pay while the merchant sets it up; no security decision (webhook acceptance, ownership, payment checks) depends on the IP. | One resolution for the whole shop, configured with its proxies: an IP read by hand diverges from it. An IP is not a proof of identity (shared or relayed addresses). |
| SEC-06 | **Bound the cost of public endpoints.** Every public endpoint that calls the Younited API hits a cache (same key for `exist`/`get`/`set`) and caps its inputs (`qty`, amount). A bound on a request value is applied by **every** reader of that value, through one shared check (e.g. `ProductService::isWidgetQuantityAllowed()` for the controller *and* the hooks). A protective cap or rate limit **never applies to the checkout** (payment option, payment controller): a cap that anonymous traffic can exhaust must not remove the payment method for other customers. *Hardening:* the return controllers (`validation`, `success`) do not call `GetPayment` for a cart without a contract or `payment_id`. | One anonymous loop can exhaust the merchant's API quota; a global cap shared with the checkout turns that loop into a denial of payment. |

## 2. Webhooks and signatures

| ID | Rule | Why |
| --- | --- | --- |
| SEC-07 | **Refuse to verify with an empty secret.** If the per-country secret is empty, unset or publicly known (`Younitedpay::isWebhookSecretUsable()`), return 401/503. Never compute an HMAC with `''`. | An HMAC with an empty key can be computed by anyone, so every forged webhook passes. |
| SEC-08 | **Verify the signature first**, before any cart/contract/order lookup and before any state-dependent response. Exception: the legacy v1 `webhook` controller, whose secret depends on the contract country, may look the contract up first if every refusal sends the same body and status. | Answering differently before authentication tells an attacker which carts and orders exist. |
| SEC-36 | **Only the signed part of a request is read.** The webhook signature covers the URL (with its query string) and, for v2, the raw body: parameters taken from the URL are read from `$_GET` only (`ToolsYounited::getQueryValue()`), never with `Tools::getValue()` or `$_REQUEST`, which read `$_POST` first. Values from the body come from the verified payload (`Webhook::getEventNotification()`). When a webhook controller calls another controller internally, it sets the values it derived itself (`$_POST['id_cart'] = (int) $idCart`). | A signed request replayed in `multipart/form-data` keeps a valid signature (the form body is not signed) while `Tools::getValue()` takes another cart or action from it. |
| SEC-09 | **Compare secrets and signatures with `hash_equals()`**, never `==`, `===` or `!==`. | Non-constant-time comparison leaks the expected value through timing; `==` adds type juggling. |
| SEC-10 | **Reject stale and replayed webhooks** (freshness window on the signed datetime header) and bind every action to its contract: the stored `payment_id` for v2, the signed URL (`id_cart` and action) for v1, which has no `payment_id`. | A captured valid request could otherwise be replayed later, or against another contract. |
| SEC-11 | **Secrets follow the per-country, per-mode key scheme** (`BASE_KEY` + `_PRODUCTION`? + `_<ISO>`), read per shop. No new code reads an unsuffixed legacy key. | Legacy unsuffixed keys are never written by current installs, so they read as empty (see SEC-07). |
| SEC-12 | **Return codes drive retries:** non-2xx on transient errors so Younited retries; uniform generic responses otherwise (see SEC-17). | A 200 on failure stops retries and leaves a paid contract with no order. |

## 3. Payment state machine and idempotency

| ID | Rule | Why |
| --- | --- | --- |
| SEC-13 | **Webhook-driven state changes never trigger an outbound API call.** An order-status hook (`actionOrderStatusPostUpdate`, `actionOrderSlipAdd`…) must know when the transition comes from a webhook (`OrderService::isSyncFromYounited()`) and skip `RefundPayment`/`CancelPayment`/`ExecutePayment`. | Younited already did the action; calling back causes double refunds or feedback loops. |
| SEC-14 | **Idempotency guards cast their flags.** ObjectModel fields come back as strings: `if ((bool) $contract->is_withdrawn)`, never `=== true`. Every outbound money call (execute, cancel, refund) has a guard that works and a test that proves it. | `'1' === true` is false: an uncast guard never fires and money calls are repeated. |
| SEC-15 | **Check-then-create is atomic.** Order creation for a cart takes a per-cart lock (conditional `UPDATE … WHERE is_confirmed = 0` with one affected row, or `GET_LOCK`) before `validateOrder`. | The customer return and the webhook arrive concurrently and can create two orders for one cart. |
| SEC-16 | **Return-path checks.** The order is created only for a payment read from the API in status `Accepted`/`Executed`, in an allowed currency, for an amount equal to the cart total (tolerance 0.50). **A capture (`ExecutePayment`) is sent only for a paid order (`$order->hasBeenPaid()`)**: never decide from a list of states to exclude, PrestaShop has several unpaid states (`PS_OS_ERROR`, `PS_OS_OUTOFSTOCK_UNPAID`…). No API call from `actionValidateOrder`: the order has no state yet there; the merchant reference and the automatic capture are sent after `validateOrder()` returns and the contract is linked to the order. Record the real refunded amount. **A refund (`RefundPayment`) is sent only for an executed contract** (`OrderService::isRefundableContract()`): on the order page, a refund asked through Younited Pay (checkbox "Refund on YounitedPay", the only trigger of `RefundPayment` from a credit slip) is refused before the credit slip is created (`actionBeforeUpdateCancelProductFormHandler`); a refund without the checkbox is a manual one, made by the merchant on Younited's side, and is left to PrestaShop. A refusal never relies on an exception thrown in a hook alone: PrestaShop 8 swallows it outside debug mode and goes on. The hook changes the form data it gets by reference so that the core command fails before writing (no credit slip, no voucher), and shows its message through a `ModuleErrorInterface` exception where the hook lets it through, a flash message otherwise; test it on every supported major version. A non-executed order is cancelled, not refunded. *Hardening:* tolerance = rounding (0.01); compare the maturity/type of the payment (`GET /payments/{id}`, `payment-type-details`) and a cart fingerprint stored at contract creation. | The cart stays editable during financing; an order in error or out of stock unpaid must not be captured. A refund refused by Younited after the credit slip is created leaves PrestaShop showing a refund that never happened. |

## 4. Errors, logs and personal data

| ID | Rule | Why |
| --- | --- | --- |
| SEC-17 | **Generic errors to callers.** Do not echo order references, raw API errors or exception messages. Before authentication (webhooks), same text and status whatever the internal state; details go to the server-side log only. *Hardening:* the customer messages of the return controllers do not reveal cart or contract amounts, nor whether a cart exists, to a visitor who does not own the cart. | Distinct messages act as an oracle on carts, orders and internal state. |
| SEC-18 | **No PII in logs.** Log IDs, amounts and statuses. Never log raw `PostPayments`/`GetPayment` bodies, webhook payloads, names, emails, phones, birth dates or addresses: structured data goes through `ApiLogger::redact()`. | Credit applications carry full identity data; log files are copied, shared and kept far longer than the DB. |
| SEC-19 | **Logs are bounded and private.** Log files live outside the web root (`_PS_ROOT_DIR_/var/logs/younitedpay/`), each daily file is capped (20 MB) and the 60-day retention is applied every time the logger is built. Anonymous refusals of the webhook controllers go through `LoggerService::addLogLimited()`. *Hardening:* a cap of a few MB; no back-office log row per anonymous request on the other front controllers (`success`, `validation`, `payment`, API errors of the widget). | Under the web root, logs are one misconfigured server away from public; unbounded logs fill the disk. |
| SEC-20 | **Personal data has a lifecycle.** Any new table or log holding customer data is covered by the GDPR export/erase hooks (`actionExportGDPRData`, `actionDeleteGDPRCustomer`), and its retention at uninstall is documented. | Otherwise a GDPR access or erasure request has no effect on module data. |
| SEC-21 | **Data sent to the lender is accurate.** Use `(int)` comparisons for IDs/enums (`id_gender`), `mb_substr` for UTF-8 truncation, and real validation (phone per country). | Wrong data breaks credit applications and violates GDPR accuracy; byte truncation breaks `json_encode`. |

## 5. Secrets, files and filesystem

| ID | Rule | Why |
| --- | --- | --- |
| SEC-22 | **Secrets are write-only in the back office.** `type="password"`, empty value, "set / not set" indicator; a blank submit keeps the stored value. Raw secrets are never assigned to Smarty. | Any employee with tab access, or anyone with the page source or a screenshot, gets working API credentials. |
| SEC-23 | **No secret has a usable default.** Install and upgrade scripts must not write a literal placeholder (`'webhook_secret'`, `'changeme'`…) as a secret; the default is empty, which then fails closed (SEC-07). | A default secret is public knowledge: it is in the source code. |
| SEC-24 | **Never `include`/`require` a file the module wrote at runtime.** Caches are data (`json_encode` + `file_get_contents`), written with `0600`/`0640`, never `0777`. | A writable included file is code execution for anyone who can write it (shared hosting neighbours). |
| SEC-25 | **File paths from requests use an allowlist** (exact regex on the expected name) **plus `realpath` confinement** to the expected directory. No `../` blacklists. | Blacklists miss variants (`..\` on Windows, encodings) and turn a viewer into an arbitrary file read. |

## 6. Back office

| ID | Rule | Why |
| --- | --- | --- |
| SEC-26 | **No payment action on GET.** An admin action that calls the Younited API to change a payment (execute, cancel, refund, merchant reference) is a POST with a dedicated token checked with `hash_equals`; `renderView`/`renderList` never call such an action. Local back-office actions protected by the PrestaShop admin token (cache flush, log purge, test notification) are allowed. *Hardening:* these local actions are POST too, and display hooks / `renderView` do not write to the database. | A GET fires from a prefetch, a crawler or a leaked link; for payments that means a capture. |
| SEC-27 | **No admin-supplied URL is sent to a remote service or fetched server-side.** Derive the target URL server-side (e.g. the shop's own `notification` link). | Otherwise the shop, or Younited, can be made to call arbitrary hosts (SSRF). |

## 7. Database and upgrades

| ID | Rule | Why |
| --- | --- | --- |
| SEC-28 | **Every SQL value is typed.** `(int)` for IDs, `pSQL()` for strings (UUIDs included, never `(float)`), `DbQuery` where possible. | Prevents SQL injection and silent corruption of identifiers. |
| SEC-29 | **Upgrade scripts are tested** on a real install from the previous version: SQL runs without error, existing data survives, no secret is overwritten. | Upgrades run once, on every merchant, with no rollback. |
| SEC-30 | **Read API responses from the right wrapper** (`$response['response'][...]`) and handle `success = false` explicitly — a missing key must not silently skip a security step. | A wrong key reads as `null` and the dependent check or update is skipped without error. |

## 8. Compatibility, dependencies, CI and fixes

| ID | Rule | Why |
| --- | --- | --- |
| SEC-31 | **Code respects the declared PHP floor.** No syntax newer than the declared minimum (see `202/ai/CONTEXT.md`), and `php -l` passes on it. Do not raise `ps_versions_compliancy['max']` beyond what CI tests. | A false compatibility claim installs broken code on merchant shops. |
| SEC-32 | **`composer.json` and `composer.lock` stay in sync** (`composer validate`), the lock is committed, and `composer audit` is clean or each advisory is justified. No new dependency without an exact constraint. | Without a matching lock, what ships is resolved at build time and is not what was tested. |
| SEC-33 | **CI changes keep it meaningful:** checkout before lint, actions pinned to a commit SHA, Docker images pinned by digest, tests that assert behaviour (not key presence). | A green CI that checks nothing gives false assurance; mutable tags let the build change under you. |
| SEC-34 | **Security fixes ship with a test** that fails before the fix (signature rejection, amount/maturity mismatch, idempotency guard, ownership check…). | Without a test, the next refactor reintroduces the bug. |
| SEC-38 | **A fix covers the pattern, not only one occurrence.** Before closing a security fix, search every occurrence of the vulnerable pattern (all readers of the parameter, all controllers with the same flow, hooks included) and fix them with one shared helper. A fix that adds a check, a cap or a new parameter also checks what it can break: a new answer or message (SEC-35), a cap that can block the checkout (SEC-06), a flow that needs JS (SEC-37). | A fix limited to one line leaves the same flaw in the other readers (a bound applied in a controller but not in a hook, a signed request still read with `Tools::getValue()` in another webhook controller), and a fix can add a flaw of its own (an error message that reflects the request). |

---

## Pre-commit checklist

Run this on the staged diff (`git diff --cached`). Each item maps to the rules above.

**Automated:**
- [ ] `vendor/bin/php-cs-fixer fix --dry-run --diff` is clean
- [ ] `php -l` passes on every changed PHP file (at the declared floor version when available) — SEC-31
- [ ] `composer validate` is clean if `composer.json`/`composer.lock` changed; `composer audit` reviewed — SEC-32
- [ ] PHPUnit for the touched area passes — SEC-34

**Review the diff for:**
- [ ] New `Tools::getValue()` in a front controller → value validated against a server-side allowlist, never used as an amount, maturity, type, URL or path — SEC-01, SEC-25, SEC-27
- [ ] Any answer of a front controller (`ajaxRender`, `ajaxDie`, `die`, `echo`, `endResponse`, error messages) → no request value in it, content type set for non-HTML answers; Smarty escape matches the context (`javascript` in `<script>`) — SEC-35
- [ ] Any request value used as a key (country, type, hook, config-key suffix) or written to a log → allowlisted first — SEC-35
- [ ] Any webhook / notification controller → parameters of the URL read from `$_GET` only (`ToolsYounited::getQueryValue()`), never `Tools::getValue()` — SEC-36
- [ ] New or changed front controller / AJAX action → no anonymous debug/test switch, bounded cost, generic errors — SEC-04, SEC-06, SEC-17
- [ ] New bound or cap on a request value → applied by every reader (grep the parameter name in `controllers/` and `src/Hook/`), never on the checkout path — SEC-06, SEC-38
- [ ] New or changed checkout link / payment form → every parameter the controller checks is set server-side; flow tested without the module's JS — SEC-37
- [ ] Any `secure_key`, order reference or customer field leaving the server → ownership checked — SEC-03
- [ ] Any secret/signature comparison → `hash_equals`, empty secret rejected first — SEC-07, SEC-09
- [ ] Any webhook handling → signature verified before lookups, no outbound API call from the resulting state change — SEC-08, SEC-13
- [ ] Any `ExecutePayment` / capture → only for `hasBeenPaid()`; no list of excluded states — SEC-16
- [ ] Any `=== true` / `=== false` on an ObjectModel field → cast first — SEC-14
- [ ] Any new log call → no payload/PII, no per-request anonymous write — SEC-18, SEC-19
- [ ] Any `include`/`require` with a non-constant path, `chmod`/`mkdir` with `0777`, `file_put_contents` of PHP code — SEC-24
- [ ] Any admin action calling the payment API → POST + dedicated token; no such call in `renderView` — SEC-26
- [ ] Any SQL → `(int)`/`pSQL`; any upgrade script → tested from the previous version, no default secret — SEC-23, SEC-28, SEC-29
- [ ] New table/column/log holding customer data → GDPR hooks updated — SEC-20
- [ ] New config key that is a credential → per-country/per-mode suffix, write-only in the form — SEC-11, SEC-22
- [ ] Security fix → every occurrence of the pattern fixed, side effects checked — SEC-38
- [ ] No real secret, credential, customer data or production host in the diff (including tests)
- [ ] No security finding, proof of concept or reproduction step in the diff (code comments, tests, docs, `202/ai/`, `.claude/`)

**Commit:**
- [ ] The message references the rules (`SEC-xx`) the change touches
- [ ] The module version is not bumped (`@version@` stays as-is)

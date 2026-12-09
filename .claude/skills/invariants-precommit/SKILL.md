---
name: invariants-precommit
description: Check the current change against the module's invariants (202/ai/docs/INVARIANTS.md, rules SEC-01…SEC-38) before committing, or review the whole module against them. Use after finishing a development, before any git commit in this module, or when asked to "check invariants", "check security", "pre-commit check", "vérifier avant commit" or to review the module against the invariants.
---

# Invariants pre-commit check

The rules live in `202/ai/docs/INVARIANTS.md` (rules `SEC-01`…`SEC-38`, two levels and a
checklist). This skill applies them to the pending change, or to the whole module when asked for a full
review. Do not restate or reinvent the rules: read that file first.

**Levels.** A rule is Blocking unless the invariants mark a part of it *Hardening:*. A Hardening gap is reported
under "To harden" and never makes the verdict `NOT READY`.

## Steps

1. **Read** `202/ai/docs/INVARIANTS.md` in full.

2. **Scope the change.** Use `git diff --cached` if something is staged, otherwise `git diff` plus
   untracked files from `git status --porcelain`. List the changed files. Ignore `vendor/` except
   `vendor/totpsclasslib/`, and ignore `202/ai/`.
   **Full module review:** the scope is every file of `younitedpay.php`, `controllers/`, `src/`, `upgrade/`,
   `views/templates/`, `views/js/`, `config/`, `.github/workflows/`, `composer.json`/`composer.lock`; apply step 4
   to the whole files instead of the added lines, and walk every rule, not only the checklist.

3. **Run the automated checks** (report failures with their output; do not "fix" by weakening checks):
   - `vendor/bin/php-cs-fixer fix --dry-run --diff` (if `vendor/bin/php-cs-fixer` exists)
   - `php -l <file>` on every changed `.php` file
   - if `composer.json` or `composer.lock` changed: `composer validate --no-check-publish` and `composer audit --locked`
   - PHPUnit needs a PrestaShop container (see `202/ai/CONTEXT.md`): do not start one; say whether the change
     needs a test run (SEC-34) and whether a test was added.

4. **Grep the added lines** (`+` lines of the diff) for these signals, then read the surrounding code
   to decide whether the rule is actually broken (a hit is a lead, not a verdict):

   | Signal in added lines | Rules |
   | --- | --- |
   | `Tools::getValue(` / `$_GET` / `$_POST` / `$_REQUEST` / `$_SERVER['HTTP_` in `controllers/front/` or code they call | SEC-01, 02, 04, 25, 27 |
   | `Tools::getValue(` or `$_REQUEST` in `controllers/front/notification.php` / `webhook.php` (or code they call before the signature check) | SEC-36 |
   | `ajaxRender(` / `ajaxDie(` / `die(` / `exit(` / `echo` / `endResponse(` with a concatenated variable; new error message in a front controller; `header('Content-Type` | SEC-35, 17 |
   | request value used in a config key, `sprintf`, log message or `strtoupper(Tools::getValue(` | SEC-35 |
   | `escape:'htmlall'` (or no escape) inside a `<script>` block of a `.tpl` | SEC-35 |
   | new link / form to `payment` (`getModuleLink(…, 'payment'`), `front.js` changes to URL parameters (`searchParams`, `attr('action'`) | SEC-37 |
   | `qty`, `MAX_`, rate limit / counter (`isOffersCallAllowed`, `_PER_MINUTE`), new bound on a request value: grep every reader of the same parameter | SEC-06, 38 |
   | `secure_key`, `'key' =>`, `order-confirmation`, `reference` in a response or redirect | SEC-03, 17 |
   | `$_SERVER['REMOTE_ADDR']`, `X-Forwarded`, `HTTP_X_FORWARDED` read by the module; an IP used in a webhook, ownership or payment decision | SEC-05 |
   | `GetPaymentOptions`, `getBestPrice`, new API client call in a front path | SEC-06 |
   | `WEBHOOK_SECRET`, `hash_hmac`, `signature`, `==`/`!==` near a secret or token | SEC-07, 09, 10, 11 |
   | `processWebhookEvent`, `changeIdOrderState`, `setCurrentState`, `RefundPayment`, `CancelPayment`, `ExecutePayment` | SEC-13, 14, 16 |
   | `=== true` / `=== false` / `== 1` on `$contract->`, `$payment->`, `is_*` | SEC-14 |
   | `validateOrder`, `orderExists` | SEC-15 |
   | `abs(` / tolerance constants near amounts, `PS_OS_ERROR`, `current_state !==`, `activateSplitPayment`, `activateOrder` (capture must check `hasBeenPaid()`) | SEC-16 |
   | `die(`, `exit(`, `echo`, `ajaxRender`, `->getMessage()` returned to the caller | SEC-17 |
   | `->log(`, `addLog`, `ProcessLogger`, `ApiLogger`, `json_encode($response`/`$body`/`$payload` in a log | SEC-18, 19 |
   | new `CREATE TABLE`, new ObjectModel field holding customer data | SEC-20 |
   | `id_gender`, `substr(` on customer data, phone validation | SEC-21 |
   | secret config keys passed to `assign(`/`smarty`, `type="text"` for a secret in `.tpl` | SEC-22 |
   | `upgrade/` changes, `Configuration::updateValue` with a non-empty literal for a secret | SEC-23, 29 |
   | `include`/`require` with a variable path, `0777`, `chmod`, `file_put_contents` of `<?php` | SEC-24 |
   | `file_get_contents`/`fopen`/`readfile`/`unlink` with a request-derived path | SEC-25 |
   | admin controller `renderView`/`renderList`/`initContent` doing writes or API calls; new admin action without token | SEC-26 |
   | `curl`, `Tools::file_get_contents`, URL passed to the SDK from `Tools::getValue` | SEC-27 |
   | `Db::getInstance()`, `->execute(`, `->executeS(`, `->getValue(`, `->getRow(` with interpolated values | SEC-28 |
   | `$response['` access on API results | SEC-30 |
   | `??`, `??=`, `fn(`, typed properties, `: void`, scalar type hints, `match(` | SEC-31 |
   | `.github/workflows/` changes | SEC-33 |
   | anything that looks like a real secret, token, email, phone, IBAN or a non-localhost host | checklist "no real secret" |

5. **Walk the "Review the diff for" checklist** in the invariants and mark each item as OK, N/A,
   VIOLATION (Blocking) or TO HARDEN (Hardening part) with `file:line`. When the change fixes a security flaw,
   apply SEC-38: grep the vulnerable pattern in the whole module and check the side effects of the fix.

6. **Report**, in the user's language:
   - **Blocking:** confirmed violations of a Blocking rule, each with the rule ID, `file:line`, why it breaks the
     rule and the minimal fix.
   - **To harden:** gaps against a *Hardening:* part of a rule, with the rule ID
     and `file:line`. Not blocking.
   - **To verify:** leads you could not settle from the code alone (needs runtime, config or a test).
   - **Automated checks:** pass/fail per command.
   - **Commit message hint:** the `SEC-xx` references the change touches.
   - Verdict: `READY TO COMMIT` or `NOT READY` (any blocking item ⇒ not ready; "to harden" items never change
     the verdict). For a full module review, give the verdict per area instead.

## Constraints

- Read-only: do not edit code, stage, or commit unless the user asks you to fix what you found.
- If a rule seems wrong for the change, say so and propose an update to `202/ai/docs/INVARIANTS.md`
  rather than silently skipping it.
- The invariants are public: when proposing a change to them, keep it neutral (no finding codes, report names,
  versions or dates of past security reviews). A stricter target that the blocking part does not need becomes
  *Hardening:*; a flaw the rules did not catch becomes a rule or a checklist item.

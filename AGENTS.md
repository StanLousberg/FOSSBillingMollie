# MolliePayments — Project Guide for Coding Agents

This document describes the repository's goals, constraints, architecture and working practices for coding assistants and automated agents. Read it before proposing or changing code.

## Identity and scope

- **Product/project:** `MolliePayments`.
- **GitHub repository only:** `StanLousberg/FOSSBillingMollie`. Never rename the product to `FOSSBillingMollie`; that string exists solely as the repository identifier and in URLs.
- **Target platform:** FOSSBilling (PHP 8.3+, Doctrine ORM/DBAL, Pest).
- **Provider:** Mollie, accessed through the official `mollie/mollie-api-php` SDK, presently constrained to `^4.0`.
- **Project type:** independent gateway adapter plus a companion FOSSBilling extension module.
- **Status:** one-time checkout, native invoice settlement, first-payment onboarding and provider mandate verification implemented for development validation; **not production-ready**. Manual Mollie Test checkout/public-webhook evidence is required before production use. Automatic recurring collection remains disabled.
- **Language:** English for documentation, code comments, commit messages and UI copy unless a task explicitly requests translations.

## FOSSBilling workspace and native code reuse

1. MolliePayments is developed and tested inside a complete FOSSBilling source workspace.
2. Always inspect relevant FOSSBilling Core source and tests before designing or implementing overlapping functionality.
3. The complete upstream source is available as a reference, not just its public documentation.
4. Reuse supported native FOSSBilling services, entities, Doctrine mechanisms, lifecycle callbacks, formatting and validation facilities whenever suitable.
5. Do not duplicate native business logic solely to keep the adapter self-contained.
6. Prefer dependency injection and existing module-service access over copying code or introducing new wrappers.
7. Keep Mollie-specific API integration, payment identifiers, mandates, provider verification, idempotency and provider recovery inside MolliePayments.
8. FOSSBilling remains responsible for invoices, orders, customer accounts, accounting, transaction processing and native billing state.
9. Do not modify upstream Core or its vendor files as a deliverable of an adapter task. Propose generic upstream changes separately.
10. Before writing a helper or persistence abstraction, inspect whether equivalent functionality already exists in Core.
11. When a duplicate-looking implementation must remain for financial correctness, concurrency, compatibility or security, explain the reason and add regression tests.
12. Verify functionality against the actual installed FOSSBilling version and the latest supported upstream release.
13. Prefer existing Bootstrap and native Twig conventions for UI integration rather than introducing duplicate frontend systems.
14. Treat FOSSBilling Core as the source of truth for native behavior and Mollie as the source of truth for provider behavior.
15. Compare material subscription designs with the installed Stripe and PayPalEmail adapters and native Subscription service. For extra persistence or lifecycle machinery, explain the need and the simplest alternatives before adding it.

## Non-negotiable architecture boundaries

1. Never modify or commit FOSSBilling core or its vendor files. The upstream FOSSBilling checkout is an external test host, not this repository.
2. Keep the gateway adapter in `gateway/MolliePayments.php` (class `Payment_Adapter_MolliePayments`).
3. Keep the module in `module/Molliepayments/` (namespace `Box\Mod\Molliepayments`, manifest ID `molliepayments`).
4. Use module-owned tables/entities for customer references, mandate metadata, recurring preferences, payment attempts and idempotency. Prefer Doctrine for new persistence.
5. Do not depend on modifications to FOSSBilling's installer, cron implementation, invoice internals or admin themes.
6. Keep the module's public API minimal and consistent with FOSSBilling lifecycle/event conventions. Verify actual extension hooks against the FOSSBilling version being tested.

## MolliePayments is an adapter, not a billing system

Allowed responsibilities: credential configuration and connection tests, SDK payment creation, Hosted Checkout redirects, provider identifiers mapped to invoices, payment-attempt state, webhook verification, provider-specific idempotency/retry protection and minimal reconciliation. Explicit first-payment onboarding, encrypted Customer creation snapshots and provider mandate verification are implemented. Automatic recurring collection remains disabled; do not add a scheduler or speculative recurring functionality.

FOSSBilling owns customer wallets and balances, credit reservation/release, invoice accounting, pricing and tax, general partial-payment allocation, the transaction ledger, service activation and renewal scheduling, financial reports and transaction statuses. Never implement an alternative to these inside this module.

Mandatory principles:

1. Keep the gateway thin and module persistence minimal.
2. Add a table only when necessary for provider-specific state.
3. Never duplicate host financial calculations; use supported FOSSBilling services.
4. Never modify core to make the extension work.
5. Never silently implement generic host features inside MolliePayments.
6. Treat unsupported host behavior as an explicit limitation.
7. Propose reusable improvements upstream instead of adapter-specific replacements.
8. Avoid speculative abstractions and future-phase functionality.
9. Preserve financial security, idempotency and auditability while simplifying.
10. Document decisions affecting these boundaries in docs/PAYMENTS.md and docs/FOSSBILLING_CORE_PROPOSALS.md.

Before adding a feature, ask: **Would this functionality also be useful to Stripe, PayPal, Adyen or another FOSSBilling payment gateway?** If yes, investigate whether it belongs in FOSSBilling core first. Do not gradually turn this adapter into a separate billing platform.

Legacy wallet columns and ledger history must be preserved by additive-only migrations. No automated releases, column drops, ledger deletion or clearing active attempts. Block legacy split attempts for audited administrative reconciliation; never reuse them as full-invoice payments.

## Credential and connection-test boundaries

- Store Live and Test keys only through FOSSBilling's encrypted gateway secret fields. Preserve native blank-field updates and API masking; do not add a second credential store.
- Resolve saved keys through `ServicePayGateway::getPaymentAdapter()`. Connection actions must require an admin identity and `invoice.manage_gateways`; normal module routing also requires MolliePayments module access.
- Expose one **Test connection** action for our own MolliePayments adapter only. Resolve the gateway server-side and derive the environment from its saved `test_mode`; never accept browser-selected gateway IDs or environments. Do not silently choose between duplicate MolliePayments gateway instances.
- Pass the resolved environment explicitly to the checker and use only that key for `payments->page(null, 1)`, without a `testmode` parameter. Discard payment data and sanitize every SDK error before it reaches host responses or logs.
- Never call Mollie from the adapter constructor. The host validates enabled gateway configuration without callback URLs. Disabled gateway updates bypass that validation, so always validate again before connection testing.
- Connection tests belong on the native extension settings page (`/extension/settings/molliepayments`), with `manage_settings` declared through module permissions. Keep the gateway UI limited to credentials; do not inject scripts or actions into core pages.
- `Support/AdminTwigFactory.php` provides a module template fallback for symlinked installs. Preserve native theme precedence and test with real FOSSBilling Twig filters; never invent compatibility filters in test fixtures.
- Current security contracts are required in addition to the manifest version range. See installation compatibility notes and keep the host integration tests protecting encrypted storage, blank updates and masked responses.

## Responsibilities

- **FOSSBilling** owns invoices, orders, renewals, service state and the authoritative accounting outcome.
- **Mollie** owns payment processing and authoritative provider-side customers/mandates/payment state.
- **MolliePayments** maps both systems safely and persists the minimal locally required state, authorization evidence and audit links.
- **Mollie Subscriptions** are the approved architecture for future automatic collection. Mollie owns scheduling, recurring payment creation and retries. FOSSBilling owns renewal prices, tax, discounts, invoice issuance, accounting and service lifecycle.
- Require fresh provider authorization and verified exact order coverage before future subscription creation. Require a genuine source invoice with exactly one order that passes native subscription eligibility and Mollie constraints. Combined or ineligible invoices can use pay-once where allowed. Refuse them explicitly in automatic-only mode.
- Use native subscription registration, renewal, cancellation, competing-payment behavior and invoice communications. The native paths can still accept independent payment. Keep Mollie initiation and settlement idempotent and preserve genuine excess receipts for native reconciliation. Compare the finalized renewal amount, currency and term at issuance and receipt. Use native receipt processing, and queue discrepancies only for staff with invoice-view permission.
- Keep `supports_subscriptions=false` and runtime subscription creation disabled until renewal callback settlement, native cancellation and applicable notices are implemented and reviewed.
- Local mandate management means synchronized metadata and administration workflows. It does **not** mean storing full bank account/card information or becoming the mandate's provider-side authority.

## Security-critical invariants

- Never mark an invoice paid based only on a browser redirect or untrusted webhook body.
- On webhooks, fetch payment state from Mollie using authenticated server-side requests. Match payment ID, internal attempt, invoice, account, amount and currency.
- Guarantee idempotency across webhook redelivery, user refreshes, cron retries and worker concurrency; use database uniqueness and state transitions, not just Mollie idempotency keys.
- Record only the correct, verified outcome through existing FOSSBilling payment/transaction service mechanisms. Avoid duplicate credits or double settlement.
- Recurring billing requires explicit consent, valid mandate state, appropriate payment method and safe retry policies.
- Handle pending, failed, expired, refunded and charged-back states, including async settlement timing.
- Secrets belong in secure runtime settings; never in source, test fixtures, logs, screenshots or GitHub issues.
- Maintain a strict **test-mode vs live-mode** boundary.
- `supports_one_time_payments` is enabled for development validation, protected by mocked-provider/native-accounting tests. Keep `supports_subscriptions` false. Do not claim production readiness without real Mollie Test-mode E2E evidence.
- A committed unique active-invoice reservation precedes payment creation. Preserve exact payload/idempotency identity across retries; never replay unresolved payment creation after 45 minutes or with a rotated credential. Subscription creation reserves the exact native order and original request on the settled attempt before POST. Recover ambiguous subscription outcomes through authenticated reads against the frozen request. Require explicit new enrollment for new subscription creation and keep historical consent verifiable.
- Only authenticated `paid` with a paid timestamp settles. Invoice locking, native transaction claims and the attempt settlement guard jointly protect accounting; never re-claim a transaction inside the adapter.
- Commit the verified credit, native invoice debit/paid state, transaction history and attempt guard atomically. Dispatch payment events after commit; native cron executes pending item tasks.
- Checkout never reserves or spends existing account credit. Previously charged items and prior invoice allocations fail closed until FOSSBilling provides a supported outstanding-balance API; currency mismatches, non-two-decimal currencies and Add Funds invoices also fail closed.
- Preserve attempts on upgrades/removal. Schema installation/update uses `SchemaSynchronizer::syncEntities()` for module entities only; no core migrations or destructive schema sync.
- Module dates use native Doctrine DATETIME columns, stored as UTC `Y-m-d H:i:s`; display uses the host timezone in that format. Keep conditional DBAL timestamp writes and absolute elapsed retry/lease comparisons. The development-only transition from epochs requires fresh module tables; no migration or automatic database reset is provided.
- CLI recovery must use the same native claimed transaction/verification path. Never clear an unresolved active slot simply to unblock a checkout.

## Source layout

```text
gateway/MolliePayments.php
module/Molliepayments/manifest.json
module/Molliepayments/Service.php
module/Molliepayments/PaymentService.php
module/Molliepayments/CustomerService.php
module/Molliepayments/MandateService.php
module/Molliepayments/Entity/MolliePaymentAttempt.php
module/Molliepayments/Entity/MollieCustomer.php
module/Molliepayments/Repository/AttemptRepository.php
module/Molliepayments/Repository/CustomerRepository.php
module/Molliepayments/Support/Amount.php
module/Molliepayments/bin/
module/Molliepayments/Support/MollieClientFactory.php
module/Molliepayments/Support/Credentials.php
module/Molliepayments/Support/ConnectionChecker.php
module/Molliepayments/Support/SdkUnavailableException.php
module/Molliepayments/Api/Admin.php
module/Molliepayments/Support/AdminTwigFactory.php
module/Molliepayments/templates/admin/mod_molliepayments_settings.html.twig
module/Molliepayments/icon.svg
module/Molliepayments/tests/Unit/
composer.json
docs/INSTALLATION.md
docs/PAYMENTS.md
docs/BRANDING.md
README.md
CONTRIBUTING.md
SECURITY.md
.github/workflows/ci.yml
```

`composer.json` installs the official Mollie SDK into `module/Molliepayments/vendor/`. This directory is untracked. The `MollieClientFactory` loads that autoloader lazily. Do not modify FOSSBilling's root Composer dependencies.

## Developer workspace

The expected WSL layout is:

```text
~/dev/MolliePayments-workspace/FOSSBilling/                # external test host
~/dev/MolliePayments-workspace/FOSSBilling/.local/MolliePayments/ # THIS repo
```

The host checkout has local symlinks:

```text
FOSSBilling/src/library/Payment/Adapter/MolliePayments.php
  -> FOSSBilling/.local/MolliePayments/gateway/MolliePayments.php
FOSSBilling/src/modules/Molliepayments
  -> FOSSBilling/.local/MolliePayments/module/Molliepayments
```

Do not add these symlinks or other modifications to upstream FOSSBilling. See [installation documentation](docs/INSTALLATION.md).

## Commands

From this repository, install standalone SDK dependencies:

```bash
composer install
```

From the FOSSBilling test-host root, run tests:

```bash
ddev exec ./src/vendor/bin/pest \
  --test-directory=../tests \
  --configuration=phpunit.xml.dist \
  src/modules/Molliepayments/tests/Unit
```

The `--test-directory=../tests` argument is required because Pest is in `src/vendor/` but FOSSBilling's tests are at `tests/`.

Never require real Mollie API credentials to run unit tests. Use mocked/faked SDK calls and disposable invoice fixtures. For actual API/webhook E2E testing, use only Mollie test mode and a disposable host/database.

## Expected agent workflow

1. Inspect the relevant source and its tests; establish FOSSBilling's current public integration contract before editing.
2. State assumptions and changes to the payment state machine or persistence.
3. Keep changes scoped to this repository; add tests for each behavior and edge case.
4. Run/describe unit tests and style checks. Do not claim tests ran if the environment did not execute them.
5. Maintain `README.md`, installation notes and compatibility instructions when behavior or dependencies change.
6. Verify no credentials or financial personal data were introduced.
7. Use a focused branch and pull request for substantial changes; document unresolved compatibility risks.
8. Do not imply a planned feature is functional or production-safe until verified.

## Attribution and trademarks

Mollie and the Mollie logo are trademarks of Mollie B.V. The round logo is an unmodified asset from Mollie's official PrestaShop extension, not licensed under Apache-2.0; preserve it unchanged. This is an unofficial integration. Read [BRANDING.md](docs/BRANDING.md).

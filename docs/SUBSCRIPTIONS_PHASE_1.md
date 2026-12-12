# Mollie Subscriptions native contract characterization

This document records the pre-implementation characterization. Its proposed grouping and exclusivity requirements were superseded when issue #10 adopted native Stripe and PayPalEmail parity. See [subscription creation](SUBSCRIPTIONS_CREATION.md) for current scope and release gates.

Issue [#10](https://github.com/StanLousberg/FOSSBillingMollie/issues/10) assigns scheduling, recurring payment creation and retries to Mollie. FOSSBilling remains authoritative for orders, renewal prices, taxes, discounts, invoices, accounting and service lifecycle. The adapter still advertises `supports_subscriptions=false`. The interval converter is isolated from checkout, and Phase 1 adds no provider lifecycle, schema or runtime subscription hooks.

The contract tests load unmodified FOSSBilling at `d23d53b24090d507439e2685ef728a25daf3f900` through the DDEV module symlinks. Fixtures use disposable native Doctrine entities and SQLite. Provider-boundary tests use fixture adapters and trigger no external payments. The installed Mollie SDK is v4.0.0. The latest tagged release was [0.8.9](https://github.com/FOSSBilling/FOSSBilling/releases/tag/0.8.9), which the [installation compatibility notes](INSTALLATION.md) exclude. Upstream main resolved to `5eec8f26d106cebf1b743cb73e05503eb06de610` during the check. Executable results apply to the installed revision.

## Scenario matrix

| Initial checkout or lifecycle | Executable evidence | Phase 1 disposition |
| --- | --- | --- |
| One monthly recurring order | Core resolves `1M` when the initial line matches the native renewal amount. Native callback renewal has one order and a credit-protection marker. | Candidate for single-order fallback once payment exclusion and notices are satisfied. |
| Compatible monthly orders together | Native merged renewal issues exact linked lines. The subscription period resolver rejects the combined source, and callback renewal chooses one order although ownership includes both. | Grouped scheduling disabled. A native merged invoice alone provides no collection protection. |
| Monthly and annual orders together | The resolver rejects the source. Provider cadence conversion yields one month and twelve months. | Separate terms with exact membership would be required. Multiple native rows referencing the combined source still derive ownership from the same invoice. |
| Recurring and one-time orders | Existing consent classification excludes the one-time order. A native subscription attached to the combined source still claims that order. | Keep one-time lines out of renewal. Combined-source native registration is unsuitable. |
| Equal periods with unequal dates | Native merge keys differ. | Separate schedule candidates. |
| Different currency, mandate or merchant context | Currency separates native merge keys and an order currency change removes current applicability. Core's merge key has no provider context. Combined-checkout tests reject mismatched profiles and conflicting mandates as authorization evidence. | Require exact currency and provider binding before grouping. Provider-context grouping has no Phase 1 runtime implementation. |
| Unsupported interval | Converter rejects intervals beyond the documented limits. | Proposed pay-once fallback where allowed, explicit exclusion for automatic-only. |
| Cancellation of one member | The shared-source assertion rejects a member while any other source order is live. A canceled order leaves the existing consent scope without adding other orders. | Keep grouped cancellation disabled. Future membership changes require confirmed provider outcomes and preservation of unaffected orders. |

Mollie accepts day, week and month intervals up to 365 days, 52 weeks or 12 months. A native annual period maps to twelve calendar months. SDK v4's `CreateSubscriptionRequest` passes the interval string through to Mollie. Native period validity, provider bounds, the actual renewal dates and provider month-end behavior are separate constraints. [Mollie Create subscription](https://docs.mollie.com/reference/create-subscription) · [Mollie Recurring payments](https://docs.mollie.com/docs/recurring-payments)

## Native ownership and proposed persistence

`ServiceSubscription::create()` will persist an invoice relation even if the native subscription eligibility resolver rejects that invoice. `hasActiveSubscriptionForOrder()`, `hasUncanceledSubscriptionForOrder()` and shared cancellation derive membership from invoice order lines, including supported legacy links. `generateRenewalInvoiceForSubscriptionPayment()` resolves one source order and requires a single-order renewal shape. Stripe and PayPal use this native resolver when a subscription payment arrives ahead of invoice generation. Their provider-specific cancellation confirmation and scheduling branches do not automatically apply to Mollie. In particular, Core's generic cancellation marks a native record canceled after calling an optional adapter method, and generic already-canceled status counts as confirmed. A local status alone cannot retire a Mollie schedule or release an in-flight term.

If exclusivity is established, use a real single-order source for native registration only where its ownership and lifecycle match. Persist provider-specific identity once, referencing the existing immutable first-payment attempt and Customer/mandate mapping. A durable creation reservation must precede the remote POST and keep uncertain requests recoverable. For grouped support, add explicit group membership only when another order can safely share a schedule, with one active or unresolved membership per order. Use the same exact membership to generate/select a native renewal and to reconcile cancellation. Add a cycle-to-native-invoice association when callback settlement is implemented. Native transaction claims and `recordGatewayPayment()` remain the settlement contract. Match authenticated provider payment and exact term before applying a receipt, carry genuine mismatches into native reconciliation and preserve paid-event dispatch after commit. Existing first/one-off tests cover native settlement. Subscription callback settlement remains unverified.

## Competing payment and lifecycle

- Native subscription-marked invoices reject ordinary full credit payment. An executable test also verifies the explicit partial-credit guard. Issuance-time credit checks the same marker in Core. A native active subscription by itself leaves an ordinary invoice payable from credit.
- The guest invoice payment API reaches a real competing Custom gateway on an issued marked invoice assigned to Mollie, before any provider callback. This is executable via the actual checkout service. A customer session goes through the same payment service. Already-issued provider links outlive local form display. Browser and stale-provider-link behavior remain unverified.
- Staff saved-method charge reaches the Stripe or PayPal provider boundary despite the marker and Mollie assignment. Native cron has separate candidate selection. Its source subscription exclusion joins legacy invoice item references and applies gateway filters. Direct staff charging bypasses that cron selection. Staff manual/offline transaction recording has its own authorization and processing path. Those paths require explicit coordination before automatic collection. The staff offline test records a fixture receipt and settles the marked invoice while the source subscription remains active. Cron priority was inspected at source.
- Pending bank-clearing transactions and unresolved gateway charge attempts are guards for actual payment activity. Before Mollie creates its own payment, neither is proof of exclusive collection. After an initial failure, Mollie may retry autonomously. A synthetic transaction or placeholder charge attempt would misrepresent payment state.
- Order update, cancel, delete and suspend have native events. Shared cancellation protection is executable. Suspension is considered renewable by the native subscription renewal helper. Order suspension and force deletion need independent provider reconciliation before any live ownership workflow, including outstanding retries and orders that disappear locally.
- With a competing checkout gateway or staff saved-method payment, both the single and grouped candidates remain disabled. The usable fallback is the existing first-payment and pay-once flow. No safe automatic fallback has been demonstrated, even on a single-gateway host.

## Pricing and invoice issuance

`resolveRenewalLine()` reads the existing order price and quantity and uses registrar/TLD pricing and native currency conversion for domains. The native item generator applies renewal promotion adjustments and records native redemption state. Generation builds tax-aware lines through Client tax eligibility and native tax defaults. The tested single and merged invoice paths obtain gross totals through `getTotalWithTax()`, with exact order links, quantities, currency, renewal line periods and due date. Initial setup and discount fixture lines are excluded. Domain and recurring-promotion pricing were reviewed in source. Their end-to-end subscription consistency remains unverified.

`BeforeAdminOrderUpdateEvent` carries filtered proposed changes, including price and period. `AfterAdminOrderUpdateEvent` can observe an update inside the transaction, so an observer should defer remote effects until the local update is committed. A change to the catalog or registrar can change a future renewal without an order update. Explicit staff generation emits before/after renewal events. The common issuance service emits `BeforeAdminInvoiceIssueEvent` while the invoice is still a draft and `AfterAdminInvoiceIssueEvent` after issuance, as verified in both generation paths. The latter is the first shared event for checking the finalized invoice. `AfterAdminInvoicePaymentReceivedEvent` is the native payment-completion notification.

Later consistency work should compare a fresh authenticated Subscription GET under the bound credentials against integer-minor-unit gross amount, currency, exact native order links and renewal term, including the intended due date and `nextPaymentDate`. Also require matching customer, profile, environment, mandate and collectible status. A post-issuance observation cannot stop Mollie's autonomous debit. Verify sufficiently early before the schedule and reconcile individually any already-created payment or retry. Report inaccessible or mismatched schedules as unresolved. [Mollie Get subscription](https://docs.mollie.com/reference/get-subscription)

## Email contracts

- Issuance selects `mod_invoice_created` for a positive unpaid invoice. The callback-renewal test observes that template even for a subscription-marked invoice. Paid confirmation uses `mod_invoice_paid` through the native payment event. The native settlement replay test observes one paid confirmation. Module settlement should dispatch the native paid event once.
- Staff reminders and the before-due path call `sendInvoiceReminder()`, where a before-send extension event can veto one invoice. The native overdue handler sends `mod_invoice_due_after` directly and bypasses that event. A test exercises both paths and observes the overdue billing-recipient handoff through the native invoice service. Batch suppression by throwing would disrupt other invoices and is not a per-invoice solution.
- Core's Email service supports editable templates discovered under an active module's `templates/email`, or explicitly registered with the native template service. It queues by default and supports `to_client`, validated billing email and attachment payloads. The Invoice service exposes `withBillingRecipient()` and `getInvoicePdfAttachment()`. A native test creates and edits a module template, renders it with native Twig and verifies the queued recipient and fixture attachment. File-backed discovery, invoice PDF generation and delivery transport were inspected at source. Template replacement and delivery remain unverified.
- Priority listeners can stop propagation of the shared issued and due events. That also suppresses later observers, and skipping the built-in issued listener skips its queue-and-checkpoint transaction and hash refresh. The host dispatcher exposes no public selective listener removal. A per-invoice replacement policy for the issued payment request and overdue notices is still required. Globally disabling native templates would affect ordinary invoices and does not establish a supported mixed deployment.

## Before Phase 2

1. Decide whether to pursue generic Core extension points for per-invoice collection ownership and mail routing separately, or keep automatic collection disabled on this revision.
2. Confirm single-order-first scope if those contracts become available. Combined initial invoices require exact module-owned membership and evidence for scoped termination before they can use automatic collection.
3. Confirm eligibility rules for variable-price or calendar-sensitive products, explicit automatic-only exclusions and notice lead time before charging. A failed payment alone cannot release manual checkout while Mollie may retry.

No browser or genuine Mollie subscription was exercised.

## Verification commands

Run these from the DDEV FOSSBilling root with the adapter and module symlinked. The MariaDB command assumes the dedicated disposable `molliepayments_test` database exists and uses local DDEV database defaults. Existing CI hosts missing the newer subscription renewal APIs skip the affected native characterizations.

```bash
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Unit --compact
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Unit/NativeSubscriptionContractTest.php --compact
ddev exec env MOLLIEPAYMENTS_MYSQL_URL=mysql://root:root@db:3306/molliepayments_test ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Integration
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Invoice/tests/Unit/ServiceSubscriptionTest.php src/modules/Invoice/tests/Unit/RenewalQuoteRecoveryTest.php tests/Unit/Payment/Adapter/StripeTest.php tests/Unit/Payment/Adapter/PayPalEmailTest.php --compact
ddev exec ./src/vendor/bin/php-cs-fixer fix --config=.local/MolliePayments/.php-cs-fixer.php --dry-run --diff --sequential
```

Run `git diff --check 7671eaac9a8330ad5c6e34925939df61a0e06f43 HEAD` from the MolliePayments checkout.

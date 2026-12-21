# FOSSBilling core proposals

Issue #10 Phase 1 reproduces the source-invoice ownership mismatch, payment initiation gaps and overdue reminder limitation on unmodified Core. Future generic extension points for exact subscription coverage, per-invoice payment exclusion and notification policy can be evaluated upstream. See the [Phase 1 contracts](SUBSCRIPTIONS_PHASE_1.md).

These are proposals only. No core changes or alternative billing services are implemented in MolliePayments. Each capability would also benefit Stripe, PayPal, Adyen and other gateways.

## Gateway refund contract

Let adapters identify their own refundable native receipts while Core validates the invoice, gateway and receipt association. Generalize the existing PayPal refund attempt and reconciliation support so Core can retain a durable request identity for asynchronous or uncertain refunds and record confirmed funds exactly once. Keep credit notes, receipt history and balance handling in Core. See [refund limitations](PAYMENTS.md#refund-limitations).

## Gateway chargeback and reversal contract

On installed Core `e2a9dbc91`, PayPal AutoPay maps chargebacks to invoice refunds. Its partial path uses an idempotent external-reversal reference on a custom-line credit note. Its full path can roll back renewed order terms, and a canceled reversal is referred to staff. Stripe and PayPalEmail provide no general chargeback contract on this revision or published 0.8.9. Core has no paired operation to record and reverse a chargeback against a canonical gateway receipt, including an unallocated renewal receipt. The native transaction callback and email queue are usable independently.

A shared contract should preserve the original receipt and invoice history and apply provider chargeback and reversal references idempotently. Core should determine how each movement affects invoice allocations, credit notes and client funds, including partial and unallocated receipts. MolliePayments currently records callback review and queues notices for [manual reconciliation](PAYMENTS.md#chargeback-handling).

## Partial account-credit allocation

Expose a native invoice operation that atomically allocates available credit to an invoice and returns the remaining amount. Core must own allocation identity, concurrent spending, reversals, audit entries and invoice locking. An adapter should receive an immutable external-payment amount, not manage wallet reservations. Define the behavior when credit arrives or another payment settles after external checkout creation.

## Authoritative outstanding balance and settlement

Expose an invoice service returning currency, total, allocated amount, outstanding amount and an accounting revision in exact decimal money. Include tax rounding, adjustments, credit notes and charged items. Provide an atomic external-payment settlement operation that checks the revision, credits the receipt, debits the invoice, records the native transaction and defers events/provisioning until the outer transaction commits.

Current `getTotalWithTax()` reports the total; `tryPayWithCredits()` settles a fully covered invoice but dispatches events/tasks before a surrounding transaction commits. Per-item `markAsPaid()` charging can differ from invoice-level VAT rounding. A common API would remove the remaining small settlement bridge from adapters without sacrificing atomicity.

The deferred settlement contract should also specify when row locks are acquired relative to consistent reads. On MariaDB with snapshot isolation enabled, a snapshot established before locking provider state can make a later write fail when another worker updates that state. MolliePayments now acquires its native invoice lock and module attempt lock before invoice refresh; this is confined to its existing provider-state bridge. A reusable host settlement API should preserve that ordering without taking responsibility for Mollie-specific mandate metadata. No core modification is required for this fix.

## Native unsuccessful transaction outcomes

Separate callback processing status from financial outcome. Represent canceled, failed and expired provider payments as ordinary unsuccessful results with zero money received, distinguishable from technical exceptions. Define API/UI labels, retry behavior, duplicate callback handling and report filters. Preserve existing transaction status compatibility and immutable payment history.

Until core supports this, MolliePayments uses existing `processed` with amount `0.00`, type `unknown`, provider status and an explanatory note. This records handled callbacks without creating revenue or customer credit; third-party reports must not equate processed-row counts with successful payments.

Subscription failures also use native transaction associations for the original subscription invoice and the verified renewal invoice. A native historical renewal resolver could use a provider-supplied cycle or invoice identifier when available. Mollie's documented payment fields do not provide that identifier. The adapter retains ambiguous paid receipts through the native reconciliation path. See [subscription failure and retry handling](SUBSCRIPTIONS_CREATION.md#failed-payments-and-retries).

## Provider Customer mappings

Issue #7 adds only Mollie-specific Customer identifiers, creation identity and recovery state. These are provider integration responsibilities and do not require core accounting or client lifecycle changes. No generic customer synchronization, consent system or recurring scheduler is implemented. PR #18 consumes the internal Customer service explicitly for consent-based first-payment onboarding and authenticated provider mandate verification. Automatic recurring collection remains disabled.


Issue #8 review: recurring-order recognition and order-scoped mandate authorization are provider integration concerns and use existing native invoice/order entities. No invoice calculation, renewal scheduler or generic subscription mechanism is added. Fixed-total native subscription eligibility is deliberately kept separate. The observed authenticated CSRF/session mismatch also affects a native API and remains a host investigation; this adapter preserves security rather than implementing a replacement session/nonce mechanism. See `docs/VALIDATION.md`.


## Native transaction association recovery

`ServiceTransaction::create()` associates only its top-level `invoice_id`; nested stored IPN `get.invoice_id` is an untrusted hint. Permissive/historical creation can retain such a hint without an association. Current `ipn.php` forwards the top-level ID, so nested data alone does not establish which historical caller omitted it. MolliePayments can safely attach an existing verified attempt invoice to a currently claimed, unprocessed transaction through the public entity relation and Doctrine, under invoice/attempt/transaction locks. This requires no host patch and does not trust the GET hint.

A reusable host contract for provider-verified association of a claimed transaction, with compare-and-set semantics and explicit processed-history protections, would benefit other gateways. Processed associations are currently frozen by native updates. Historical corrections therefore require a separately designed, permission-checked, audited **association-only** upstream workflow with independent provider verification; it must preserve transaction amounts, balances, invoice paid state and settlement audit records. This extension deliberately provides only read-only orphan diagnostics and no SQL backfill or alternative financial engine.

The current form-IPN entry point also requires an invoice ID before adapter dispatch. Consequently an unbound public Mollie callback cannot be rescued inside the adapter at all. Generated MolliePayments URLs remain invoice-bound; an upstream provider-authenticated dispatch/association contract would be needed to support unbound public callbacks without trusting nested GET data or weakening creation validation.

## Native template discovery in source workspaces

`TwigLoader::getModuleTemplatePaths()` uses Symfony Finder without following module symlinks. A supported native module-template registration hook or symlink-aware discovery would remove the narrow `AdminTwigFactory` fallback. It must preserve theme precedence and the configured native filters, locale, timezone and CSRF setup. No Core or theme modification is included here.

## Native reuse review

The [2026-11-07 audit](FOSSBILLING_NATIVE_REUSE_AUDIT.md) rechecked these proposals against pinned Core, installed/current main and stable 0.8.9. Existing `PayGatewayCustomer` is a gateway/client cache with cascading removal; it lacks environment/profile separation, encrypted creation snapshots and fenced unresolved-request recovery. MolliePayments retains its durable provider mapping instead of duplicating data into that cache. No generic customer subsystem is proposed or implemented.


## Read-only renewal quotes

A native read-only renewal quote including applicable taxes, renewal discounts and quantities would benefit every gateway's authorization page. Core currently exposes renewal line and promo resolvers but no complete read-only tax-inclusive renewal preview. MolliePayments composes those existing resolvers for an explicitly tax-exclusive current price and keeps the first invoice's tax-inclusive total separate. It does not generate temporary invoices, project tax or add a billing calculator. Actual future renewal invoices determine collection amounts.


## Gateway checkout policy and theme consent

Core already persists arbitrary adapter config, renders native select fields and returns `invoice_hash`/selected gateway after cart checkout. These are reused without changes. MolliePayments' mode only selects between provider `oneoff` and consent-backed `first` invoice payments; it is not a generic subscription or cart implementation. Cart themes may call an authenticated module endpoint after native checkout instead of triggering the ordinary invoice payment callback. Eligibility, explicit consent/source, Customer mapping and mandate verification remain provider integration concerns. No Core payment-mode API, cart fork or additional persistence is needed for this change. Native credits/free orders and non-Mollie gateway policies remain outside this adapter.


## Final hardening: availability and session consistency

Native gateway listing does not expose invoice-specific adapter eligibility filtering. MolliePayments therefore retains native capability flags and refuses unsuitable `recurring_only` checkout explicitly before provider creation. An upstream invoice-aware eligibility hook could improve every gateway's selection UI; no Core/theme override is introduced here.

A new disposable browser run reproduced native CSRF rejection on both onboarding and an unrelated native profile request: form nonce and decoded CSRF cookie matched, but the persisted session nonce differed. The configured public origin/form action matched and native API/session unit tests passed. The host session/persistence cause remains open; no adapter-specific session mutation or CSRF bypass is justified. Core's optional-empty-cookie semantics are now matched while session nonce enforcement remains mandatory.

Settled mandate recovery reuses native `AfterAdminCronRunEvent`, `NamedLock`, existing Invoice/Transaction entity reads and attempt/Customer leases. It validates the original processed transaction and performs provider GETs plus local mandate status writes, without entering claimed transaction processing or creating transaction audit rows. Explicit unsettled financial recovery retains the native claimed processing path. No collection scheduler or billing feature is added. See [the final corrections](PR18_FINAL_FIXES.md).

## Multi-order consent scope

V4 classifies native invoice items and order periods independently of Core's fixed-total subscription check. The provider authorization snapshot is stored on the existing module attempt; it does not become a generic order mandate registry or renewal scheduler. Native setup/discount lines and one-time orders stay in the first invoice amount without entering recurring consent. Core's renewal line/promo resolvers provide per-order prices; different intervals are never combined into a synthetic billing period.

Exact order IDs do not exist before native cart checkout. Custom themes therefore obtain the invoice-backed v4 notice after Core creates its orders/invoice and explicitly confirm that scope before starting a payment. No replacement cart, API/session transport, nonce generator or Core modification is delivered. Historical v2/v3 keep their conservative classifier for financial/security compatibility, with replay and settlement regressions preserving their evidence.

## Authorization lifecycle correction

Historical Mollie consent is provider-specific immutable evidence, while native order state determines current per-order applicability. Core's activation/update/cancellation events and `cancel_at_period_end` metadata do not require module event consumers that rewrite consent. Live native entity reads exclude only the affected original IDs; names and renewal prices remain future invoice data. Core's post-activation domain renewal resolver demonstrates why reconstructing acceptance from current prices is incorrect. Financial settlement keeps its native invoice/transaction locks and accounting bridge. No host change, registry, new persistence or recurring scheduler is introduced.

## Administrator mandate management (issue #9)

See [Admin mandate management](ADMIN_MANDATES.md) for post-settlement registration, targeted verification, revocation reconciliation and customer consent requirements.

Issue #10 now follows the native single-order subscription flow. The observed competing-payment and notice behavior remains part of the compatibility record. Subscription creation uses the native Subscription service and keeps only Mollie request recovery data on the existing attempt. See [subscription creation](SUBSCRIPTIONS_CREATION.md).

## Subscription provisioning after native activation

The native order activation event and transactional job queue cover committed subscription provisioning. MolliePayments handles the event directly outside a transaction and enqueues the enrolled attempt through Core when activation is still in a transaction. The native Stripe, PayPalEmail and MolliePayments integrations all register verified schedules through the native subscription service. This flow requires no additional Core hook or billing persistence.

## Validate manual subscription status changes before persistence

On the CI pin and FOSSBilling main at `cbdda86fa`, the native admin `invoice_subscription_update` action delegates to `Invoice\ServiceSubscription::update()`. The service calls the gateway cancellation method when the requested status is `canceled`. Other requested statuses go directly to persistence. There is no subscription update validation hook. The available subscription create and delete events fire after persistence.

Stripe implements immediate and period-end cancellation and uses authenticated provider reads to synchronize subscription status through the native gateway-link methods. PayPalEmail implements cancellation and applies provider cancellation confirmations from its verified IPNs. Its subscription modification IPN updates the amount and period through the native admin API. Neither adapter has a pre-persistence contract for manual status transitions.

Core should expose an optional gateway validator for manual status changes. Invoke it with the current stored subscription identity and status and the requested status before mutating the entity, flushing changes or calling the provider. A validation failure should return an actionable error through the native admin API and leave the full update unapplied. Keep authenticated gateway synchronization and confirmation on their existing paths. A request to cancel should still use the existing gateway cancellation workflow.

MolliePayments would reject every change from `canceled` to another status with a message that a new subscription requires fresh enrollment. It would also reject manual suspension and activation because those edits cannot change the Mollie schedule. Validation would require no Mollie API request. Canceling a single subscription should retain its native record, Customer mandate, consent evidence and receipts.


## Gateway receipt allocation after reconciliation

Provide a permission-checked native operation to allocate an existing verified gateway receipt to an exact invoice without posting the receipt again. Validate adapter-specific provider identity, invoice ownership, currency, outstanding balance and competing payments under native locks. Preserve the receipt fingerprint and audit history. Define how a confirmed gateway termination can release an issued subscription renewal for native credit allocation after staff verifies that no payment is still in flight. Current **Apply Credit** rejects subscription-marked invoices, and `reconcileGatewayReceipt()` only authenticates supported Stripe and PayPalEmail receipt shapes. Manual one-time gateway checkout remains a separate native path.

On Core `e2a9dbc91`, cancellation confirmation updates the subscription and its confirmation marker. The invoice retirement path only acts on unissued drafts. Add an idempotent native release operation for an issued renewal that checks the confirmed gateway link, current order-to-invoice link, ownership, outstanding balance and native payment claims under Core's renewal and settlement locks. Require the gateway or authorized staff to resolve pending provider payments and ambiguous receipts before release. Preserve the invoice, ledger, and order term. Release should make ordinary payment paths available without applying credit or renewing the order as a side effect. A delayed verified receipt must still be recorded through native deduplication and remain unallocated when the canceled subscription cannot authorize its association.

## Client invoice credit API dispatch

On Core `e2a9dbc91`, the signed-in invoice template calls `client.balance_get_total`. The dispatcher interprets the first segment as a module name and attempts to load a Balance module. The credit method actually lives in `Client\Api\Client`, so the native template needs the dispatch name `client.client_balance_get_total`. Enabling an extension cannot resolve this call on the current checkout because it ships no Balance module.

See [the three upstream issue drafts](PR24_UPSTREAM_ISSUE_DRAFTS.md) for reproductions and regression criteria. These Core changes are outside the adapter. The template correction was applied separately to the disposable test host. It restored signed-in invoice rendering and checkout. It is not part of the adapter diff.

## Operational handling of an ambiguous Mollie retry chain

A previously verified exact payment association can be reused. For a new payment ID, unresolved failures are scoped to the same gateway, provider subscription and source invoice. An unbound failure remains ambiguous without a completed, allocated Mollie receipt that demonstrably follows it. A known term paid independently can still have outstanding provider retries. Mollie does not supply a documented term or retry-parent identifier per receipt. New receipts can therefore remain unallocated even when the subscription continues collecting.

Staff can compare provider and native audit records, confirm provider termination, and check payments still in flight before arranging manual payment through an eligible gateway. Cancellation preserves the original order reservation, so it does not permit automatic re-enrollment on that order. A staff warning could expose unallocated receipts without changing subscription state. Any policy to cancel continued collection requires an explicit operational decision and does not resolve existing receipts or release the issued draft.

### Native received transaction pacing

MolliePayments leaves temporary authenticated read failures in Core's received state. The pinned Core processes received transactions in its native scan and does not provide a per-transaction next-attempt timestamp or a per-gateway batch budget for that scan. A future host contract could let adapters signal a deferred authenticated read with a due time and let Core select bounded, due work fairly across gateways. Module-specific recovery can remain on the existing attempt and customer records.

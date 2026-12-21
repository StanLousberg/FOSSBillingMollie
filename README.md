<p align="center">
  <img src="gateway/assets/mollie-icon.png" alt="Mollie round icon" width="64" height="64">
</p>

# MolliePayments

An independent Mollie payment gateway and companion extension for FOSSBilling, using the official Mollie PHP SDK v4. No FOSSBilling core changes are required.

**Development only; not production-ready.** One-time Hosted Checkout, verified webhooks, native invoice settlement, encrypted Test/Live credentials, connection testing and CLI recovery are implemented. Real Test-mode payments and public callbacks have been verified; remaining validation gaps are recorded in [VALIDATION.md](docs/VALIDATION.md). Explicit customer consent, invoice-backed first-payment checkout, mandate verification and read-only onboarding recovery are implemented; see the [client URL and provider limitations](docs/PAYMENTS.md#first-payment-onboarding-issue-8). Internal Customer creation/reuse and CLI Customer recovery remain available; Customer creation, verification, idempotent retry and recovery have been validated against the real Test API using disposable fixtures. Administrator-only mandate overview, automatic post-payment registration and verified revocation are implemented; see [Admin mandate management](docs/ADMIN_MANDATES.md) for permissions, upgrade steps and replacement-authorization limitations. The opt-in disposable Test preview covers native subscription registration, renewal receipts, failure and termination notices, verified cancellation and administrator discrepancy notices. On subscription-capable hosts, activate it through the native gateway’s **Allow subscriptions** setting while using Test mode. See [the subscription workflow](docs/SUBSCRIPTIONS_CREATION.md).

The Test preview retains verified receipts when the renewal term is ambiguous. Confirmed cancellation does not release an issued subscription renewal invoice for native credit settlement, and Core has no supported in-place allocation path for an existing unallocated Mollie receipt. See the [subscription workflow and recovery guidance](docs/SUBSCRIPTIONS_CREATION.md) and [PR #24 verification closeout](docs/VALIDATION.md#pr-24-verification-closeout).

MolliePayments owns provider communication and payment-attempt idempotency. FOSSBilling owns balances, invoice pricing/tax, accounting and activation. Existing account credit is never reserved or split by this adapter; unsupported partial invoice allocations fail closed.

Mollie gateway refunds for one-time and subscription payments are deferred pending native FOSSBilling support for Mollie receipts and asynchronous refunds. See [refund limitations](docs/PAYMENTS.md#refund-limitations).

Verified chargebacks and observed reversals on settled one-time and native subscription payments queue deduplicated administrator notices for manual financial reconciliation. See [chargeback handling](docs/PAYMENTS.md#chargeback-handling).

Normal checkout offers the authorization page to an authenticated owner of a native-eligible single-order invoice. Combined, mixed and otherwise ineligible invoices can use **Pay once** where allowed. Automatic-only mode refuses them explicitly. A first payment pays the initial invoice and records consent for the exact order. Historical consent and verification remain available for earlier attempts.

The recurring authorization page names your configured company and lists each recurring product and its current renewal price (after native renewal discounts, excluding tax) separately from the first invoice payment (including tax). The Test preview authorizes a fixed charge equal to the first invoice total using the mandate established through Hosted Checkout. FOSSBilling issues renewal invoices independently.

Gateway payment modes (`both`, `one_time_only`, `recurring_only`) are configured natively. Custom themes can submit explicit consent after native cart checkout and continue straight to Mollie; see the [theme integration contract and example](docs/CUSTOM_CART_CHECKOUT.md). Test enrollment follows the saved native gateway flags.

Deleting a client through FOSSBilling administration also removes the Mollie Customers linked by this module. See [Customer deletion and retries](docs/PAYMENTS.md#client-deletion).

## Development setup

Development requires PHP 8.3+, Composer 2 and a Mollie Test key for real checkout validation. Issue #14 verified FOSSBilling preview `e2a9dbc91d9ab0f322a47b869a58fccada0ff0c3` on PHP 8.3.30 with SQLite and MariaDB 11.8. CI also targets preview `7bc90195a535a03d33b4d0db91f41ba6989dee8a` and upstream `main`.

MolliePayments relies on native encrypted gateway secrets, Doctrine module schema sync, invoice and balance locks, transaction claims, deferred payment events, and file-backed email template registration. The Test subscription preview also needs native renewal invoice, receipt and cancellation contracts. Published FOSSBilling 0.8.9 lacks required Doctrine invoice, transaction and schema contracts. See the [installation and compatibility notes](docs/INSTALLATION.md).

1. Follow [INSTALLATION.md](docs/INSTALLATION.md) to prepare the separate host, install SDK dependencies and link the gateway/module. Reuse existing workspaces and DDEV configuration.
2. Configure credentials in the native payment gateway settings and run **Extensions → MolliePayments → Settings → Test connection**.
3. Follow [PAYMENTS.md](docs/PAYMENTS.md) for checkout behavior, limitations, migration precautions and recovery. Use Test mode exclusively during development.

From this repository, `composer install` installs the locked SDK into `module/Molliepayments/vendor/`, independently of the host. Automated tests need no real credentials; commands and results are in [VALIDATION.md](docs/VALIDATION.md).

## Project guide

| Location | Purpose |
| --- | --- |
| `gateway/MolliePayments.php` | Native gateway entry point and branding configuration |
| `module/Molliepayments/` | Checkout, provider verification, attempts, connection settings and CLI recovery |
| `module/Molliepayments/tests/` | Provider fakes with native SQLite accounting and separate MariaDB concurrency tests |
| [AGENTS.md](AGENTS.md) | Permanent architecture and coding rules |
| [Native reuse audit](docs/FOSSBILLING_NATIVE_REUSE_AUDIT.md) | Reviewed Core contracts, exact source revisions and retained integration safeguards |
| [Core proposals](docs/FOSSBILLING_CORE_PROPOSALS.md) | Generic host capabilities proposed upstream; not implemented here |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Contribution workflow |
| [SECURITY.md](SECURITY.md) | Private vulnerability reporting |

This unofficial project is not affiliated with or endorsed by Mollie B.V. or FOSSBilling. **MolliePayments** is the product name; `StanLousberg/FOSSBillingMollie` is only the GitHub repository identifier.

Source code is licensed under [Apache-2.0](LICENSE). Mollie's original logo and trademarks are separate from that license; see [BRANDING.md](docs/BRANDING.md).

Pending mandate verification uses bounded native cron checks without new transactions or accounting changes. Readiness requires an explicit provider payment/mandate relation; expired pending records require manual review. See the [PR #18 final corrections and validation limits](docs/PR18_FINAL_FIXES.md); automatic collection remains disabled.

### Payment recovery

Staff with MolliePayments recovery access and invoice view permission can open **Extensions → MolliePayments recovery** to review unresolved payment creation, settlement, mandate, subscription and customer cleanup records. The details link to the original native transaction or provide a targeted host CLI procedure. Follow the [recovery validation and operator guide](docs/VALIDATION.md#molliepayments-recovery) for retry schedules, permissions, callback measurements and outage monitoring.

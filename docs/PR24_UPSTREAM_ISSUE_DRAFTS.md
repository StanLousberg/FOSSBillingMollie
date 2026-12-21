# FOSSBilling issue drafts from MolliePayments PR #24

Source locations refer to Core `e2a9dbc91`.

## A. Signed-in invoice template dispatches credit lookup to the wrong module

**Current behavior and reproduction.** Sign in as the owner of an issued unpaid invoice and select Pay. The invoice template fails with “FOSSBilling module balance is not installed/activated,” even when free credit is zero. At `src/modules/Invoice/templates/client/mod_invoice_invoice.html.twig:103`, the template calls `client.balance_get_total`. The dispatcher in `src/core/Api/Dispatcher.php` interprets the first segment as the module. The method is defined in `src/modules/Client/Api/Client.php`.

**Expected behavior and smallest change.** Use `client.client_balance_get_total` in the invoice template. Preserve the owner check and the native free-credit calculation. The lookup must not move funds.

**Regression coverage.** Render the invoice through the real API dispatcher as its owner with zero and positive free credit. Check payment controls and the conditional credit action. A guest or non-owner must not fetch the owner’s credit.

## B. Release an issued subscription renewal after confirmed gateway cancellation

**Current behavior and reproduction.** Issue an unpaid renewal for a native gateway subscription, confirm provider termination through the native cancellation path, and attempt Apply Credit. The issued invoice retains `subscription_payment_draft = 1`. Under `src/modules/Invoice/`, `ServiceSubscription::confirmCancellationFromGateway()` records terminal status, `Service::retireSubscriptionDraft()` handles unissued drafts, and `Service::applyCredit()` rejects the issued marked renewal.

**Expected behavior and smallest change.** Expose an idempotent native release operation for the exact issued unpaid renewal. Under native renewal and settlement locks, verify the confirmed gateway link, current order-to-invoice link, ownership, outstanding balance and competing payment claims. Require provider or staff resolution of pending payments and ambiguous receipts before release. Preserve the invoice, ledger and order term. Release enables ordinary payment paths without allocating funds or advancing the order. Late verified receipts still need native receipt deduplication and remain unallocated when their term is unresolved.

**Regression coverage.** Cover rejected release during an in-flight charge, repeated release, concurrent manual or credit settlement, a late paid callback and the next manual renewal. Assert unique booking, settlement and renewal.

## C. Allocate a verified unallocated gateway receipt without crediting it again

**Current behavior and reproduction.** Process a verified Mollie subscription payment with ambiguous term evidence so the native ledger retains it unallocated. Independently establish the correct target invoice, then try staff receipt reconciliation. `src/modules/Invoice/Service.php::reconcileGatewayReceipt()` recognizes Stripe and PayPalEmail receipt shapes. Ordinary Apply Credit does not associate the original Mollie receipt with the invoice.

**Expected behavior and smallest change.** Extend the permission-checked native operation with a gateway verification contract and explicit target selection. Authenticate the provider identity and validate client, currency, receipt fingerprint, outstanding balance and competing payments under native locks. Allocate only the existing verified receipt and preserve its original audit link. Never repost the credit, consume unrelated funds or infer a term from arrival time.

**Regression coverage.** Cover a verified Mollie allocation, repeat and concurrent requests, foreign client or currency, changed or settled target, unresolved term and rollback. Assert the original receipt stays unique and any invoice completion runs once.

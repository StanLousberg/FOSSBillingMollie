# Mollie Subscription creation and native registration

Issue [#10](https://github.com/StanLousberg/FOSSBillingMollie/issues/10) follows the installed Stripe and PayPalEmail implementations. FOSSBilling owns invoice amounts, order lifecycle, accounting and subscription administration. Mollie owns collection scheduling and retries. The adapter still advertises `supports_subscriptions=false`. The existing native-cron hook leaves creation disabled, and the internal creation flow accepts Test credentials only. The first-payment callback records settlement and mandate evidence. Provisioning can wait for asynchronous native order activation through the cron hook.

## Checkout eligibility

The native Subscription service resolves the source invoice period. The gateway also requires exactly one genuine recurring order, a supported Mollie interval, matching order/invoice currency, matching native renewal subtotal and no existing active subscription. The subtotal check uses existing native renewal line and promotion services and also covers the pinned host, whose native resolver can accept a mismatched undiscounted amount. This fixed-term foundation excludes checkout-only adjustments and orders with promotions. Standard checkout, the authorization view, the custom consent API and provisioning share the eligibility decision. A combined or ineligible invoice uses Pay once where permitted. Automatic-only mode refuses it explicitly. Previously accepted historical payments retain their stored consent, settlement and GET-only mandate recovery.

## Creation and recovery

1. Confirm the authenticated paid first payment through the existing native transaction and attempt guard. Recheck immutable v4 consent, order scope and fixed gross amount.
2. Require an active native order, an activation timestamp, an executed source order item and a future renewal date from native expiry. The fixed-card Test path requires the first collection date to be at least three calendar days ahead. Method-specific notices and genuine delivery evidence must be reviewed before enabling runtime collection. Direct debit, PayPal and introductory offer handling are outside the enabled scope. Historical payment and mandate verification continue for their supported methods.
3. Refresh the original Customer, profile and exact mandate through the existing onboarding verification and mapping lease. Require a valid customer-not-present card mandate with no local revocation marker and the same credential/environment binding. Recheck native terms before creation.
4. Save the exact request and unique native order reservation on the settled attempt. Send the SDK v4 subscription POST using the original Test Customer and mandate, fixed amount, interval, future start date, native callback URL and attempt-bound idempotency key and metadata. Provider calls take place outside database transactions.
5. Authenticate a Subscription GET and match provider identity, Customer, profile, environment, mandate, exact amount/currency, interval, start date, next collection date and callback metadata. Register the verified active SID, client, gateway, native period and original invoice through `Invoice\ServiceSubscription::create()`.
6. After a lost response, search the first page of the original Customer's subscriptions for the exact creation marker and verify the match with GET. After interrupted local registration, use the saved SID with GET. An absent, conflicting or unreadable result leaves the request reserved for review. The module never repeats the subscription POST once the request is reserved, even when the original idempotency window has expired. A crash before any POST also leaves a reservation requiring review. No runtime configuration, HTTP API, admin action or CLI enables this flow.

Mollie binds API-key mode/profile to the credential. The request sends neither `testmode` nor `profileId`. The provider idempotency key protects the original submission within Mollie's credential-specific one-hour window. The committed reservation provides the longer-lived protection. [Create Subscription](https://docs.mollie.com/reference/create-subscription) · [Get Subscription](https://docs.mollie.com/reference/get-subscription) · [Mollie API idempotency](https://docs.mollie.com/reference/api-idempotency)

## Native comparison

Stripe creates a provider subscription from its authenticated setup intent, keys creation by invoice, gateway and request parameters, retrieves a recorded transaction SID, and deduplicates native registration by provider SID. PayPalEmail obtains the SID from authenticated signup and registers through the same native subscription API. Mollie starts from a successfully settled Hosted Checkout first payment and waits for native order execution. All three associate the provider schedule with the real source invoice. Mollie stores the frozen request, unique native order ID and returned SID on the existing attempt because a native subscription row cannot represent a possibly executed POST before the provider ID is known. The SID is saved without rewriting the already-settled native first-payment transaction. Only verified provider termination should make an order eligible for re-enrollment in a later phase. Additive module schema sync installs those three fields and the unique order index. No new table is needed.

The accepted [native characterization](SUBSCRIPTIONS_PHASE_1.md) shows that manual gateway checkout, ordinary invoice credits and staff payment paths can compete with active external subscriptions. Native issuance and reminder emails are preserved. The credit characterization uses real native renewal generation with and without the subscription marker. The creation tests separately settle an authenticated fixture provider receipt through the existing first-payment transaction path. A native subscription row does not make collection exclusive, and stale autonomous charge amounts remain possible. The next phase must verify issuance and receipt amounts and use native renewal generation and financial settlement. Provider cancellation, method-specific notice validation, and disposable real Test subscription testing remain release gates. Browser behavior and real provider creation were not tested in this phase.

## Verification

Run from the DDEV FOSSBilling root with the module symlinks installed. The MariaDB command uses the dedicated disposable fixture database.

```bash
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Unit --compact
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Unit/SubscriptionCreationTest.php src/modules/Molliepayments/tests/Unit/NativeSubscriptionContractTest.php --compact
ddev exec env MOLLIEPAYMENTS_MYSQL_URL=mysql://root:root@db:3306/molliepayments_test ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Molliepayments/tests/Integration --compact
ddev exec ./src/vendor/bin/pest --test-directory=../tests --configuration=phpunit.xml.dist src/modules/Invoice/tests/Unit/ServiceSubscriptionTest.php tests/Unit/Payment/Adapter/StripeTest.php tests/Unit/Payment/Adapter/PayPalEmailTest.php --compact
ddev exec ./src/vendor/bin/php-cs-fixer fix --config=.local/MolliePayments/.php-cs-fixer.php --dry-run --diff --sequential
```

From MolliePayments, run `git diff --check origin/main HEAD`.

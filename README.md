=== WooCommerce Payment Gateway App ===
Contributors: r00tsector
Tags: payment gateway, woocommerce, credit card, direct debit, unified checkout
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: dev
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0

A powerful, unified payment gateway solution for WooCommerce. Integrate multiple payment providers like Stripe, GoCardless, Mollie, PayPal, Revolut, and Wise through a single, seamless checkout experience.

== Description ==

The **WooCommerce Payment Gateway App** plugin lets you keep all provider
settings, routing and webhook handling in Payment Gateway App while showing
only a single gateway at checkout. Orders stay in sync via secure webhooks.

**Key Features**

- One clean checkout button for multiple processors
- Centralised management of providers inside Payment Gateway App
- Secure HMAC-SHA256 signed webhooks keep order statuses accurate
- API Key authentication for checkout session creation
- Debug mode with request IDs and safe gateway metadata for support
- Built for growth – add new providers without touching WordPress

== Requirements ==

- A running instance of Payment Gateway App
- WordPress 6.4 or newer with WooCommerce 9.2 or newer activated
- PHP 8.1 or newer

== Installation ==

1. Download the versioned **`woocommerce-payment-gateway-app_vX.Y.Z.zip`** asset from [GitHub Releases](https://github.com/Root-Sector-Ltd-and-Co-KG/payment-gateway-plugin-woocommerce/releases). Choose this release asset instead of GitHub's automatic **Source code** downloads.
2. In WordPress go to **Plugins → Add New → Upload Plugin**.
3. Select the ZIP, click **Install Now**, then **Activate Plugin**.

== Configuration ==

1. Go to **WooCommerce → Settings → Payments**.
2. Click **Manage** next to **Payment Gateway App**.
3. Fill in the fields:
   - **Enable/Disable** – turn the gateway on/off
   - **Title / Description** – what customers see at checkout
   - **API Domain** – Admin API hostname, for example `api.payment-gateway.app`. Omit `https://` and any path.
   - **Site ID** – from Payment Gateway App admin → Sites → Edit
   - **API Key** – create one under Payment Gateway App admin → API Keys with `checkout:create` scope
   - **Webhook Signing Secret** – the `whsec_`-prefixed secret from Payment Gateway App admin → Sites → Edit → Webhook Signing Secret
   - **Debug Log** – enable only while troubleshooting (see **Debug log security** below)
   - **Pass Billing / Shipping Address, Pass Items** – optional extra data

4. Click **Save changes**. You are ready to accept payments!

== Free products and gateway upgrades ==

When **Pass Items** is enabled, an order can include free or fully discounted products alongside paid products or paid shipping. Free products keep their names and quantities. The order total must meet the gateway minimum of 50 currency minor units, such as EUR 0.50, JPY 50 or KWD 0.050. A completely free order does not start a payment.

Upgrade the Payment Gateway server to a release supporting free checkout products before installing this plugin change. Earlier servers reject zero unit prices. The plugin gives upgrade guidance after a validation rejection and sends only one checkout request. It does not remove products, change their amounts or retry automatically. Existing paid-only orders retain their payload format. No historic orders or issued invoices are rewritten.

Amounts smaller than the currency can represent, invalid quantities and item sums that differ from the order total still stop checkout with a reason. Check the source order and server version before starting a new payment. Disabling item forwarding removes all line details from the gateway and can change tax classification, so it is not a substitute for upgrading.

== Webhook (IPN) ==

The plugin registers a webhook endpoint automatically at:

`[YOUR-SITE]/wc-api/wc_payment_gateway_app`

When a transaction status changes, Payment Gateway App sends a POST
request to this URL. Every request includes two signature headers:

- `X-Signature-Timestamp` - Unix timestamp (seconds) of when the request was signed
- `X-Signature-HMAC-SHA256` - HMAC-SHA256 hex digest of `{timestamp}.{body}` using your Webhook Signing Secret

The plugin verifies both headers before processing. If verification
fails the request is rejected and logged (when Debug Log is enabled).

IPN v2 additionally requires `X-IPN-Version: 2` and
`X-IPN-Delivery-ID`. The signed JSON body carries the same `deliveryId`,
`schemaVersion: 2`, a transaction-scoped monotonic `eventVersion`, and an
RFC 3339 `occurredAt` timestamp. The plugin rejects inconsistent v2 metadata,
stores only bounded delivery identifiers and body hashes through WooCommerce
order CRUD, acknowledges duplicate or older events without repeating their
effects, and prevents a late status from replacing a newer transaction state.
This storage path remains compatible with WooCommerce HPOS.

Existing or unversioned gateway sites remain v1; newly created sites default
to v2. Upgrade this plugin before explicitly selecting v2 for the site. The
gateway sends one selected format, with no automatic negotiation or dual-send.
Do not downgrade to a plugin that predates v2 support.

Legacy v1 remains supported through **2027-06-30**, with no date-only shutdown.
Keep the old destination URL and signing configuration available for existing
deliveries and manual retries until migration is complete. After a transaction
or signed checkout session accepts v2, v1 notifications for the same identity
are acknowledged without effects. A site rollback to v1 therefore applies to
fresh checkouts; existing v2 transactions, refunds and replays must remain v2.

Order metadata retains transaction watermarks and accepted session identities
for the order lifetime. At most 100 recent delivery records are retained per
transaction, with the latest recoverable effect protected. Removing old history
does not reset ordering or allow a stale manual replay. All persistence uses
WooCommerce CRUD, including HPOS, under the same order lock as checkout identity
updates. Never clear receiver metadata to force a replay.

The signed v2 readiness probe contains exactly `schemaVersion: 2`,
`eventType: "ipn.test"`, `deliveryId`, and `occurredAt`, with normal HMAC headers
and a matching `X-IPN-Delivery-ID`. The endpoint returns HTTP 200 JSON containing
`schemaVersion: 2`, `eventType: "ipn.test"`, and the same delivery ID before any
order lookup or payment effect. Hybrid payment/probe messages are rejected.
This is an informative test action, not version negotiation or a payment test.

=== Maintenance and v1 removal (PG-242) ===

Payments-platform owns the temporary legacy adapter. PG-242 removes it after
legacy sites, queued deliveries and manual-replay obligations are migrated;
the support date alone is not sufficient. Delete `WC_Payment_Gateway_App_IPN_V1_Processor`,
v1 branches in `WC_Payment_Gateway_App_IPN_Request::verify`, legacy identity and
dispute parsing, and v1 compatibility cases in receiver/customer-risk tests.
Keep the order lock, checkout identity protection, v2 processor metadata and
all v2 ordering, partial-effect, readiness and HPOS tests. Preserve existing
orders' durable protection across plugin upgrades.

A later supported wire version requires an explicit validated dispatch branch
and a narrow adapter that reuses order synchronization and effect protection.
Define its ordering transition explicitly and reject unknown versions. Do not
fabricate v2 envelopes for legacy traffic or add a generic version registry.

If you suspect your Webhook Signing Secret has been compromised,
regenerate it in Payment Gateway App admin -> Sites -> Edit and update
the value in the WooCommerce plugin settings.

== Disputes and chargebacks ==

Dispute webhooks may include `disputeStatus`, `chargebackStatus`, nested
`chargeback.*` fields, or a top-level string `status` such as `open`,
`under_review`, `won`, `lost`, or `accepted`. Numeric transaction statuses are
still handled as normal payment status updates when no dispute status is
present.

For active or merchant-loss dispute statuses (`open`, `under_review`, `lost`,
`accepted`), the plugin adds an order note with the gateway transaction ID,
dispute ID, request ID, and credit-note number when available, then marks the
WooCommerce order as `refunded`. Duplicate dispute webhook retries are tracked
in order meta so the admin timeline is not spammed with repeated notes.

`won` disputes are intentionally manual-only. The plugin records an order note
with the available request/dispute metadata and returns `OK`, but it does not
automatically complete, reopen, refund, or otherwise mutate the order. Process
won chargebacks manually in WooCommerce after reviewing the gateway evidence.

Checkout requests blocked by an unresolved dispute show a customer-safe error
message and include the gateway request ID when the API provides one. Use that
request ID to correlate the customer report with Payment Gateway App logs.

== Customer risk holds ==

Customer risk holds configured in Payment Gateway App are enforced when the
plugin creates a checkout session. A final block
(`CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD`) stops checkout and asks the customer to
contact support. A restricted hold
(`CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD`) stops the current attempt and asks the
customer to choose an allowed bank-transfer method. Existing successful
checkout responses continue to redirect to the hosted payment page.

Customer notices use fixed, translated text and may include only a sanitized
gateway request ID. Even with Debug Log enabled, the plugin records only
bounded diagnostic fields such as the error code, request ID, hold ID/action,
and allowed provider identifiers. It never logs the raw API response, customer
data, API credentials, or backend error message. With Debug Log disabled, these
failures do not create log entries.

== Debug log security ==

When **Debug Log** is enabled, failed checkout requests and webhook
verification issues may be written to WooCommerce logs
(**WooCommerce → Status → Logs**, source `woocommerce-payment-gateway-app`).
Those entries include safe gateway metadata such as gateway code, request ID,
transaction ID, external reference, dispute status, and customer-risk-hold
fields instead of full checkout request bodies or raw gateway response bodies.
Keep debug mode **disabled on production stores** unless you are actively
diagnosing an issue, and restrict log access to trusted administrators.

Checkout requests blocked by an unresolved dispute use
`CHECKOUT_BLOCKED_BY_DISPUTE` and show a customer-safe support message with the
gateway request ID when available. Final merchant-loss customer risk holds use
`CHECKOUT_BLOCKED_BY_CUSTOMER_HOLD`; when safe methods are allowed,
`CHECKOUT_RESTRICTED_BY_CUSTOMER_HOLD` asks the customer to choose an available
bank-transfer option such as wire or Wise.

== Development ==

The WordPress test environment uses scoped npm overrides for patched versions of `rimraf`, `express`, and `ws`. The plugin ZIP excludes these packages. Remove each override when its upstream dependency accepts a patched version and the lockfile passes `npm audit`.

== Upgrade Notice ==

= 1.2.4 =

Upgrade the Payment Gateway server before using free items. Gateway 6.1.0 and earlier reject zero unit prices.

= 1.2.2 =

Fixes amounts for currencies without two decimals (for example JPY and KWD), which earlier versions sent multiplied by 100. Update before accepting payments in those currencies. With item passing enabled, orders whose items cannot represent the total exactly now stop at checkout instead of being adjusted silently.

= 1.2.0 =

Adds the IPN v2 receiver required for durable 48-hour delivery retries. Install
this plugin version before opting a WooCommerce site into IPN v2. Existing v1
sites continue working during the bounded migration window; no automatic
downgrade from v2 is supported.

== Changelog ==

= 1.2.4 =

- Upgrade the Payment Gateway server before using free items. Gateway 6.1.0 and earlier reject zero unit prices.
- With **Pass Items** enabled, a paid order can include free or fully discounted products. Their descriptions and quantities are preserved, including orders where only shipping is payable.
- Checkout explains invalid amounts and quantities, including totals below 50 minor units. A rejected checkout is never automatically retried without its items.
- Tested with WooCommerce 11.4.1 and High-Performance Order Storage (HPOS).

= 1.2.3 =

- CI: Update the pinned GitHub Actions used to validate and publish releases.
- Maintenance: Refresh HPOS validation to WordPress 7.2, WooCommerce 11.3.2, PHP 8.6, Node.js 26, and the current WordPress environment tooling.
- Maintenance: Build release ZIPs from an explicit list of production files, keeping development and HPOS test tooling, configuration, and generated release notes out of the installed plugin.
- Docs: Clarify how to download and install the versioned GitHub release asset.

= 1.2.2 =

- Fix: Send order amounts in the exact minor units of their currency, for example no decimals for JPY and three for KWD, instead of multiplying every amount by 100.
- Fix: Charge in the currency saved on the order instead of the store's current default currency.
- Fix: Keep independently rounded line items and fractional adjustments reconciled with the order total, so valid orders are no longer rejected by the gateway.
- Compatibility: Preserve the exact value of amounts stored as legacy decimal numbers.
- Safety: When order items are passed to the gateway, checkout now stops with a clear message instead of silently adjusting the last item if the items cannot represent the order total exactly, for example a zero-priced line, a fractional quantity, or items that do not add up to the total.

= 1.2.1 =

- Fix: Show an actionable billing phone notice before checkout when address forwarding is enabled: use + and the country code followed by digits, without spaces or brackets.
- Compatibility: Allow an empty optional billing phone and leave checkout unchanged when billing address forwarding is disabled.
- Safety: Let customers correct the phone number at checkout without silently rewriting it or sending an invalid phone to the gateway.

= 1.2.0 =

- Enhancement: Add signed IPN v2 contract validation and stable delivery identity checks.
- Reliability: Durably acknowledge duplicate and out-of-order transaction events without repeating WooCommerce effects.
- Compatibility: Persist receiver state through WooCommerce order CRUD for HPOS and legacy order storage.
- Migration: Retain v1 handling for the announced migration window and document the required v2 opt-in order.

= 1.1.1 =

- Fix: Keep the release archive filename, packaged PHP version, and packaged README stable tag synchronized with the release tag.
- CI: Reject non-`x.y.z` release tags and releases without a matching changelog entry.
- Docs: Populate the GitHub release description from the matching changelog section.

= 1.1.0 =

- Enhancement: Enforce customer risk hold checkout blocks and safe provider restrictions with customer-safe notices.
- Enhancement: Display checkout API request IDs in customer-facing failure messages when available.
- Enhancement: Accept dispute-only webhooks with supported dispute status fields, including nested chargeback status and top-level string `status`.
- Enhancement: Add traceable dispute order notes and idempotent duplicate-note handling for webhook retries.
- Enhancement: Treat `won` disputes as manual-only trace events while marking non-won disputes as refunded.
- Security: Sanitize debug logging to avoid full checkout request bodies, raw webhook payloads, and full gateway response bodies.
- Docs: Document request ID, dispute, credit-note, and manual won-dispute behavior.

= 1.0.6 =

- Fix: Align checkout line-item types with the gateway API by using `goods` and `digital_service` identifiers.

= 1.0.5 =

- Enhancement: Prefer API `message` values for checkout failures while retaining the legacy `error` fallback.
- Enhancement: Update the default payment description to reference wire transfer options.
- Docs: Update WordPress compatibility and debug-log security guidance.

= 1.0.4 =

- Enhancement: Display and log customer-risk-hold checkout blocks and safe bank-transfer restrictions with request IDs.
- Security: Replaced Site Secret Key with dedicated Webhook Signing Secret (`whsec_` prefix) for IPN verification.
- Security: Added separate API Key field for checkout session authentication.
- Enhancement: Improved webhook verification with HMAC-SHA256 + timestamp replay protection.
- Docs: Updated README with Webhook/IPN section and new configuration fields.

= 1.0.3 =

- Docs: Updated README.

= 1.0.2 =

- Fix: Correctly determine if a product is physical or virtual to prevent item type validation errors.
- Enhancement: Improved descriptions for plugin settings for better clarity.
- Enhancement: Updated README with detailed installation and configuration instructions.

= 1.0.1 =

- Fix: Get order total from WooCommerce order object and convert to cents

= 1.0.0 =

- Released: Initial version of the software.

## Shared PHP verification

Checkout arithmetic and safe API error parsing are maintained here. The aMember plugin
vendors the marked shared method sections inline so its installation remains a single
PHP file. Platform adapters preserve existing field names, translations, JSON limits
and accepted legacy aliases. The release archives contain only the existing runtime
files. Composer dependencies are development tools.

To update aMember from a reviewed checkout of this repository, run

```sh
node scripts/shared-php.mjs sync /path/to/amember/payment-gateway-app.php
node scripts/shared-php.mjs check /path/to/amember/payment-gateway-app.php
```

The aMember CI checkout is pinned to the reviewed WooCommerce commit and rejects any
difference in the shared sections. Each plugin runs the same black-box currency and
error contract against its real PHP classes. The currency fixture is copied from
`payment-gateway/packages/lib-common/money/testdata/minor-units.json` at
`32ef4689a0c9c534b90e52f2bc44b2e971e2e21d`.

Pull requests check PHP 8.1 through 8.6 for this plugin. Every version runs PHP lint,
standalone payment and packaging tests, PHPCS and PHPStan on the complete production
PHP files. WordPress output escaping and prepared SQL rules apply to WooCommerce.
PHPStan uses locked WordPress and WooCommerce type declarations. To discover the
class declared in the WordPress initialization callback, it reads a temporary copy
of that exact class declaration and also analyses the original file. The temporary
copy is never executed or packaged.

The minimum supported PHP version remains 8.1. Compatibility testing of older PHP
versions does not extend their upstream security support. Deployments should use a
maintained PHP version. PHP and Composer images are pinned in `dev/php` and
`dev/composer`; development dependencies are locked in `dev/composer.lock`.
Dependabot monitors those Dockerfiles, Composer dependencies, npm and GitHub Actions.

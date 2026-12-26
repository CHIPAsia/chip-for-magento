# Changelog

All notable changes to the CHIP for Magento module are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.1] - 2026-12-26

### Security
- Bind paid callbacks to the stored CHIP purchase id, CHIP/CHIP Vault payment method, and paid amount/currency; reject mismatches.
- Reload the order inside the payment lock before applying state transitions so concurrent callbacks cannot apply stale state.
- Redact API logs recursively (including escaped quotes, `recurring_token`, client PII, `cc`, `bcc`, `legal_name`).
- Cache the CHIP public key for 300 seconds and never cache failed or empty responses.
- Pin CI workflow actions to full commit SHAs and use read-only permissions.

### Fixed
- Reject saved-card charges when the order has no payment object, and avoid storing a recurring token for a paid callback that fails the amount/currency check.

## [1.1.0] - 2026-08-24

### Added
- Magento Vault tokenization (saved cards): store CHIP recurring tokens as
  Vault `PaymentToken`s, one-click checkout via **Stored Cards (CHIP)**.
- `Chip::chargeWithToken()` for renewal / saved-card charging
  (`POST /purchases/{id}/charge/`).
- `Api::chargePayment()` and `Api::deleteRecurringToken()`.
- `enable_tokenization` admin config (drives `force_recurring`).

### Fixed
- CHIP payment method not rendering at checkout (renderer registration via
  `rendererList.push()`, correct template path, missing Place Order button).
- `getModuleVersion()` no longer triggers Composer (crashed when the web
  process could not read `~/.composer/config.json`).
- Handle `error` / `rejected` / `canceled` terminal statuses in `OrderUpdater`
  (CHIP returns `error` for failed test payments, not `failed`).

### Security
- Redact `cardholder_name` and `masked_pan` (PII) from API error/debug logs.

## [1.0.0] - 2026-08-19

### Added
- Initial release: CHIP payment gateway for Magento 2.0 - 2.4.
- Redirect-based checkout, webhook callback with `X-Signature` verification,
  online refunds, pending-order reconciliation cron.

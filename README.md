# PayTR Payment Module v1.0

**Developer:** 7byte.dev
**Release:** 1.0.0
**WHMCS module IDs:** `sevenbytepaytr` (gateway), `sevenbytepaytr_admin` (admin addon)
**Supported invoice currencies:** TRY, USD, EUR, GBP (TRY maps to PayTR `TL`; no conversion â your PayTR account must be enabled for the currency; instalments are TRY-only)

> Release candidate. Do not enable live charging until the sandbox checklist is complete. This workspace has no PayTR merchant credentials and ran no live transaction.

## Screenshots

Admin addon (WHMCS → Addons → PayTR Payment Module). Sample data; test environment.

| Dashboard | Gateway Settings | Transaction detail |
|---|---|---|
| ![Dashboard](docs/screenshots/01-dashboard.png) | ![Gateway Settings](docs/screenshots/02-gateway-settings.png) | ![Transaction detail](docs/screenshots/03-transaction-detail.png) |

## Integration flow

The gateway uses PayTR's **hosted iFrame** flow:

1. `checkout.php` builds the `paytr_token` (HMAC-SHA256 over the documented field order + `merchant_salt`, keyed with `merchant_key`, base64), POSTs to `https://www.paytr.com/odeme/api/get-token`, and renders the returned token inside `https://www.paytr.com/odeme/guzel-iframe/<token>` (card data stays on PayTR).
2. The customer pays on PayTR's page. The browser is only redirected back to the invoice â it does **not** settle the order.
3. PayTR sends a **server-to-server notification** (POST) to the module's callback URL. The module verifies the notification hash `base64(HMAC-SHA256(merchant_oid + merchant_salt + status + total_amount, merchant_key))`, credits the invoice idempotently with the amount this module initiated (stored `expected_amount`), and returns the literal **`OK`**. `total_amount` (what PayTR actually collected, incl. any instalment surcharge) is stored separately for reconciliation.

Amounts to PayTR are integer **kuruÅ** (minor units). `merchant_oid` is unique per attempt and is the settlement key (duplicate notifications are acknowledged once).

## Credentials

From your PayTR merchant panel (MaÄaza Paneli â Destek & Kurulum â Entegrasyon Bilgileri): **merchant_id**, **merchant_key**, **merchant_salt**. `merchant_id` is stored as-is; `merchant_key` and `merchant_salt` are stored AES-256-GCM encrypted with a key derived from WHMCS `$cc_encryption_hash`.

## Install

1. Back up the WHMCS database and files.
2. Extract into the WHMCS root, preserving the `modules/` directories.
3. **Configuration â System Settings â Payment Gateways** â activate **Pay with PayTR**.
4. **Configuration â System Settings â Addon Modules** â activate **PayTR Payment Module v1.0**; restrict access to trusted admin roles.
5. In the addon, enter **merchant_id / merchant_key / merchant_salt**, choose instalment options, and save. Test mode is on by default.
6. In your **PayTR merchant panel**, set the **Notification URL (Bildirim URL)** to the callback URL the addon shows:
   `https://<your-whmcs>/modules/gateways/sevenbytepaytr/callback.php`
   The notification URL must be publicly reachable over HTTPS, must not require login, and must not use sessions.
7. Run a sandbox invoice end-to-end before enabling live charging.

Activation creates versioned `mod_sevenbytepaytr_*` tables. Deactivation/upgrade preserve payment records.

## Environments & live activation

Test mode is enabled by default and live charging is off. Live is enabled only when an authorized credential manager explicitly checks **I explicitly enable LIVE charging** and saves (this sets PayTR `test_mode=0`). Verify your credentials, enabled currencies, and that the notification URL is reachable before enabling live.

## Refunds

The gateway implements WHMCS's native refund callback and calls PayTR's **iade** API (`https://www.paytr.com/odeme/iade`) with `base64(HMAC-SHA256(merchant_id + merchant_oid + return_amount + merchant_salt, merchant_key))`. Partial refunds are supported; a provider instalment surcharge is mapped proportionally so it never becomes WHMCS invoice credit. Use the normal WHMCS invoice transaction refund action; addon-initiated reversals are disabled.

## Tests

`php tests/run.php` runs offline checks (money normalisation, encrypted-credential integrity + tamper detection, the get-token token hash, notification hash accept/reject, iframe URL, currency mapping). They are unit checks, not live sandbox payments. Sandbox acceptance needs official PayTR test credentials and a licensed WHMCS staging install; never use live credentials for acceptance.

## Not implemented / notes

- EFT/Havale notifications are accepted (`payment_type=eft`) but the module is built for card flow.
- No automated reconciliation worker; resolve `reconciliation_required` rows against the PayTR panel and the WHMCS ledger.
- PayTR enforces 3-D Secure / fraud rules on its hosted page; this module does not re-implement them.

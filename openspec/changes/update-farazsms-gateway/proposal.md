# Update FarazSMS Gateway to the Official IranPayamak Web Service

## Why

Faraz SMS (فراز اس‌ام‌اس، زرین ارتباطات آسیا، farazsms.com) informed the maintainer in writing (12 and 20 December 2026) that the `FarazSMS` section of this library connects to `ippanel.com`, a platform with which Faraz SMS has no cooperation. The vendor's official web service is `https://api.iranpayamak.com`.

Today `src/FarazSMS.php` is an ippanel client: it posts form fields to `https://ippanel.com/services.jspd` and `https://ippanel.com/patterns/pattern`, authenticates with a panel username and password, and carries a large ippanel-specific result-code table. Anyone who buys Faraz SMS service, obtains an API key from the panel, and instantiates `FarazSMS` with it gets authentication failures against a third-party host. The library misrepresents the vendor's service and exposes users to an unofficial integration path.

The maintainer has committed to the vendor that the driver will be **updated**, not removed. This change replaces the `FarazSMS` implementation with a client for the official REST/JSON web service and preserves the existing ippanel implementation under a clearly labelled, deprecated legacy class so that current ippanel users are not cut off without notice.

## What Changes

- **Rewrite `src/FarazSMS.php`** as a REST/JSON client for `https://api.iranpayamak.com`:
  - Authentication moves from form fields `uname`/`pass` to the `Api-Key` request header (key from the panel: «خدمات و وب‌سرویس» → «لیست کلیدهای دسترسی»).
  - The sender line becomes `line_number` (digits only), configured once in the constructor.
  - A dedicated cURL transport is added inside the class (HTTPS only, TLS verification always on, redirects disabled, bounded connect/total timeouts, non-2xx bodies captured and parsed). `AbstractGateway::executeRequest()` is **not** reused for these calls because it discards non-2xx bodies and follows redirects; `AbstractGateway` itself is not modified.
  - `sendSMS` / `sendOneSMSToMultiNumber` → `POST /ws/v1/sms/simple` (with `recipients`; `/ws/v1/sms/peer-to-peer` documented as a switchable fallback behind one constant, verified by the documentation gate).
  - `sendSMSByPattern` → `POST /ws/v1/sms/pattern` (single `recipient`, `attributes` object, pattern code as string).
  - `sendMultiSMSToMultiNumber` → `POST /ws/v1/sms/peer-to-peer` (one peer per `number => message` entry, up to 1000 peers per call).
  - `getCredit` → `GET /ws/v1/account/balance` (returns integer Toman amount).
  - `receiveSMS` → `GET /ws/v1/inbox` (paged; default page 1, limit 10).
  - `getSMSStatus` → `GET /ws/v1/send_request/{id}/items` aggregated into `pending|sent|delivered|failed|unknown`.
  - `addContact` → `POST /ws/v1/phone_book_data` (previously not implemented).
  - **Two public helper methods beyond the `Gateway` interface (owner request, Q9):** `getLines(?string $search = null, ?bool $isDedicated = null)` → `GET /ws/v1/lines/accessible`, and `calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null)` → `POST /ws/v1/sms/calculate-cost`. Both return the vendor `data` verbatim in `resultData` because the vendor publishes no success schema for them.
  - Every write call carries an `Idempotency-Key` (UUID v4 generated per logical call, optional caller override, validated against `^[A-Za-z0-9._:-]{8,128}$`). No automatic retries are performed.
  - Responses are normalised to the library envelope `['status' => bool, 'resultCode' => int, 'resultData' => mixed]`, with Persian error messages mapped from HTTP status, `data.reason` (when present) and `message`; provider `warnings` (when present on a send response) are passed through as an optional extra `warnings` key.
- **Move the current ippanel implementation verbatim to `src/IppanelSMS.php`** (class `IppanelSMS`), documented as an unofficial legacy adapter for ippanel.com, `@deprecated`, to be removed in the next major after 3.0. This is the recommended option and the one the owner chose on 2026-12-20 (Q1); the alternatives in design.md, Decision 1 are kept for history.
- **Docs and config**: update `.env.example` FarazSMS variables (`FARAZSMS_API_KEY`, `FARAZSMS_LINE`), `README.md` (feature matrix, basic usage, credit, pattern, FarazSMS section, provider switching, architecture diagram, error-code list, testing notes, new legacy/migration section), `test.php` example config, and `composer.json` keywords (`iranpayamak`).
- **Tests**: new offline PHPUnit suite `tests/FarazSMSTest.php` (no network, no credentials, uses the protected transport seam) and an opt-in live suite `tests/FarazSMSLiveTest.php` (skipped unless explicitly enabled with credentials). Existing `tests/MelipayamakTest.php` is left untouched.

## Capabilities

### New Capabilities

- `farazsms-gateway`: official Faraz SMS (IranPayamak) web service driver — endpoint mapping, `Api-Key` authentication, HTTPS transport policy, idempotency, response/error normalisation, legacy ippanel coexistence, documentation and verification gates. No base spec exists under `openspec/specs/`, so the delta is written as `ADDED Requirements` and becomes the first `farazsms-gateway` spec.

### Modified Capabilities

- None. `Gateway`, `AbstractGateway`, `SMS` facade, and the other six gateways (`Elanak`, `FaraPayamak`, `MedianaSMS`, `Melipayamak`, `Payamito`, `SMSir`) are unchanged.

## Impact

- **Public API (breaking for `FarazSMS` users):** `new FarazSMS($apiKey, $lineNumber)` replaces `new FarazSMS($username, $password, $from, $url)`. `sendSMS`, `sendSMSByPattern`, `getCredit` keep working with the same call shapes but now require official credentials. Requires semantic version **3.0.0** (repo was already tagged up to `v2.8` when the release ran; the plan was drafted against `v1.0` and originally said 2.0.0 — see design.md §"Release-day revision").
- **Existing ippanel users:** continue on `IppanelSMS` with the old constructor `(username, password, from, url)` and old behaviour, with a deprecation notice in docs and docblocks; migration guide in README.
- **Files touched (implementation phase):** `src/FarazSMS.php` (rewrite), `src/IppanelSMS.php` (new, copied from old code), `tests/FarazSMSTest.php` (new), `tests/FarazSMSLiveTest.php` (new, opt-in), `README.md`, `.env.example`, `test.php`, `composer.json`. No dependency changes; no changes to `AbstractGateway.php`, `Gateway.php`, `SMS.php`, other gateways, or `tests/MelipayamakTest.php`.
- **Security:** API key is a bearer-like secret; it is only sent in the `Api-Key` header over verified HTTPS, never placed in URLs, logs, error messages or returned arrays; constructor parameter is marked `#[SensitiveParameter]` and masked in `__debugInfo()`.
- **Not verifiable here:** live vendor responses (no API key or test account available). The plan is credential-independent; live contract tests are optional and clearly separated.
- **Out of scope (non-goals):** changes to other gateways; `MedianaSMS` (also points at `ippanel.com` but is a different provider — owner answered Q8 on 2026-12-20: no action needed); further endpoints beyond the `Gateway` interface and the two helpers above (bulk campaign, file sends, voice OTP, peer-to-peer/voice cost calculation, pattern CRUD, phonebook listing); automatic retries; webhooks; any direct contact with the vendor by the bot (the test-account request email is previewed by MausBot for the owner and sent only after the owner's explicit approval).
- **Planning phase:** no production files were edited, committed or pushed while planning; only files under `openspec/changes/update-farazsms-gateway/` were added. For the implementation phase the owner authorized the bot (2026-12-20) to commit, open/merge the PR and push via `gh` after all gates pass, and to include a Code Commenter pass (gate G8); see design.md §13.

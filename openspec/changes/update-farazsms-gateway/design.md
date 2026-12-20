## Context

`src/FarazSMS.php` (334 lines, `jamal13647850\smsapi\FarazSMS`) is an ippanel.com client: `executePostRequest()` posts form fields (`uname`, `pass`, `op`, `from`, `to`, `msg`) to `https://ippanel.com/services.jspd`, and pattern sends hit `https://ippanel.com/patterns/pattern` with query-string credentials. It has a Persian error table keyed by ippanel result codes, `sendMultiSMSToMultiNumber(array $msNum)` accepting `[number => message]` and looping per number, and `receiveSMS()` / `getSMSStatus()` / `addContact()` returning not-supported / `'unknown'` / not-implemented.

Faraz SMS (زرین ارتباطات آسیا، farazsms.com) told the maintainer in writing (12 & 20 Dec 2026) that this driver connects to ippanel, with which they have no cooperation. Their official web service is a REST/JSON API at `https://api.iranpayamak.com`, authenticated by an `Api-Key` header, documented at `https://panel.iranpayamak.com/web-service/docs` with an embedded OpenAPI 3.1.0 document (see `references/api-contract-2026-12-20.md`). The maintainer has committed to updating the driver.

Library conventions that constrain the design:

- `Gateway` (`src/Gateway.php`) fixes eight methods: `sendSMS(string|array $to, string $message): array`, `sendSMSByPattern(string $to, string $message, int|string $bodyId, array $parameters): array`, `sendOneSMSToMultiNumber(array $to, string $message): array`, `sendMultiSMSToMultiNumber(array $msNum): array`, `receiveSMS(): array`, `getSMSStatus($messageId): string`, `getCredit(): int`, `addContact(array $contactInfo): array`.
- Standard response shape is `['status' => bool, 'resultCode' => int, 'resultData' => mixed]`; `resultData` carries a message id, an error message string, or data.
- `AbstractGateway::executeRequest()` merges cURL defaults (`RETURNTRANSFER`, `TIMEOUT=30`, `CONNECTTIMEOUT=10`, `SSL_VERIFYPEER=true`, `SSL_VERIFYHOST=2`, `FOLLOWLOCATION=true`, `MAXREDIRS=10`, `ENCODING=''`) and returns early on non-2xx with `resultCode = HTTP code`, `resultData = "HTTP Error: {code}"` — **the provider's error body is discarded**. It also follows redirects, which would replay `Api-Key` to another host.
- Sibling `src/Melipayamak.php` shows the house style: endpoint constants, Persian error map, JSON decode guarded by `JsonException`, `-5` empty body / `-3` JSON / `-4` invalid structure, optional URL override in the constructor.
- Gateways live in a Packagist library with tags `v0.1 … v2.8` as of release day (the plan was drafted when the local clone showed only up to `v1.0`); consumers include WordPress plugins. A behaviour change in `FarazSMS` is a breaking change.

No vendor API key or test account is available to the planner or implementer. Live verification must therefore be optional.

## Goals / Non-Goals

**Goals**

- `FarazSMS` talks only to the official Faraz SMS web service (`https://api.iranpayamak.com`) using documented endpoints, fields and the `Api-Key` header.
- All eight `Gateway` methods have a defined, testable behaviour on the official API; method signatures stay compatible with the `Gateway` interface and the `SMS` facade.
- Existing ippanel users keep a working, clearly labelled path (recommended: deprecated `IppanelSMS`), with a migration guide.
- Security defaults are strict and not switchable off from user input: TLS verification on, HTTPS only, no redirects, bounded timeouts, no secret leakage in URLs/logs/exceptions/returned arrays.
- The whole behaviour is verifiable offline with PHPUnit and no credentials.
- Documentation, `.env.example`, `composer.json` and the constructor/error semantics documented in `README.md` are consistent with the new driver. `test.php` is a local, gitignored developer script (`.gitignore:2`; absent from `HEAD`): the working copy is updated for manual testing but it is **not** part of the release commit, so `README.md` is the authoritative description of usage.

**Non-Goals**

- No changes to `Gateway`, `AbstractGateway`, `SMS`, or the other six gateways (`Elanak`, `FaraPayamak`, `MedianaSMS`, `Melipayamak`, `Payamito`, `SMSir`).
- No support for endpoints outside the `Gateway` interface — bulk campaigns, file sends, `sms/bank`, `sms/keywords`, voice OTP, pattern CRUD, phonebook listing/import, auth/register, tickets, orders — except the two read-only helpers added in §12 on owner request (`getLines()` for accessible lines, `calculateCost()` for cost estimates). The remaining endpoints are listed in the contract reference for a possible later change.
- No automatic retries, no webhook/callback handling, no local persistence or caching.
- No dependency additions or upgrades; no `composer update`.
- No vendor contact from the planner/implementer; no real credentials in files, tests or fixtures.
- `MedianaSMS` (also an ippanel.com client, but a different provider) is out of scope; flagged as Open Question Q8.

## Decisions

### 1. Class naming and backward compatibility (owner decision; recommended Option A)

| Option | Release | `FarazSMS` | Old ippanel code | Assessment |
|---|---|---|---|---|
| **A (recommended)** | **2.0.0** | Official IranPayamak driver | Moved verbatim to `src/IppanelSMS.php`, class `IppanelSMS`, `@deprecated`, removed in 3.0 | Stops the misrepresentation the vendor complained about at the next release; ippanel users get a documented bridge class for one major; README migration table; honest semver |
| B | 1.1.0, then 2.0.0 | Untouched (still ippanel) | Add new class `IranPayamak` for official API; deprecate `FarazSMS` in docs only | Non-breaking, but until 2.0 the class named `FarazSMS` still calls ippanel and the vendor's complaint is only partly addressed; two releases needed |
| C | 2.0.0 | Official IranPayamak driver | Deleted | Cleanest history, but cuts existing ippanel users with no bridge and makes rollback for them harder |

**Decision:** implement Option A. `IppanelSMS` receives the old file content with only the class name, the docblock and the deprecation annotations changed — no refactoring, no bug fixes, so its behaviour is provably identical. No runtime `trigger_error(E_USER_DEPRECATED)` (it can break consumers whose error handler converts notices to exceptions); `@deprecated` docblock + README notice is the signal. `composer.json` gains no `replace`/alias.

**Rationale:** the class name `FarazSMS` must mean the official Faraz SMS service to users; the old code must not disappear silently for people whose only fault was using a popular panel. Semver major is required either way because `FarazSMS` changes behaviour and constructor. Option A is the only one that fixes the vendor-facing problem now while keeping a compatibility path.

### 2. Constructor and configuration

```php
public function __construct(
    #[SensitiveParameter] string $apiKey,
    string $lineNumber,
    string $baseUrl = self::DEFAULT_BASE_URL,        // https://api.iranpayamak.com
    string $numberFormat = self::NUMBER_FORMAT_ENGLISH, // 'english' | 'persian'
    int $timeoutSeconds = self::DEFAULT_TIMEOUT,     // 30; connect timeout = min(10, timeoutSeconds)
)
```

- One credential only: the `Api-Key`. A phantom `$username` parameter (as Melipayamak keeps for historical reasons) would mislead users; the new `FarazSMS` has no username. `$lineNumber` replaces `$from` and is required because every send endpoint requires `line_number`.
- `$baseUrl` exists for proxies and local test doubles. It must be `https://…` without userinfo/query/fragment; `http://` is accepted **only** for loopback hosts (`localhost`, `127.0.0.1`, `[::1]`). Trailing slash stripped. Invalid → `InvalidArgumentException` with a message that never contains the key value.
- Validation in the constructor: `$apiKey` non-empty after trim and composed of printable non-whitespace ASCII (`/^[\x21-\x7E]+$/`) — prevents header injection via CR/LF and stray whitespace; `$lineNumber` matches `/^[0-9]+$/`; `$numberFormat` in `['english','persian']`; `$timeoutSeconds` in 1..120. Violations throw `InvalidArgumentException` (programming/configuration error, mirroring constructor type errors).
- Secret handling: `private string $apiKey` with `#[SensitiveParameter]` on the constructor parameter (stack traces redact it) and `__debugInfo()` returning the property as `'***'`. No getter. Never serialized into results. `__serialize()` and `__unserialize()` throw `\LogicException` (message never contains the key), so `serialize()` cannot export the key. `__debugInfo()` is honoured only by `var_dump()`/`print_r()`; PHP's `var_export()` and an `(array)` cast still reveal private properties, so the docblocks, `README.md` and `SECURITY.md` state that an instance must never be `var_export()`-ed, cast or persisted.
- `numberFormat` default `english`: the API replaces digits in the final message with the selected format; the docs' own examples use `english` and OTP codes are ASCII digits. Callers who send Persian-digit content can pass `'persian'`. Recorded as Q6.
- Config is passed by constructor only: nothing in `src/` reads environment variables (matching all sibling gateways). `README.md` shows wiring `FARAZSMS_API_KEY` / `FARAZSMS_LINE` from `$_ENV` into the constructor, and passing `FARAZSMS_BASE_URL` yourself as the third argument if set (the library and the optional live suite never read `FARAZSMS_BASE_URL`; `.env.example` marks it as a convention only). Only the opt-in live suite (`tests/FarazSMSLiveTest.php`, never loaded unless `FARAZSMS_LIVE=1` is in the process environment) reads `FARAZSMS_API_KEY`, `FARAZSMS_LINE`, `TEST_RECIPIENT_1` and the two optional `FARAZSMS_LIVE_*` variables.

**Rationale:** simplest honest signature; optional trailing parameters beyond the interface are permitted in PHP, and the constructor is not part of `Gateway`. Chosen over `(username, password=ApiKey, from, url)` parity because there is no username in the official API.

### 3. Authentication and headers

- Every request sends `Api-Key: {apiKey}`, `Accept: application/json`, and for POST also `Content-Type: application/json`. Header names exactly `Api-Key` (case-sensitive per vendor).
- The key is never put in a URL, query string, body, log line, exception message, `resultData`, or README example.
- `Idempotency-Key` is added only to the three write endpoints used by this driver (`/ws/v1/sms/simple`, `/ws/v1/sms/pattern`, `/ws/v1/sms/peer-to-peer`), matching the endpoints where the vendor documents it. Not sent on GETs or `/ws/v1/phone_book_data`.
- Header injection is blocked by constructor validation of `$apiKey` (no CR/LF/whitespace), `line_number` (digits only), numeric path ids (cast from validated `^[1-9][0-9]*$`), and the `Idempotency-Key` regex.

### 4. Transport: dedicated cURL inside `FarazSMS`, `AbstractGateway` untouched

New `protected function httpRequest(string $method, string $url, array $headers, ?string $body): array` returning `['errno' => int, 'error' => string, 'httpCode' => int, 'body' => string]`, and `protected function buildCurlOptions(string $method, string $url, array $headers, ?string $body): array` used by it. Reusing `AbstractGateway::executeRequest()` is rejected because it discards non-2xx bodies (losing 401/422 `reason` and field errors), follows redirects (leaking the key cross-host), and is shared by six other gateways (any change there widens the regression surface).

cURL options (set explicitly; no user input can relax them):

| Option | Value | Why |
|---|---|---|
| `CURLOPT_RETURNTRANSFER` | `true` | capture body |
| `CURLOPT_HEADER` | `false` | body only; headers not logged |
| `CURLOPT_FOLLOWLOCATION` | `false` | never replay `Api-Key` to another host; 3xx becomes an error |
| `CURLOPT_SSL_VERIFYPEER` / `CURLOPT_SSL_VERIFYHOST` | `true` / `2` | TLS always verified; no insecure switch exposed |
| `CURLOPT_PROTOCOLS` | `CURLPROTO_HTTPS` (loopback http base: `CURLPROTO_HTTP \| CURLPROTO_HTTPS`) | block protocol downgrade |
| `CURLOPT_CONNECTTIMEOUT` | `min(10, timeoutSeconds)` | bounded connect |
| `CURLOPT_TIMEOUT` | `timeoutSeconds` (default 30, max 120) | bounded total |
| `CURLOPT_ENCODING` | `''` | accept gzip/deflate |
| `CURLOPT_HTTPHEADER` | built header list | auth + content negotiation |
| `CURLOPT_POSTFIELDS` | JSON body for POST only | — |
| `CURLOPT_USERAGENT` | `sms-api-farazsms/{constant}` | identification; no secrets |

- Fresh handle per call via `curl_init()`; no `curl_close()` call (deprecated in PHP 8.5; the `CurlHandle` is freed on scope exit). `curl_init()` failure or `curl_errno != 0` → `resultCode -2`.
- Method: GET with query built by `http_build_query($query, '', '&', PHP_QUERY_RFC3986)` appended to the path; POST with `json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)`. Encoding failure (e.g. invalid UTF-8 text) → `-1` with a Persian message, no request sent.
- The request body and headers are never written to output, logs or exceptions.

### 5. Endpoint mapping (Gateway method → official endpoint)

| Gateway method | Official call | Request essentials | Success `resultData` |
|---|---|---|---|
| `sendSMS($to, $message, ?$idempotencyKey = null)` | `POST /ws/v1/sms/simple` (constant-selected; peer-to-peer fallback) | `text`, `recipients[]`, `line_number`, `number_format` | `int` send request id (`data.id`) |
| `sendOneSMSToMultiNumber($to, $message, ?$idempotencyKey = null)` | delegates to `sendSMS` | same | `int` id |
| `sendSMSByPattern($to, $message, $bodyId, $parameters, ?$idempotencyKey = null)` | `POST /ws/v1/sms/pattern` | `code` (string `$bodyId`), `recipient` (single), `attributes` (object, omitted if empty), `line_number`, `number_format` | `int` id |
| `sendMultiSMSToMultiNumber($msNum, ?$idempotencyKey = null)` | `POST /ws/v1/sms/peer-to-peer` | `peers: [{text, recipients:[number]}]` per entry, `line_number`, `number_format` | `array` per-peer entries (see §7) |
| `getCredit()` | `GET /ws/v1/account/balance` | — | returns `int` Toman (`balanceAmount`), `0` on failure |
| `receiveSMS(int $page = 1, int $limit = 10)` | `GET /ws/v1/inbox?page&limit` | paging | `data` paged object verbatim |
| `getSMSStatus($messageId)` | `GET /ws/v1/send_request/{id}/items?limit=100&page=N` | numeric id, paged | returns string only |
| `addContact($contactInfo)` | `POST /ws/v1/phone_book_data` | `phone_book_id`, `mobile`, optional `name`, `prefix`, `attributes` | vendor `data` verbatim |
| `getLines(?string $search = null, ?bool $isDedicated = null)` — helper, not in `Gateway` (§12) | `GET /ws/v1/lines/accessible` | optional query `search`, `is_dedicated` | vendor `data` verbatim |
| `calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null)` — helper, not in `Gateway` (§12) | `POST /ws/v1/sms/calculate-cost` | `text`, `receiver_count`, `line_number`, `number_format` | vendor `data` verbatim (Toman) |

Extra optional trailing parameters (e.g. `$idempotencyKey`, `receiveSMS` paging) are compatible with the `Gateway` interface. The `SMS` facade passes only interface arguments, so facade users get auto-generated idempotency keys and default paging; direct `FarazSMS` users can pass them.

**`sendSMS` plain-send endpoint.** The operation schema and `to_numbers` example of `/ws/v1/sms/simple` accept `recipients`; `llms.txt` describes the endpoint as phonebook-oriented and omits `recipients` from its parameter list (Conflict C2). Primary choice is `/ws/v1/sms/simple` with `recipients` (exactly one record, one flat cost, the simplest documented shape). `sendPlainMessage()` also implements the fallback `POST /ws/v1/sms/peer-to-peer` with one peer `{text, recipients}` (its direct `recipients` field is unambiguous; response is `data[0].id`), selected by `protected function plainSendMode(): string` returning the class constant `PLAIN_SEND_MODE = 'simple'`. Both branches are unit-tested; switching is a one-line change if Gate G0 or a live probe shows `recipients` is rejected by `/sms/simple`. `/sms/keywords` is rejected for plain text because `%word%` in arbitrary message text can be interpreted as placeholders and its minimum text length (3) would reject short messages.

**Input normalisation and validation (shared).**

- Recipients: `$to` may be a string (one number, or comma-separated list) or an array. Each item is normalised with `AbstractGateway::normalizePhoneNumbers()` (strips non-digits, `98…`/`9…` → `09…`) and then must match `/^09\d{9}$/`. Any invalid entry → `status false`, `resultCode -1`, Persian message naming the 1-based row index (not echoing other rows). Empty list → `-1`. Order is preserved; duplicates are not removed (no silent change of billed quantity).
- Message: must be a string; `trim($message) === ''` → `-1` «متن پیام نمی‌تواند خالی باشد.» Sent verbatim (no trimming). No client-side length limit (vendor maximum undocumented); API errors surface through error mapping.
- Pattern code: `(string)$bodyId`, trimmed, non-empty; no undocumented charset rule. `$message` is ignored (pattern text lives in the panel) and documented as such.
- Pattern attributes: `$parameters` must be a non-empty-key associative map `var => scalar` (`string|int|float|bool`; values cast to string, bool → `'1'`/`'0'`). `null`, arrays/objects, or a list (numeric keys, `array_is_list`) → `-1` with a Persian message explaining that attributes must be keyed by pattern variable name. Non-empty map is sent as a JSON **object** via `(object)$attributes` (PHP would otherwise encode a map with numeric-string keys such as `"1"` as an array); omitted when empty. "List" means exactly `array_is_list()` on the raw `$parameters`: positional arrays (`[1, 2]`, `['a', 'b']`, `['0' => 'a', '1' => 'b']`) are rejected, while a non-list array is treated as a map even with integer keys — `['1' => 'a', '2' => 'b']` (keys 1 and 2 in PHP) is accepted as variable names "1" and "2" and sent as `{"1":"a","2":"b"}`, and `[' 0 ' => 'a']` becomes `{"0":"a"}` after key trimming because of the `(object)` cast. (G1 reconciliation: an earlier note in `tasks.md` listed `['1' => 'a', '2' => 'b']` as rejected; that contradicted this section and T6.3 and was corrected.)
- `schedule` is omitted (never sent) on simple, pattern and peer-to-peer; immediate send only.
- `sendMultiSMSToMultiNumber(array $msNum)`: input stays the legacy `[number => message]` map (PHP keeps `"0912…"` keys as strings because of the leading zero). Empty → `-1`. Each value must be a non-empty string message; each key a valid number after normalisation. More than 1000 entries → `-1` (vendor `maxItems: 1000`), no automatic chunking (chunking would split idempotency and billing across calls). Each entry becomes one peer `['text' => $message, 'recipients' => [$number]]`; peers are not merged so results align 1:1 with input order.
- `receiveSMS(int $page = 1, int $limit = 10)`: `$page >= 1`, `1 <= $limit <= 100` (client guard; vendor maximum undocumented), else `-1`.
- `addContact(array $contactInfo)`: accepted keys `phone_book_id` (required, int ≥ 1), `mobile` (required, normalised + validated), `name` (optional string), `prefix` (optional, one of `man|woman|co|org`), `attributes` (optional list of `['attribute_id' => int ≥ 1, 'value' => string|int|float]`). Missing required key, bad type, bad prefix, or unknown key → `-1` with a Persian message naming the offending key. The vendor example's `phone_book_data_id` is not accepted (undocumented meaning on a create call); flagged to Gate G0.

### 6. Response envelope, `resultCode` table and Persian error mapping

One private `interpretResponse(array $transport): array` classifies the transport result before endpoint-specific data extraction:

| Condition (evaluated in this order) | `status` | `resultCode` | `resultData` |
|---|---|---|---|
| cURL error / init failure (`errno !== 0`) | `false` | `-2` | Persian prefix + cURL error text: C0/DEL/C1 control characters replaced by a space, API key redacted to `***`, truncated to 300 characters; falls back to `cURL error {errno}` when empty |
| HTTP 3xx (checked before the body) | `false` | `3xx` | «ریدایرکت غیرمنتظره از سوی سرویس‌دهنده پیامک؛ درخواست متوقف شد.» (redirect never followed) |
| HTTP ≥ 400 (checked before the body) | `false` | HTTP code | HTTP code **always**, even when the body is empty, not JSON or not a valid envelope; a valid JSON envelope enriches the Persian message via `mapHttpError()`, otherwise the generic status message from the map below is used |
| Empty body (below 400, in practice 2xx) | `false` | `-5` | «پاسخ خالی از سرویس‌دهنده پیامک دریافت شد.» |
| Body not valid JSON (`JsonException`) | `false` | `-3` | «پاسخ سرویس‌دهنده پیامک JSON معتبر نیست.» |
| JSON lacks a valid `status` string (`success`/`error`) | `false` | `-4` | «ساختار پاسخ سرویس‌دهنده پیامک نامعتبر است.» |
| Any other non-2xx (1xx, or status 0 without a cURL error) | `false` | `-4` | «ساختار پاسخ سرویس‌دهنده پیامک نامعتبر است.» |
| HTTP 2xx but `status: "error"` | `false` | `-1` | «سرویس‌دهنده پیامک درخواست را رد کرد» + `: ` + sanitised `message` if non-empty |
| HTTP 2xx, `status: "success"`, endpoint payload invalid | `false` | `-4` | Persian invalid-structure message |
| HTTP 2xx, `status: "success"`, payload valid | `true` | `0` | endpoint-specific (§7) |

(G6 reconciliation: an earlier draft parsed the body before the HTTP status, so a 5xx with an empty or HTML body became `-5`/`-3`. That was corrected: HTTP ≥ 400 and 3xx are now classified before the body is inspected, so error status codes are never replaced by `-5`/`-3`/`-4`.)

HTTP error mapping (`mapHttpError(int $httpCode, array $json)`), evaluated in this order:

1. `data.reason` string, if present (documented only on `voice-otp/send`; used opportunistically on any error body): `insufficient_balance` → «موجودی کیف پول کافی نیست.»; `duplicate_in_progress` → «درخواست با همین شناسه در حال پردازش است؛ همان Idempotency-Key را دوباره ارسال کنید.»; `rate_limited` → «تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.»; `provider_unavailable` / `queue_unavailable` → «سرویس‌دهنده پیامک موقتاً در دسترس نیست؛ لطفاً دوباره تلاش کنید.»
2. Otherwise by HTTP status: 400 «درخواست نامعتبر است.»; 401 «کلید دسترسی (Api-Key) نامعتبر یا غیرفعال است.»; 403 «دسترسی به این عملیات مجاز نیست.»; 404 «منبع مورد نظر یافت نشد.»; 409 «تداخل در پردازش درخواست (کد HTTP 409).»; 429 «تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.»; any 5xx «سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP {code}).»; other 4xx «درخواست توسط سرویس‌دهنده رد شد (کد HTTP {code}).»
3. Detail appended in parentheses when available: `message` when non-empty string; for 422 also first message of each field in `data` (map of field → string[], a plain string value is accepted as a field message) joined with «؛ », max 5 fields — the machine-readable `reason` key is skipped, since a mapped reason was already handled in step 1 and an unmapped one must not be echoed as a field message (the 422 detail is then `message`, or nothing when `message` is empty). Detail is passed through `sanitizeDetail()`: C0, DEL and C1 control characters are replaced by a space, occurrences of the configured API key (≥ 4 characters) are redacted to `***`, and the result is truncated to 300 UTF-8 characters using PCRE (`/u`) — no `ext-mbstring` call, since `ext-mbstring` is not a declared requirement. The text is otherwise kept verbatim (not HTML-escaped). Request headers and the `Api-Key` are never part of any message.

- HTTP success status: any 2xx and envelope `status === "success"` (handles 200 and a possible 201 from `POST /phone_book_data`).
- `warnings`: on a successful send response that carries a top-level non-empty `warnings` array, the returned array includes an extra `'warnings' => array` key (verbatim items). Responses without it keep exactly the three standard keys. `warnings` is never required and does not change `status`. `warnings` entries (and the per-peer `message` strings of `sendMultiSMSToMultiNumber()`) are provider-controlled text passed through verbatim, not HTML-escaped or length-limited; callers must escape and limit them before display or logging (G3 L2).
- Local validation errors return `-1`; the provider's `message` is data, not HTML-escaped by the library (consumers escape on output). The same applies to the appended detail, which is sanitised only for control characters, API-key redaction and length.
- No retries are performed anywhere, including on `-2`, 429 or 5xx. For a timed-out write, the caller can retry with the same `$idempotencyKey` (within 24h) to avoid a double charge.

### 7. Per-endpoint success payloads

- **Send (simple / pattern / peer-to-peer fallback):** `data` must be an array with integer `id` (numeric string cast to int); else `-4`. Return `['status' => true, 'resultCode' => 0, 'resultData' => (int)$id]` (+ `warnings` if present). `resultData` is the send request id accepted by `getSMSStatus()`.
- **`sendMultiSMSToMultiNumber`:** `data` must be a list with exactly one element per input peer; else `-4`. Each element: object with int `id` → `['status' => true, 'id' => (int)$id, 'message' => null]`; string → `['status' => false, 'id' => null, 'message' => $string]`. Overall: `status = all entries accepted`, `resultCode = allAccepted ? 0 : -1`, `resultData = entries`. This preserves the old driver's contract that `status === false` / `resultCode === -1` when any message failed, while `resultData[$i]` tells which one. Whole-call failure returns the standard error string in `resultData`. Per-peer `message` strings are provider-controlled text kept verbatim; callers must escape and limit them before display or logging.
- **`getCredit()`:** `data.balanceAmount` must be present and numeric → `(int)`. Any failure (transport, HTTP, malformed) returns `0`, matching sibling gateways' convention of not throwing. Unit is **Toman** (`balanceAmount`), not SMS count (`balanceCount`); documented in the docblock and README (Q3). No envelope is returned because the interface fixes `: int`.
- **`receiveSMS()`:** `data` must be an array with keys `current_page`, `data` (list), `last_page`, `total`; else `-4`. `resultData` = `data` verbatim (paged object). Vendor spelling `recievedAt` is preserved and documented; the library does not rename vendor fields.
- **`getSMSStatus($messageId)`:** `$messageId` must be a positive integer or digit string matching `^[1-9][0-9]*$`; otherwise `'unknown'`. Fetch `GET /ws/v1/send_request/{id}/items?limit=100&page=N`; `data` must be a paged object with `data` list of items each having a string `status`; anything else → `'unknown'`. Continue while `page < last_page`; if `last_page > 20` (2,000 items) the result is incomplete → `'unknown'` rather than a misleading guess. Aggregation over all items:
  1. no items → `'unknown'`;
  2. any item `not-started` or `in-queue` → `'pending'`;
  3. all items `delivered` → `'delivered'`;
  4. any item `sent` or `delivered` (and no pending) → `'sent'`;
  5. all items in `send-failure | delivery-failure | system-error | blacklist` → `'failed'`;
  6. anything else (including `delivery-undetermined` alone or an unknown status value) → `'unknown'`.
  Success returns only the string; the HTTP status and envelope rules of §6 apply internally and any failure collapses to `'unknown'`. The whole body runs inside a `catch (\Throwable)` guard (like `getCredit()`), so even an unexpected runtime error returns `'unknown'` and the method never throws. Each status lookup makes one HTTP request per page; at most `STATUS_MAX_PAGES` (20) sequential requests are made, each bounded by the configured timeout (worst case 20 × `timeoutSeconds`, 600 s at the default 30 s). This fan-out is documented in `README.md` (G3 H4).
- **`addContact()`:** on 2xx + `status: "success"` → `['status' => true, 'resultCode' => 0, 'resultData' => $json['data'] ?? null]` (vendor `data` verbatim; schema undocumented). Errors per §6. If Gate G0 finds a documented response shape (e.g. an id), extraction of `data` still yields it without code change.

### 8. Idempotency

- `protected function generateIdempotencyKey(): string` returns a lower-case RFC 4122 UUID v4 from `random_bytes(16)` (version/variant bits set; 36 characters, within `^[A-Za-z0-9._:-]{8,128}$`).
- Each public write call (`sendSMS`, `sendOneSMSToMultiNumber`, `sendSMSByPattern`, `sendMultiSMSToMultiNumber`) accepts an optional `?string $idempotencyKey = null`. `null` → generate one key per logical call and reuse it for every HTTP attempt that call makes (on the current paths that is exactly one request; `sendMultiSMSToMultiNumber` is a single peer-to-peer call). A caller-supplied key is validated against `/^[A-Za-z0-9._:-]{8,128}$/`; invalid → `-1` before any request. This lets a caller retry a timed-out send with the same key within 24h and get the first response without a second charge.
- `addContact` and GETs do not send the header (not documented there).

### 9. Testability seam and test strategy

- `httpRequest()` and `buildCurlOptions()` are `protected` so an anonymous test subclass can (a) capture method, URL, headers, body and return canned `['errno','error','httpCode','body']`, and (b) expose the real options array to assert TLS/redirect/timeout flags without network access. `plainSendMode()` is `protected` so both plain-send paths can be tested. No test-only constructor parameters, no HTTP client dependency.
- `tests/FarazSMSTest.php` — offline unit tests, no credentials, no network. Uses only an obviously fake key such as `dummy-key-for-unit-tests`.
- `tests/FarazSMSLiveTest.php` — optional integration tests, PHPUnit group `live`, every test calls `markTestSkipped()` unless `FARAZSMS_LIVE=1` **and** `FARAZSMS_API_KEY`, `FARAZSMS_LINE`, `TEST_RECIPIENT_1` are set. `.env` is loaded with `Dotenv::createImmutable(dirname(__DIR__))->safeLoad()` as in `tests/MelipayamakTest.php`. These tests may spend money (one pattern send to `TEST_RECIPIENT_1`) and are never part of default runs or gates without explicit owner consent.
- Existing `tests/MelipayamakTest.php` performs live calls with placeholder fallbacks; it is untouched and excluded from offline gate commands (`vendor/bin/phpunit tests/FarazSMSTest.php`).
- phpunit.xml needs no change: the new files live under `tests/` and the unit tests are fast and network-free.

### 10. Documentation and configuration changes

- `.env.example`: replace `FARAZSMS_USERNAME`, `FARAZSMS_PASSWORD`, `FARAZSMS_FROM` and the `# https://ippanel.com` comment with `FARAZSMS_API_KEY=`, `FARAZSMS_LINE=`, a commented `FARAZSMS_BASE_URL=https://api.iranpayamak.com` marked as an optional convention passed by your own bootstrap code as the third constructor argument (never read automatically), and a comment pointing to the panel path «خدمات و وب‌سرویس» → «لیست کلیدهای دسترسی». No real values.
- `README.md`: feature matrix row for `FarazSMS` (send ✅, pattern ✅, credit ✅, receive SMS ✅, status ✅; add note that contact add is supported), basic-usage snippet, credit snippet (Toman), pattern snippet (string code, attributes map), FarazSMS section (official base URL, Api-Key, line number, constructor), provider-switching snippet, architecture diagram label, error-code list (add `-5` empty body; note HTTP status codes are returned with Persian provider messages), testing section (offline unit suite, opt-in live suite). New «Legacy ippanel driver (`IppanelSMS`)» section with deprecation notice and a before/after migration table. Remove every statement that associates `FarazSMS` with `ippanel.com` or username/password. Keep `MedianaSMS` documentation as is.
- `test.php`: `$farazConfig` becomes `['api_key' => 'your_faraz_api_key', 'line' => '3000123456']`; `testFarazSMS()` constructs `new FarazSMS($config['api_key'], $config['line'])`; live send lines stay commented; run-section comment updated. `test.php` matches `.gitignore:2`, is absent from `HEAD` and stays a local-only developer file: the ignore rule is **not** changed, the file is **not** force-added and it is **not** part of the release commit (G2 F7). `README.md` is authoritative for users.
- `composer.json`: add `iranpayamak` to `keywords` (keep `farazsms`). No `autoload`, dependency or version-field changes.
- `SECURITY.md`: add one short note that the Faraz SMS `Api-Key` is a secret, stored only in `.env`/environment, rotated from the panel if leaked, and never committed. (Owner-approved docs-only touch; if the owner prefers, this can be dropped without affecting code.) The appended section also states the serialization block, the `var_export()`/`(array)` cast limitation, which provider text is sanitised versus kept verbatim, the bounded `getSMSStatus()` fan-out and the accepted no-response-size-cap risk.
- `docblocks` in `src/FarazSMS.php` and `src/IppanelSMS.php` in English, matching repo convention; user-facing error strings in Persian.

### 11. Alternatives considered (summary)

- **Adapt the old ippanel class in place with a URL switch** — rejected: the two APIs share nothing (form vs JSON, tuple vs envelope, op codes vs REST paths); a switch would keep ippanel credentials semantics under the official name.
- **Change `AbstractGateway::executeRequest()` to keep bodies and disallow redirects** — rejected: affects six unrelated gateways; larger regression surface for no benefit.
- **Auto-fallback from `/sms/simple` to `/sms/peer-to-peer` on 4xx/422** — rejected: a send might have been accepted before a transport-level ambiguity; silent double path confuses billing and error reporting. A constant plus Gate G0 is explicit.
- **Auto-retry on timeout/429/503 with the same idempotency key** — rejected for this change: retries multiply latency, and 429/503 behaviour is undocumented for sends; the optional `$idempotencyKey` parameter gives callers safe manual retry.
- **Return `data` verbatim for sends** — rejected: README documents `resultData` as the message id and `getSMSStatus($result['resultData'])` depends on a scalar.
- **Split `FarazSMS` into a new `IranPayamak` class first (Option B)** — kept as owner alternative in Decision 1; owner chose Option A on 2026-12-20.

### 12. Owner decisions (2026-12-20) and added helpers `getLines()` / `calculateCost()` (Q9)

Owner answers: Q1 Option A (2.0.0), Q2 clean constructor signature, Q3 Toman `balanceAmount`, Q4 `/ws/v1/sms/simple` primary with the `peer-to-peer` fallback constant, Q5 implement `receiveSMS`, `getSMSStatus`, `addContact`, Q6 default `number_format = 'english'`, Q8 no action for `MedianaSMS` (not touched, no follow-up is tracked), Q10 `SECURITY.md` note yes. Q7: the owner holds no test credentials yet; the owner asked MausBot to show a preview of an email requesting a test account from Faraz SMS (per the vendor's own offer), sent only after explicit owner approval. G7 therefore stays optional and deferred until a test account exists. Q9: the owner asked to add **cost calculation and the accessible-lines list now**.

Both are public methods on `FarazSMS` beyond the `Gateway` interface (the interface is not modified; the `SMS` facade does not expose them):

| Method | Official call | Request | Success `resultData` |
|---|---|---|---|
| `getLines(?string $search = null, ?bool $isDedicated = null): array` | `GET /ws/v1/lines/accessible` | query `search` only when trimmed non-empty; `is_dedicated` only when not `null` (`'1'` / `'0'`) | vendor `data` verbatim (expected list of accessible lines; the OpenAPI response schema is an empty object) |
| `calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null): array` | `POST /ws/v1/sms/calculate-cost` | `text`, `receiver_count`, `line_number` (default `$this->lineNumber`), `number_format` (default `$this->numberFormat`) | vendor `data` verbatim (cost in Toman, per the docs' "amounts/costs are in Toman") |

- Both go through `requestJson()` and inherit the `Api-Key` headers, TLS policy, timeouts and the §6 envelope/error table. Neither sends `Idempotency-Key` (not documented for these endpoints; only the listed write endpoints take it).
- Local validation before any request (`-1` on failure): `calculateCost` — message text non-empty after trim («متن پیام نمی‌تواند خالی باشد.»), `$receiverCount >= 1` («تعداد گیرندگان باید حداقل ۱ باشد.»), line number matches `^[0-9]+$` (constructor rule), number format in `english|persian`; `getLines` has no failing local validation (`search` is trimmed and sent only when non-empty; `is_dedicated` is sent only when not `null`).
- Success payloads: 2xx + `status: "success"` → `['status' => true, 'resultCode' => 0, 'resultData' => $json['data'] ?? null]`, i.e. `data` is passed through unmodified. The vendor publishes no success schema for either endpoint (calculate-cost documents only a 401 response; lines/accessible declares an empty object) and omits both from the `Idempotency-Key` list, so the driver does not guess field names or wrap the value further. Any 2xx + `status: "error"`, non-2xx, invalid JSON or missing `status` follows §6 unchanged. If G0 finds a published response shape, it is recorded in the addendum; the pass-through stays the contract.
- Auth conflict C6: the OpenAPI document annotates `/ws/v1/lines/accessible` as `bearer` only, while `llms.txt` states `Api-Key` header required. The driver sends `Api-Key` (the only credential the panel issues for this key type); G0 verifies, and a 401/403 surfaces as the mapped Persian error.
- Still out of scope: `sms/calculate-cost/peer-to-peer`, `sms/voice/calculate-cost`, postal-code lines, phonebook listing, pattern CRUD, bulk, file sends, voice OTP.

### 13. Delivery workflow (owner instruction, 2026-12-20)

- **Code Commenter pass:** the Code Commenter teammate is part of the gate list as **G8** (after G6 fixes): it adds/refines docblocks, inline comments and developer signatures only — no refactoring, no behaviour change; re-verified by `php -l`, the offline suite and a comments-only diff check.
- **Git operations by the bot, via `gh`:** after every gate has signed off on the final snapshot, the implementer (this bot) performs the release mechanics the owner authorized: create a feature branch from `master`, commit with the project attribution trailer, `git push -u origin <branch>`, `gh pr create`, `gh pr merge --merge --delete-branch`, confirm `master` contains the merge, then create and push the annotated tag `v2.0.0` and a GitHub release via `gh release create v2.0.0 --generate-notes`. If `gh` is not authenticated or the push is rejected, stop and report; never force-push and never commit `.env`.

## File-by-file change map (implementation phase)

| File | Action | Content |
|---|---|---|
| `src/FarazSMS.php` | rewrite | Official driver per Decisions 2–8; extends `AbstractGateway`; endpoint/URL constants; own cURL transport; response interpretation; Persian error map |
| `src/IppanelSMS.php` | new | Old `src/FarazSMS.php` content verbatim with class renamed to `IppanelSMS`; docblock marks it unofficial legacy for ippanel.com, `@deprecated`, removal in 3.0 |
| `tests/FarazSMSTest.php` | new | Offline unit suite (cases listed in tasks.md §T8) |
| `tests/FarazSMSLiveTest.php` | new | Opt-in live suite, group `live`, skipped by default |
| `.env.example` | edit | FarazSMS variable block |
| `README.md` | edit | Sections listed in Decision 10 |
| `test.php` | edit (local only, gitignored) | FarazSMS config and test function; not staged, not part of the release commit (G2 F7) |
| `composer.json` | edit | keyword `iranpayamak` |
| `SECURITY.md` | edit (small) | Api-Key handling note |
| `src/AbstractGateway.php`, `src/Gateway.php`, `src/SMS.php`, other six gateways, `tests/MelipayamakTest.php`, `phpunit.xml` | **unchanged** | Regression boundary checked by Gate G4 |

## Security considerations

- Secret in memory only; `#[SensitiveParameter]`, masked `__debugInfo()`, no getter, no logging, not in returned arrays. `__serialize()`/`__unserialize()` throw `\LogicException`, so `serialize()`/`unserialize()` cannot export or inject the key. `__debugInfo()` only affects `var_dump()`/`print_r()`; `var_export()` and an `(array)` cast still reveal private properties, which is documented in the class docblock, `README.md` and `SECURITY.md` as a caller rule (never export, cast or persist an instance) — an accepted PHP language limitation (G3 H2).
- Transport policy is hard-coded (TLS verify on, HTTPS-only protocol, no redirects, bounded timeouts) and cannot be relaxed via constructor or method input; `http://` is only accepted for loopback hosts for local test doubles.
- Header injection blocked at every header source: API key charset, idempotency-key regex, digits-only `line_number`, validated numeric path ids, JSON-encoded body.
- Error detail (vendor envelope `message`, 422 field messages, cURL transport error text) and the echoed unknown contact key are passed through `sanitizeDetail()` before being included: C0, DEL and C1 control characters replaced by a space, occurrences of the configured API key (≥ 4 characters) redacted to `***`, UTF-8 truncation via PCRE to 300 characters (50 for the unknown contact key). Never headers, never an unredacted key. A recognised machine-readable `reason` maps to a fixed Persian message with no appended detail (G3 L1, L3, H1; G2 nit).
- Provider-controlled text that is intentionally kept verbatim — `warnings` entries and per-peer `message` strings of `sendMultiSMSToMultiNumber()` — is neither escaped nor length-limited by the library; callers must escape and limit it before display or logging. Documented in `README.md`, `SECURITY.md`, the class docblock and §6–§7 (G3 L2).
- `getSMSStatus()` fan-out is bounded to `STATUS_MAX_PAGES` (20) sequential requests per call, each bounded by the configured timeout, and the whole method is wrapped in `catch (\Throwable)` so it never throws (G2 F3, G3 H4).
- Accepted risk (G3 H3): responses are read without a size cap and `CURLOPT_ENCODING` is set to `''` (accept any Content-Encoding cURL supports); a hostile or broken server could return a very large body. Left as is for parity with the sibling gateways' cURL options; noted here and in `SECURITY.md`.
- No `ext-mbstring` dependency: production code uses PCRE with `/u` and `strlen`/`substr` only, matching `composer.json` requirements (G2 F1). A unit test guards the source against `mb_*` calls.
- Tests and docs contain only the fake placeholders `dummy-key-for-unit-tests` / `your_faraz_api_key` and the example line number `'3000123456'`; `.env` is never read by the planner or implementer and is never staged.

## Risks / Trade-offs

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| `/ws/v1/sms/simple` rejects `recipients` (llms.txt omits it) | Medium | `sendSMS` fails with 422 | Gate G0 resolves before coding; peer-to-peer fallback implemented and tested; one-constant switch; live probe only with owner key |
| `send_request/{id}/items` response is not the assumed paged shape | Low–Medium | `getSMSStatus` always `'unknown'` | Defensive parsing → `'unknown'`; Gate G0 checks docs; optional live test verifies with real id |
| `POST /phone_book_data` response undocumented | Medium | `addContact` returns unexpected `resultData` | Any 2xx `success` accepted; `data` verbatim; Gate G0 / optional live check |
| Stale DTO vs real API field names (`from`/`numberFormat` vs `line_number`/`number_format`) | Low | 422 on sends | Operation-level schemas and examples take precedence; Gate G0 re-check |
| Undocumented rate limits / max recipients / message length | Medium | Provider 429/422 errors in production | Surfaced as mapped Persian errors with HTTP code; no invented client limits except documented peer max (1000) |
| Breaking change breaks ippanel users on upgrade | Medium | Runtime failures for existing users | Major version 2.0.0, `IppanelSMS` bridge class, README migration table and CHANGELOG/release notes |
| Vendor changes docs/fields after 2026-12-20 | Medium | Drift | Contract snapshot recorded with retrieval date; live tests opt-in; Gate G0 re-validates at implementation time |
| Secret leakage through debug output / traces | Low | Credential exposure | `#[SensitiveParameter]`, `__debugInfo` mask, `__serialize`/`__unserialize` throw, no getters/logs, key redacted from error detail; `var_export()`/(array) cast limitation documented in docblock, README, SECURITY.md; Security Auditor gate |
| `number_format: english` changes Persian digits in message text | Medium | Slight content change for some users | Documented; configurable via constructor (`'persian'`); owner confirms default (Q6) |
| PHP 8.5 deprecation of `curl_close()` | Certain | Deprecation notice in tests | Do not call `curl_close()`; rely on handle scope |
| `calculate-cost` and `lines/accessible` success responses are undocumented (empty/absent schema); `lines/accessible` is `bearer`-annotated in OpenAPI | Medium | `resultData` may not match a guessed shape; `getLines` may return 401/403 | Whitelisted and implemented on owner request (Q9); `data` passed through verbatim with no field assumptions; G0 checks; live check only through the optional account from Q7 |
| Git release performed by the bot could publish unreviewed code | Low | Vendor / Packagist sees a bad release | Bot commits only after G0–G6 + G8 sign-offs on one snapshot; `master` branch protection rules respected; tag only on the merged commit |

## Migration plan

1. Release 2.0.0 (after gates pass and owner approves): `FarazSMS` = official driver; `IppanelSMS` = deprecated legacy; README + `.env.example` updated; release notes list breaking changes.
2. For users on official Faraz SMS: create an access key in the panel («خدمات و وب‌سرویس» → «لیست کلیدهای دسترسی»), find the line number, replace `new FarazSMS($username, $password, $from)` with `new FarazSMS($apiKey, $lineNumber)`; move `FARAZSMS_USERNAME/PASSWORD/FROM` to `FARAZSMS_API_KEY/LINE`. Pattern codes from the official panel replace ippanel pattern ids.
3. For users who still hold an ippanel.com account: replace class name `FarazSMS` → `IppanelSMS`; constructor and behaviour unchanged; plan migration to an official Faraz SMS account before 3.0 (when `IppanelSMS` is removed).
4. Rollback: revert the release commit; `FarazSMS` returns to ippanel behaviour. Database state: none (library only).
5. Publishing (owner-authorized on 2026-12-20, §13): no deployment automation exists in the repo; the bot commits on a feature branch, opens and merges the PR with `gh pr merge`, and creates and pushes the annotated tag `v2.0.0` plus `gh release create v2.0.0 --generate-notes` on the merged `master`, only after G0–G6 and G8 pass. Packagist picks up the tag automatically.
6. G7 live smoke: deferred. The owner asked MausBot to show an email preview requesting a Faraz SMS test account (per the vendor's offer); the email is sent only after the owner's explicit approval. When a test account exists, G7 runs with its key and line and any deviation feeds a follow-up change.

## Open Questions (answered by the owner on 2026-12-20 — kept for history)

Owner answers: Q1 = Option A (2.0.0, `IppanelSMS` deprecated) · Q2 = clean constructor signature · Q3 = Toman `balanceAmount` · Q4 = `/ws/v1/sms/simple` primary with the `peer-to-peer` fallback constant · Q5 = implement all three · Q6 = default `english` · Q7 = no credentials yet; MausBot to show the email preview requesting a test account, G7 deferred · Q8 = nothing needed for `MedianaSMS` · Q9 = add `calculateCost()` and `getLines()` now (§12) · Q10 = yes, short `SECURITY.md` note. Detailed design impact in §12–§13.

| # | Question | Recommended default | Blocks |
|---|---|---|---|
| Q1 | Class/naming/release: Option A (`FarazSMS` official + deprecated `IppanelSMS`, major 2.0.0), B (new `IranPayamak` first, minor 1.1.0), or C (delete old code, major 2.0.0)? | **A**, version 2.0.0, `IppanelSMS` removed in 3.0 | T1/T2 start; release tag |
| Q2 | Constructor signature `(apiKey, lineNumber, baseUrl = …, numberFormat = 'english', timeoutSeconds = 30)` — accept clean signature, or mirror Melipayamak's `(username, password=ApiKey, from, url)`? | Clean signature | T3 |
| Q3 | `getCredit()` unit: Toman `balanceAmount` (recommended) or SMS count `balanceCount`? Add separate `getBalance(): array` later? | Toman; no extra method now | T6 |
| Q4 | Plain-send endpoint: `/ws/v1/sms/simple` with `recipients` (recommended, pending G0) or `/ws/v1/peer-to-peer` as primary? | simple primary, peer-to-peer fallback constant | T5 (after G0) |
| Q5 | Implement `receiveSMS`, `getSMSStatus`, `addContact` now against the real endpoints (recommended) or keep any as not-implemented? | Implement all three | T7 |
| Q6 | Confirm `number_format` default `'english'` (converts Persian digits in message text to English digits). | `english` | T3 |
| Q7 | Does the owner have a Faraz SMS API key + line + consent for one paid live smoke test (G7)? | Not available; offline gates stand alone | Optional G7 only |
| Q8 | `MedianaSMS` also targets `ippanel.com` — should a separate change review it? | Separate follow-up, out of scope here | None |
| Q9 | Broader official API coverage (calculate-cost, lines, phonebook list, pattern CRUD, bulk) in a later change? | Defer to a new change | None |
| Q10 | Is a small `SECURITY.md` Api-Key note acceptable? | Yes | T10 |

## Review and Verification Gates

Detailed owner, timing, inputs and exit criteria are in `tasks.md` §"Review & Verification Gates" (G0–G8). Summary of order:

1. **G0 Documentation & contract verification** — Researchy (Research & Fact Check) — blocks all coding; sequential first.
2. **G1 Test authoring and offline suite** — Test Engineer — authoring from T4 onward in parallel with T4–T8; final run after T8; must be green before G2–G5 sign-off.
3. **G2 Code review**, **G3 Security audit**, **G4 Regression QA**, **G5 Documentation verification** — Code Reviewer, Security Auditor, QA Tester, Documentation Writer — parallel, read-only, on the same working-tree snapshot after T8 + G1 green.
4. **G6 Fix and re-verification** — implementer plus affected gate owners — sequential; all gates re-confirmed on the final snapshot.
5. **G8 Code Commenter documentation pass** — Code Commenter — sequential after G6; docblocks/comments only, no behaviour change; re-verified by `php -l`, offline suite and comments-only diff before G1's final green is re-confirmed.
6. **Release mechanics** — the bot commits, pushes, opens and merges the PR and pushes the `v3.0.0` tag via `gh` (§13); nothing is pushed before G8 sign-off and the owner's release-day version decision (see §"Release-day revision").
7. **G7 Live contract smoke** — optional, deferred until the Faraz SMS test account requested through the owner-approved email exists and the owner consents; not part of the definition of done.

Gates not used: UI/UX Reviewer (no user interface), Performance Engineer (single bounded I/O call; status paging capped at 20 pages — reviewed under G2), SEO/AEO and WordPress specialists (no web pages).

## G0 outcome applied (2026-12-20) — `references/api-contract-2026-12-20-addendum.md`

Gate G0 (Researchy, live docs fetched anonymously 2026-12-20 15:39–15:45 Asia/Tehran) returned **PASS WITH DEVIATIONS**. The dated addendum is the authoritative record; the affected decisions above are read together with these overrides:

- **C2 resolved in favour of the plan:** `POST /ws/v1/sms/simple` accepts `recipients` (schema + `to_numbers` example). `PLAIN_SEND_MODE = 'simple'` (Decision 5, T2.2); the peer-to-peer branch stays implemented behind the constant and its body (`peers[]`, `line_number`, `number_format`) matches the vendor schema; its `data` items are `SendResult|string` (Decision 7).
- **C3 (pattern `attributes`):** the vendor's example sends `attributes` as a keyed JSON object with string values and requires `line_number` and `number_format`. Decision 5 stands: object form, scalar values cast to string, `schedule` never sent, `line_number`/`number_format` always sent. The schema's `attributes` stays defensive about non-list maps only.
- **C4 (`send_request/{id}/items`):** the documented 200 schema is a stale phonebook copy; item fields exist only in prose (`status`, `status_text`, `delivery_check_reason`, `answered`, `vote`, `duration_seconds`). Decision 7's defensive parsing stays (only the paged envelope and a string `status` per item are required).
- **C5 (`POST /ws/v1/phone_book_data`):** `Accept` header is `required: true` (already always sent); request/200 schemas are empty objects; `phone_book_data_id` in the vendor example is undocumented and must never be sent (still rejected as an unknown key); any 2xx + `status:"success"` (even `data:null`) is success and `data` is returned verbatim (Decision 7).
- **C6 (`GET /ws/v1/lines/accessible`):** OpenAPI annotates it `bearer` only; `llms.txt`, the panel UI and the vendor sample generator all use `Api-Key`. Decision 12 stands: send `Api-Key`; `getLines()` is documented as best-effort / unverified; no bearer flow is invented.
- **Helpers (8a):** `calculate-cost` still publishes only 401; `lines/accessible` 200 schema is empty. Pass-through of `data` stays; cost unit Toman is taken from the llms.txt convention (line 17) and balance's «موجودی تومانی».
- **Idempotency (8):** header accepted only on the listed write operations (not on balance, inbox, items, phone-book data, calculate-cost, lines/accessible — already never sent there). The 8–128 char regex is machine-declared only on `voice-otp/send`; for the SMS writes it is prose — the client regex `/^[A-Za-z0-9._:-]{8,128}$/` stays. The 24 h replay note is not restated on `/sms/simple`.
- **`warnings` / `data.reason` (9):** `warnings` documented on `/sms/pattern` only (status remains `success`); passthrough on `/sms/simple` is harmless and stays. `data.reason` values are documented only on `voice-otp/send`; the reason map is best-effort on SMS errors.
- **No sandbox/test mode or test key (10):** G7 stays deferred; live suite stays opt-in and skipped.
- Unverifiable runtime items are listed in addendum §5; none blocks implementation.

## G6 post-review changes (2026-12-20)

Re-verification snapshot: working tree after the G6 fixes below and the G6b follow-up fixes (after the G2/G3/G4/G5 re-checks), plus the Test Engineer test updates, before the G8 Code Commenter pass and the G7 live smoke (deferred). Gate reports: G0 Researchy (`aca56e86-3db6-4b99-b8c3-8dbed20cc4aa`, remainder `f4f38fba-436f-4799-806f-6ef88a75d333`, pass with deviations — vendor documentation defects only, non-blocking; see the G0 section and the addendum); G1 Test Engineer (pass; 598 tests / 2642 assertions before the G6b regression test; G6b rework `90ca91ba-9961-417b-88fc-60012ddd7bd1`, thread `909482e3-e51c-46d3-b183-dc19f14336a7`, added `testValidationError422SkipsReasonKeyInFieldDetail()` at `tests/FarazSMSTest.php:1185`, offline `OK (599 tests, 2652 assertions)` exit 0); G2 Code Reviewer (`c3279193-adfd-44f4-a09a-48eb076bbc56`, pass with findings, F1–F2 blocking), re-check (`d4c302f9-f748-4c52-9f99-6b5c4eb549c3`, pass with findings — F1–F7 confirmed fixed, two Low non-blocking, both addressed in G6b); G3 Security Auditor (`a1a4f0d2-fc83-478b-8cd7-ff5e3cfccd0a`, pass with findings, no blocking), re-check (`8b0ee797-0eee-48cb-a609-330b0059258f`, pass — no blocking, one Info); G4 QA Tester (`acc9ff5d-f569-4356-95bb-15fa7385b986`, pass, no findings), re-check (`3e4751c6-9879-4bf5-8842-cdc13667aea2`, pass — info only); G5 Documentation Writer (`1c482455-c509-416a-ae90-a3def9c43f27`, pass with findings, M1–M7 blocking), re-check (`5bbc05e9-8001-4cec-9d69-46046a5691e9`, pass with findings — M1–M7 fixed as raised; new M8 blocking plus m5–m8 and nits, all addressed in G6b). Final sign-offs are taken on the single release snapshot after the G8 Code Commenter pass.

| Finding | Source | Resolution |
|---|---|---|
| F1 production code called `mb_*` without `ext-mbstring` in `composer.json` | G2 | Replaced with PCRE `/u` truncation (`truncateUtf8()`); no `mb_*` call remains; unit test guards the source |
| F2 HTTP ≥ 400 with empty/non-JSON/invalid body returned `-5`/`-3`/`-4` instead of the HTTP status | G2, G5 M4 | `interpretResponse()` classifies cURL errors, 3xx and ≥ 400 before parsing the body (§6); README error section updated; tests updated |
| F3 `getSMSStatus()` could throw | G2 | Whole body wrapped in `catch (\Throwable)` → `'unknown'`; tests added |
| F4 `var_export()`/`serialize()`/`(array)` expose the key | G2, G3 H2 | `__serialize()`/`__unserialize()` throw `\LogicException`; `var_export()`/(array) documented as a caller rule in class docblock, README, SECURITY.md; tests added |
| F5 README contradicted itself about the send `resultData` (int id usable with `getSMSStatus()`) | G2 | README bullet corrected |
| F6 README live-suite description and "`0` or positive: Success" error table | G2 | README live section and error-code section rewritten. G5 re-check M8: the "Common error codes" list was library-wide but only accurate for `FarazSMS`; rewritten in G6b so each bullet (`0`, positive, negative, HTTP codes) is scoped to `FarazSMS` and notes other drivers' codes |
| F7 `test.php` is gitignored and absent from `HEAD` | G2, G4 | Local-only developer file; not force-added, not staged, not in the release commit; README authoritative; wording updated here and in spec/tasks |
| L1 raw, unbounded cURL error text in `-2` | G3 | Transport error text passed through `sanitizeDetail()` (control characters stripped, key redacted, 300-char cap, fallback `cURL error N`) |
| L2 `warnings` entries and per-peer rejection `message` kept verbatim | G3 | Kept verbatim by contract (provider-controlled data); README, SECURITY.md, docblock and §6–§7 state callers must escape and limit them |
| L3 unknown contact key echoed unsanitised | G3 | Echoed key goes through `sanitizeDetail($key, 50)`; tests added |
| H1 C1 control characters not stripped | G3 | `sanitizeDetail()` strips U+0080–U+009F as well as C0 and DEL; tests added |
| H3 no response size cap with `CURLOPT_ENCODING ''` | G3 | Accepted risk, recorded in §Security considerations and SECURITY.md; no code change |
| H4 `getSMSStatus()` may issue up to 20 sequential requests | G3 | Documented in README, docblocks, SECURITY.md and §7 |
| H5 no upper length caps on local inputs | G3 | Optional; not added (the provider validates its own limits and returns 422 mapped to Persian) |
| M1 placeholders (`your_line_number`, `3000XXXXX`) | G5 | README snippets use `'3000123456'`; `FARAZSMS_LINE=3000XXXXX` remains only as an env-file placeholder; local `test.php` uses `'3000123456'` |
| M2 pattern attribute keys trimmed; empty/duplicate after trim → `-1` | G5 | Documented in README; tests cover it |
| M3 optional parameters (`$idempotencyKey`, `receiveSMS($page, $limit)`) are not forwarded by the `SMS` facade | G5 | Documented in README idempotency paragraph |
| M5 `calculateCost()` optional line number / number format overrides | G5 | README example shows both optional arguments |
| M6 live-suite env rules, optional live variables, `.env.example` `FARAZSMS_BASE_URL` wording | G5 | README, `.env.example`, §Environment/Decision notes updated |
| M7 live command needs `--no-coverage`; `tests/FarazSMSLiveTest.php` header comments | G5 | README command updated; Test Engineer updated lines 12 and 21 of the live test header. G5 re-check residual fixed in G6b: the README test commands and live test header line 21 now include `--no-coverage --do-not-cache-result`, and the README explains that `--do-not-cache-result` keeps the tracked `.phpunit.cache/test-results` untouched |
| nits: tautological `mb_strlen` assertion, `mb_substr` in a test, API key redaction | G2 | Tests fixed by Test Engineer; redaction implemented in `sanitizeDetail()` |

### G6b follow-up fixes (after the G2/G3/G4/G5 re-checks)

| Finding | Source | Resolution |
|---|---|---|
| M8 (Major, blocking) README "Common error codes" bullets read as library-wide but were only true for `FarazSMS` | G5 re-check | Each bullet (`0`, negative, positive, HTTP codes) scoped to `FarazSMS` and notes other drivers' conventions (for example `Melipayamak` returns `1` on success and `16`/`17` for validation errors); the `FarazSMS` HTTP-code rule stays under "`FarazSMS` specifics" |
| m5 (Minor) `-1` bullet incomplete | G5 re-check | `-1` bullet now lists the local validation errors, the provider-rejected envelope on an HTTP 2xx response and partial multi-peer rejection |
| m6 (Minor) `-4` bullet incomplete | G5 re-check | `-4` bullet now covers a missing/invalid envelope `status`, missing success payload fields and unexpected non-2xx statuses below 400, and notes it is never returned for HTTP ≥ 400 |
| m7 (Minor) manual test script wording implied it reads `.env` | G5 re-check | README now says to edit the placeholder credentials at the top of the file first and that the script does not read `.env` |
| M7 residual (Minor) live command and live test header lacked `--do-not-cache-result`; cache side effect undocumented | G5 re-check | README test commands and `tests/FarazSMSLiveTest.php` line 21 updated; README notes the tracked `.phpunit.cache/test-results` |
| m8 (Minor) tasks.md T4.4/T4.5 described the pre-G6 body-first order and `mb_substr`, contradicting the reconciliation note, design §6, spec and code | G2 re-check, G5 re-check | T4.4 and T4.5 rewritten in the reconciled order: `interpretResponse()` classifies cURL errors, 3xx and HTTP ≥ 400 before parsing the body; 422 detail comes from `formatValidationDetail()`; `sanitizeDetail()`/`truncateUtf8()` use PCRE only, no `mb_*` |
| Low (non-blocking) HTTP 422 with an unmapped `data.reason` string echoed the reason as if it were a field message | G2 re-check | `formatValidationDetail()` now skips the machine-readable `reason` key; an unmapped reason falls back to the envelope `message` as detail. Design §6 and the spec scenarios (422 and reason mapping) updated; regression test added by the Test Engineer |
| n2 (Nit) 24-hour idempotency replay window not stated as vendor-documented for all endpoints | G5 re-check | README idempotency paragraph now states the vendor documents the 24-hour replay window explicitly for the pattern and peer-to-peer endpoints |
| n3 (Nit) README `baseUrl` rules, connect timeout, `delivery-undetermined` aggregation | G5 re-check | README now states: `baseUrl` must not contain whitespace or control characters, `https` only except loopback `http`; connect timeout is `min(10, timeoutSeconds)`; `delivery-undetermined` counts as neither pending, sent/delivered nor failed; `getSMSStatus()` may make up to 20 sequential requests |
| n1 (Nit) ZWNJ (U+200C) in Persian copy | G5 re-check | Kept deliberately: ZWNJ is standard Persian orthography, the moved `IppanelSMS` message constants are byte-identical to the legacy driver, and no behaviour depends on it. Cosmetic only; not blocking |
| Info: `var_export()` still shows the key; legacy `IppanelSMS` has no `__debugInfo()` | G4 re-check (info only) | No change required: `var_export()`/(array) casts are a documented caller rule (README, SECURITY.md, class docblock); `IppanelSMS` is the frozen legacy driver and is out of scope for behaviour changes |
| Info: API keys shorter than 4 characters are not redacted | G3 re-check (info only) | No change: the 4-character threshold is documented in the spec, README and SECURITY.md and real vendor keys are far longer |
| Reference note: the live llms.txt path is `/web-service-llms.txt` (no slash) | G0 addendum S3 | Note added in `references/api-contract-2026-12-20.md`; the addendum snapshot remains authoritative |

## G8 Code Commenter pass (2026-12-20)

After G6/G6b fixes and the Test Engineer's G6b rework, Code Commenter ran alone on the frozen snapshot (assignment `1adf05aa-fef9-464e-a016-12023dad7eae`, thread `8f84e44e-615b-4304-bebe-12cb6024c087`; pre-pass `git diff | sha256sum` = `0f8571f0c9e9923b27a344821edf337ccfa6b3354bc9b1d371c2c08f2ea442f2`). The pass was comment-only:

- `src/FarazSMS.php` 1772 → 1797 lines (+25): docblock/comment extensions at ~542–545 (why pattern attributes are cast to `(object)`), ~561–572 (`getCredit()` Throwable guard), ~940–957 (per-peer response element shapes and `-4` on mismatched list), ~1072–1084 (TLS verification / no redirects rationale), ~1192–1213 (JSON encoding flags and `(object)` pre-cast), ~1514–1522 (PCRE `/u` truncation without `ext-mbstring`), ~1672–1681 (canonical id round-trip via `FILTER_VALIDATE_INT`).
- `tests/FarazSMSTest.php` 3861 → 3908 lines (+47): 15 invariant-summary comments placed under the existing section banners; no test code, fixture, provider key or string touched.
- `tests/FarazSMSLiveTest.php` 195 → 202 lines (+7): docblock on `setUp()` stating the fail-closed gating invariant; header command lines untouched.
- `src/IppanelSMS.php`: untouched (338 lines).

Implementer re-verification (independent of the commenter's report):

- `token_get_all()` comparison ignoring `T_COMMENT`, `T_DOC_COMMENT` and `T_WHITESPACE`: non-comment token streams are identical before and after for all four files (6434 / 946 / 27967 / 914 tokens); every changed line in the diff is a comment or docblock line.
- Added comment text checked for accuracy against the code (status precedence, 1000-peer cap, `recievedAt` passthrough, `(object)` cast, boolean stringification); no secret-shaped strings, no internal ids or workspace paths; no `mb_*` call in `src/FarazSMS.php`.
- `php -l` clean on `src/FarazSMS.php`, `src/IppanelSMS.php`, `tests/FarazSMSTest.php`, `tests/FarazSMSLiveTest.php`.
- Offline: `vendor/bin/phpunit --no-coverage --do-not-cache-result tests/FarazSMSTest.php` → `OK (599 tests, 2652 assertions)`, exit 0.
- Live (skipped mode): `FARAZSMS_LIVE= vendor/bin/phpunit --no-coverage --do-not-cache-result --group live tests/FarazSMSLiveTest.php` → `Tests: 5, Assertions: 0, Skipped: 5.`, exit 0.
- `.phpunit.cache/test-results` clean; `git status --short` lists exactly the nine expected entries.

### Post-G8 release snapshot manifest (the single snapshot for final sign-offs and T11.5)

`git diff | sha256sum` (tracked modified files) = `c5da6844f291809d7cf21732af99d155871514782b70db5b60361dd40e1e3689`; `git diff --stat` = 5 files changed, 1906 insertions(+), 250 deletions(-); HEAD `44b3de458408db82d7dd0194fb1edeeaaee28749` on `master`.

| File | Lines | SHA-256 |
| --- | ---: | --- |
| `src/FarazSMS.php` | 1797 | `f69e48d48d52a252940b836fca839822f18cac6dfcc4caff8d7a81d7ad944b9f` |
| `src/IppanelSMS.php` | 338 | `c109a2277a18936fa9f4ce151bc531616ef04efb922fe1f1c4e08c46604edf3c` |
| `tests/FarazSMSTest.php` | 3908 | `a177422e192a2a9e04a2b86d1f863bb4755f43cec58d3c0bd6d420f4d1dd1d7c` |
| `tests/FarazSMSLiveTest.php` | 202 | `3d01acc49738005c951c4f770d3fd317de7e58c164a965a4d4fa3d6cf2d21a07` |
| `README.md` | — | `3d847ccf55832382be6f56f1993377f07155a719ce5c550259949e208121edd0` |
| `SECURITY.md` | — | `e7c46ea700c7179fd17654e6691085dcd2b1930579323e005df9ceb495818a88` |
| `composer.json` | — | `9d8597fb345be4c5f2976818d1e7a310fb40cfa212228f2fcdceb8a41970d1a1` |
| `.env.example` | — | `7d0f50e359c19f1af98333dc8654d247512c2945faefd098d93d1924d728da39` |

Gate reports on the post-G6/G6b snapshot: G2 Code Reviewer re-check `d4c302f9-f748-4c52-9f99-6b5c4eb549c3` (pass with findings; F1–F7 fixed; two Low non-blocking, fixed in G6b); G3 Security Auditor re-check `8b0ee797-0eee-48cb-a609-330b0059258f` (pass, Info only); G4 QA Tester re-check `3e4751c6-9879-4bf5-8842-cdc13667aea2` (pass, info only); G5 Documentation Writer re-check `5bbc05e9-8001-4cec-9d69-46046a5691e9` (M1–M7 fixed; M8/m5–m8/nits addressed in G6b); G1 Test Engineer G6b rework `90ca91ba-9961-417b-88fc-60012ddd7bd1` (599 tests / 2652 assertions); G8 Code Commenter `1adf05aa-fef9-464e-a016-12023dad7eae` (comment-only pass applied and independently verified above). Final owning-gate sign-off results on the manifest above are recorded in the next subsection and in `tasks.md` T11.4.

### Final owning-gate sign-offs on the post-G8 manifest (2026-12-20)

All five owning gates re-checked exactly the manifest above and signed off; no gate edited any file.

| Gate | Final sign-off assignment (thread) | Verdict | Notes |
| --- | --- | --- | --- |
| G1 Test Engineer | `3430a9fa-e3de-41f3-ba58-dbaac22d8f7a` (`0b8d2f31-8940-4b60-81c9-b9928ed4c588`) | PASS | All nine hashes matched; token streams identical; `php -l` clean; offline `OK (599 tests, 2652 assertions)` exit 0; live `Tests: 5, Assertions: 0, Skipped: 5.` exit 0. Observation (no code impact): the `getSMSStatus()` section comment summarised the aggregation as `pending > delivered > sent > failed > unknown`, which is imprecise for `delivered` (returned only when every item is delivered). Corrected after sign-off, see below. |
| G2 Code Reviewer | `37f28991-8838-4753-bd1d-f52b21d3d915` (`cbb7e072-004c-48dc-980d-6702c60a457a`) | PASS WITH FINDINGS (info only) | G8 comments checked accurate; F1–F7 and nits confirmed resolved; G6b `reason`-key skip confirmed. Info: this file cited the 422 reason-skip test at `tests/FarazSMSTest.php:1174`; post-G8 it starts at `:1185`. Not verified by G2: whole-tree pre-G8 diff recomputation (only the four `/tmp/g8-pre/` copies), live API. |
| G3 Security Auditor | `3e74250d-f750-437f-b65a-440f8f00ca35` (`2e20c007-3093-4beb-8e3f-a41321ca71e8`) | PASS WITH FINDINGS (no blocking) | 0 critical, 0 major, 0 minor code findings; G8 delta comment-only with no key, credential, token, internal bot id or workspace path; security properties re-confirmed (key only in `Api-Key` header, `#[SensitiveParameter]`, `__debugInfo()`, `__serialize()`/`__unserialize()` throw, `sanitizeDetail()` on every echoed provider/transport detail, TLS verification, no redirects, bounded timeouts, `isValidBaseUrl()`). Info: `:1174` → `:1185` citation nit; the `reason` skip is an exact case-sensitive key match, so `Reason` is still treated as a field message (sanitised, redacted, truncated). |
| G4 QA Tester | `5d12f0f3-1637-4d97-808f-2c466ec41e6f` (`272c8b49-ddcc-4084-87e3-36288b2bfa8e`) | PASS | No critical, major or minor issues; G8 delta comment-only; 11 unchanged files clean; all eight `Gateway` methods reflected across the drivers; `SMS` facade exposes only constructor + eight methods (no `getLines`/`calculateCost`); `IppanelSMS` deprecated with the legacy constructor; live env var names consistent; no old env names. Info only: pattern code `SJ3FgPrE0C` is from the vendor example (not a credential); a pre-existing Melipayamak sample config in `README.md` / `SECURITY.md` already existed in `HEAD` (outside this change; revoke/replace separately). |
| G5 Documentation Writer | `b6fcc0c1-89c7-4b85-8092-d6b434b413d9` (`ebd7841f-b6e4-4a2d-b980-7ccda2fffcd4`) | PASS WITH FINDINGS (none blocking) | All 15 hashes matched; reconstructed pre-G8 diff hash `0f8571f0…42f2` matches this section; new comments agree with code and docs; T11.1–T11.3 claims reproduced. F1 minor: `design.md` cited the new test at `:1174`, actually `:1185`. F2 nit (optional, not applied): `README.md` and the private `formatValidationDetail()` docblock do not mention that a 422 `reason` key is skipped; the spec and the helper's own docblock already say so, and the README text is not false. |

G6 is closed (all blocking findings fixed in G6/G6b before G8). G7 (optional live contract smoke) stays deferred: no vendor credentials were used and no live request was made.

### Post-sign-off notes (documentation and comment only)

After the five sign-offs were received, only these non-behavioural edits were made; the owning gates were not re-run because no statement, literal, signature or fixture changed:

- `design.md` G6 evidence line: `tests/FarazSMSTest.php:1174` → `tests/FarazSMSTest.php:1185` (G2 info, G3 minor, G5 F1).
- `tests/FarazSMSTest.php` lines 2694–2697: the G8 section comment above the `getSMSStatus()` tests was reworded per the G1 observation to «any pending -> pending; all delivered -> delivered; else any sent/delivered -> sent; all in the failure set -> failed; else unknown». Still four `//` lines; the file stays at 3908 lines. Evidence: non-comment token stream identical to pre-G8 (27967 tokens), diff against `/tmp/g8-pre/FarazSMSTest.php` is 47 added `//` lines and 0 removed lines, `php -l` clean, offline `OK (599 tests, 2652 assertions)` exit 0, live `Tests: 5, Assertions: 0, Skipped: 5.` exit 0, `.phpunit.cache/test-results` untouched (`7bb1952e…`). New SHA-256 `5e2a559d7dc64fdd97fea843108ed49c721965d5846d894310145d9386ca6684` (sign-off value was `a177422e192a2a9e04a2b86d1f863bb4755f43cec58d3c0bd6d420f4d1dd1d7c`).
- `tasks.md`: T11.4 ticked with the sign-off records; T11.5 records the release once it completes.
- G5 F2 (optional README / private-docblock note about the 422 `reason` key) was intentionally not applied so the tracked diff stays frozen at `c5da6844…e3689`.

All other files are byte-identical to the sign-off manifest: `git diff | sha256sum` = `c5da6844f291809d7cf21732af99d155871514782b70db5b60361dd40e1e3689`; `src/FarazSMS.php` `f69e48d4…4b9f`; `src/IppanelSMS.php` `c109a227…df3c`; `tests/FarazSMSLiveTest.php` `3d01acc4…1a07`; README, SECURITY, composer.json and .env.example as in the table above. The release commit (T11.5) therefore carries the post-G8 snapshot plus this single reworded comment and the updated OpenSpec folder.

### Release-day revision (2026-12-20): tag `v3.0.0`, base `origin/master`

When the T11.5 preconditions were checked, `git fetch origin` showed the local clone was two commits behind `origin/master`. The plan was drafted against local `master` `44b3de4` (tag `v2.7`) and assumed the newest tag was `v1.0`. The fetch changed no working-tree file. The owning-gate sign-offs above remain valid for the post-G8 manifest they reference; this section supersedes only the release version, the base branch and the hashes of the files whose doc/docblock text was renumbered.

**Upstream commits already on `origin/master`** (`403ab432df35e66db478f2e5e64b2f9aeb1cf4dc`, tag `v2.8`), both by the owner:
- `bdf1bb8` "Add gitignore" — `.gitignore` gains a blank line and `.agent/`. Kept unchanged on the feature branch after the rebase; this change does not touch `.gitignore`.
- `403ab43` "Change to PHP 8.1" — `composer.json` `"php": ">=8.2"` → `">=8.1"`.

Remote tags already present: `v0.1 … v2.7` and `v2.8`. There is no `v2.0.0` and no `v3*` tag.

**Owner decisions (asked one at a time via the owner question card):**
1. Release tag: **`v3.0.0`** instead of the planned `v2.0.0`, which would sort below tags already on the remote. The change is breaking (`FarazSMS` now targets the official service with a new constructor; the legacy ippanel code moved to the deprecated `IppanelSMS`), so a new major is appropriate.
2. `composer.json` `"php"` constraint: **keep `">=8.2"`**, reverting upstream `403ab43` on the feature branch. This is coherent with the README ("PHP 8.2 or higher") and with the `#[SensitiveParameter]` attribute in `src/FarazSMS.php`, which needs PHP 8.2+. Relative to `origin/master`, `composer.json` therefore shows the `>=8.1` → `>=8.2` revert plus the `iranpayamak` keyword; relative to `44b3de4` only the keyword line differs. No dependency or lock file changed.

**Version strings renumbered to match the tag** (doc/docblock/README text only — no statement, literal, signature or fixture changed):
- `src/FarazSMS.php:70` `@since 2.0.0` → `@since 3.0.0`.
- `src/IppanelSMS.php:13` `@deprecated 2.0 — will be removed in 3.0 …` → `@deprecated 3.0 — will be removed in 4.0 …`.
- `README.md:325` "deprecated since 3.0 and will be removed in 4.0"; `README.md:442` "(deprecated since 3.0)".
- `spec.md:28` "will be removed in 4.0".
- `proposal.md:27` "next major after 3.0"; `proposal.md:43` "Requires semantic version 3.0.0 (repo was already tagged up to v2.8 …)".
- `design.md:13` tags `v0.1 … v2.8`; `design.md:312` `v3.0.0`; `tasks.md` T10.6, G8 `@since` note, T11.5 steps 6/8/9 and guard line, definition of done.
- Historical lines that record the original decision (`design.md` lines 43–45, 213, 231, 269, 279, 283, 288, 292; `tasks.md` line 19 "Q1 Option A (2.0.0)") are kept as history: every `2.0.0` or "removed in 3.0" there refers to the originally planned version and is superseded by this section.

**Verification after renumbering (2026-12-20):** `php -l` clean on both PHP files; non-comment token streams identical to the pre-G8 copies in `/tmp/g8-pre/` (`FarazSMS.php` 6434, `IppanelSMS.php` 946, `FarazSMSTest.php` 27967, `FarazSMSLiveTest.php` 914); offline `OK (599 tests, 2652 assertions)` exit 0; live without `FARAZSMS_LIVE` → `Tests: 5, Assertions: 0, Skipped: 5.` exit 0; `.phpunit.cache/test-results` untouched (`7bb1952e…`). The tests only assert that the `@deprecated` substring is present, not a version number.

**SHA-256 after renumbering:**

| File | After renumbering | At sign-off |
| --- | --- | --- |
| `src/FarazSMS.php` | `07d50055f33eb1f1c2616c004a71368b48f8772f36b17e471f662d7f5a5b3ab8` | `f69e48d4…4b9f` |
| `src/IppanelSMS.php` | `e4fee727920b948d90f93b53d7038cc69d37c4e9122da50140d18e2290647b4c` | `c109a227…df3c` |
| `README.md` | `abe9f9ded0c16d825fbf1a7ec265bd102c91a67cac89b5dba5a7b26b5a80cf2a` | in the table above |
| `tests/FarazSMSTest.php` | `5e2a559d…6684` (unchanged since the post-sign-off comment reword) | `a177422e…1d7c` |
| `tests/FarazSMSLiveTest.php` | `3d01acc4…1a07` (unchanged) | `3d01acc4…1a07` |
| `SECURITY.md`, `composer.json`, `.env.example` | `e7c46ea7…8a88`, `9d8597fb…d1a1`, `7d0f50e3…da39` (unchanged) | same |

- `git diff | sha256sum` against `44b3de4` = `cca4433e129d044cdc0b2e38358db62907d85e643e3f977e2179f59146bd3e21` (5 files changed, 1906 insertions(+), 250 deletions(-)).
- Tracked-file diff of the release commit against its new base `origin/master` (`.gitignore` is taken unchanged from upstream, so it does not appear): `git diff origin/master -- .env.example README.md SECURITY.md composer.json src/FarazSMS.php | sha256sum` = `7cd34c6a31f74a1fc15c860766b885b8063821ce124c38d1bcc8110606b80bd8`; `--shortstat` = 5 files changed, 1907 insertions(+), 251 deletions(-); the `composer.json` diff alone hashes to `3f649c3c1073209c4f161c9dab17f95ea4f6b419af4f9665b851c743453be2b5`.
- Rebase note: replaying the feature commit onto `origin/master` left `composer.json` at upstream's `">=8.1"` (the feature commit itself had not changed that line relative to `44b3de4`); the line was set back to `">=8.2"` and the feature commit amended before the push. `composer validate --no-check-publish --no-check-lock` reports `./composer.json is valid`. The whole release diff against `origin/master` touches 15 files: the 5 tracked files above plus new `src/IppanelSMS.php` (338 lines), `tests/FarazSMSTest.php` (3908 lines), `tests/FarazSMSLiveTest.php` (202 lines) and the 7 files of this OpenSpec folder.

The release commit therefore carries the post-G8 snapshot, the reworded `getSMSStatus()` test comment, the doc/docblock version strings above and the updated OpenSpec folder. T11.5 results (PR, merge commit, tag, release URL) are recorded in `tasks.md` T11.5.

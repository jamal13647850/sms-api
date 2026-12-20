# Faraz SMS (IranPayamak) Web Service — Contract Extract

Reference for the `update-farazsms-gateway` change. Captured 2026-12-20 from public vendor documentation only. **No account, credential or vendor sample login body is reproduced here.**

## Sources

| Source | Location | Notes |
|---|---|---|
| LLM-friendly docs | `https://panel.iranpayamak.com/web-service-llms.txt` (G0 correction: the live path has no slash before `llms.txt`, see addendum S3; earlier drafts of this file wrote `/web-service/llms.txt`. Local snapshot: `/tmp/farazsms-docs-20261220/web-service-llms.txt`, 30,561 bytes, vendor Last-Modified 18 Dec 2026) | Prose + request examples + response schema names |
| Embedded OpenAPI 3.1.0 | `https://panel.iranpayamak.com/web-service/docs` SPA; the spec is embedded in the lazy JS chunk `assets/index--hJQOfDR-acbb2f32.js` (hashed name may change on redeploy) | `info.title: "مستندات وب‌سرویس پیامک"`, `info.version: 1.0.0`, `servers[0].url: https://api.iranpayamak.com` ("FarazSMS API"); 57 paths, 31 schemas |

Retrieval: public pages, unauthenticated. The OpenAPI document is the schema source of truth; `llms.txt` is used for examples and prose. Conflicts are listed at the end and are resolved by the documentation gate (tasks.md, Gate G0).

## Global conventions

- **Base URL:** `https://api.iranpayamak.com`. All paths below are relative to it.
- **Auth:** header `Api-Key: <ACCESS_KEY>` (exact header name; OpenAPI scheme `apikey-header-Api-Key`: `type: apiKey, in: header, name: Api-Key`). The key is created in the panel: «خدمات و وب‌سرویس» → «لیست کلیدهای دسترسی». A second scheme `bearer` exists only for `/ws/v1/lines/accessible`, `/ws/v1/auth/logout`, `/ws/v1/orders/pay`; every endpoint used by this plan uses `Api-Key`.
- **Content type:** request `Content-Type: application/json`; optional `Accept: application/json`.
- **Locales:** amounts in Toman; dates/times in Tehran local time; mobile numbers match `^09\d{9}$` with English digits.
- **Success envelope** (OpenAPI `ApiResult*`): `{ "status": "success", "data": <T|null>, "message": string|null }` — all three keys present. `SendResult` = `{ id: int, type: string, status: string, metadata: object|null, schedule: string|null }`.
- **Error envelope:** `{ "status": "error", "data": null|<object>, "message": string|null }`. Example 401: `{"status":"error","data":null,"message":"Unauthorized"}`. Example 422: `{"status":"error","message":"The bank card id field is required.","data":{"bank_card_id":["The bank card id field is required."]}}`. The HTTP status carries the error class; `message` is sometimes empty.
- **Paged payload** (`data` of paged results): `{ current_page, data: [...], per_page, total, last_page, from: int|null, to: int|null }`.
- **`Idempotency-Key` header (optional):** pattern `^[A-Za-z0-9._:-]{8,128}$`. A retry with the same key within 24 hours returns the first response and is not charged again. Documented on: `sms/simple`, `sms/keywords`, `sms/peer-to-peer`, `sms/simple-file`, `sms/peer-to-peer-file`, `sms/bank`, `sms/bulk/send`, `sms/pattern`, `voice/send`, `voice-otp/send`. **Not** documented on `account/balance`, `sms/calculate-cost`, `phone_book_data`.
- **Pattern `warnings` (optional, top level):** `[ { code, message, remedy, suggested_lines: [string] } ]`, e.g. `code: "service_pattern_on_non_service_line"`. `status` stays `"success"`. Rolling out — parse only if present and non-empty; never require.
- **Documented error reasons:** only `/ws/v1/voice-otp/send` lists 400/409/422/429/503 with `data.reason` ∈ `insufficient_balance`, `duplicate_in_progress`, `rate_limited`, `provider_unavailable`, `queue_unavailable`. SMS endpoints document only `200` (and `401` for balance). See "Unknowns".

## Endpoints in scope

### 1. `POST /ws/v1/sms/simple` — plain SMS to a recipient list

- Request body (operation schema): `text: string`, `line_number: string`, `number_format: "persian"|"english"`, `schedule: string|null`, `recipients: array (minItems 1)` of `^09\d{9}$`, `selectedPhoneBooks: [{id: int, offset?: int, limit?: int}]`. Required: `text, line_number, number_format`. Prose: exactly one of `recipients` or `selectedPhoneBooks`.
- Examples: `to_numbers` → `{"text":"…","recipients":["09120000000","09120000002"],"line_number":"90008361","number_format":"english"}`; `to_phonebook` → `{"text":"…","selectedPhoneBooks":[{"id":123},{"id":456,"offset":0,"limit":1000}],"line_number":"90008361","number_format":"english"}`.
- Optional header `Idempotency-Key`. Response 200: `ApiResultNumber` → `data: SendResult`. Max recipients per call: **not documented**.
- Discrepancy: `llms.txt` titles this "Send Simple SMS from Phonebook" and lists only `selectedPhoneBooks` in the parameter list (its own description says at least one of `recipients` or `selectedPhoneBooks` must be used). See Conflict C2.

### 2. `POST /ws/v1/sms/pattern` — pattern (template) send

- Body: `code: string` (pattern code, e.g. `"SJ3FgPrE0C"`), `attributes: object<string,string>` (e.g. `{"var1":"1","var2":"2"}`; DTO also allows an array of objects), `recipient: string` (single, `"Like: 09120000000"`), `line_number: string` (`^[0-9]+$`), `number_format: "persian"|"english"`, `schedule: string(date-time)|null` (may be null for patterns). Required: `code, line_number, recipient, number_format`.
- Optional header `Idempotency-Key`. Response 200: `ApiResultNumber` → `SendResult`; optional top-level `warnings`.
- Note: one recipient per call. `number_format` replaces digits inside the final message text with English or Persian digit characters.

### 3. `POST /ws/v1/sms/keywords` — text with `%var%` placeholders (not used by this plan)

- Body: `text: string` (min length 3; variables as `%var%`), `recipients: array (minItems 1)` of `{ mobile: ^09\d{9}$, ...additionalProperties: string }`, `line_number: string`, `number_format`, `schedule: string|null`. Required: `text, recipients, line_number, number_format`. Example: `{"text":"سلام %name% کد شما %code% است","recipients":[{"mobile":"09120000000","name":"علی","code":"1234"}],"line_number":"90008361","number_format":"english"}`.
- Not chosen for plain `sendSMS` because `%` in arbitrary message text could be read as a placeholder and the minimum text length is unverified for this driver.

### 4. `POST /ws/v1/sms/peer-to-peer` — different messages per recipient group

- Body: `peers: array (minItems 1, maxItems 1000)` of `{ text: string, recipients: array (minItems 1) of ^09\d{9}$, selectedPhoneBooks?: [{id: int, offset: int|null, limit: int|null}] }` (each peer must have at least one of `recipients` or `selectedPhoneBooks`), `line_number: string`, `number_format`, `schedule: string|null`. Required: `peers, line_number, number_format`.
- Each peer generates a separate send request record. Optional header `Idempotency-Key`.
- Response 200: `ApiResultNumberArray` → `data: array<SendResult|string>` — a rejected item may be an error **string** instead of an object.
- Example: `{"peers":[{"text":"سلام علی","recipients":["09120000000"]},{"text":"سلام رضا","recipients":["09120000002"]}],"line_number":"90008361","number_format":"english"}`.

### 5. `GET /ws/v1/account/balance`

- No parameters. Response 200: `ApiResultCustom` with example `{"status":"success","message":null,"data":{"balanceAmount":5000,"balanceCount":25,"details":[{"count":25,"rate":200,"amount":5000}]}}`.
- `data`: `balanceAmount: int` (موجودی تومانی — balance in Toman), `balanceCount: int` (number of SMS units), `details: [{count: int, rate: int, amount: int}]`.
- Also documents `401 Unauthorized` with the standard error envelope.

### 6. `GET /ws/v1/inbox`

- Query: `page: int (min 1, default 1)`, `limit: int (min 1, default 10)`. Max limit not documented.
- Response 200: `ApiResultPagedInbox` → `data: { current_page, data: [ { from: ^09\d{9}$, to: string (line), text: string, recievedAt: date-time } ], per_page, total, last_page, from, to }`. `recievedAt` is spelled that way by the vendor (typo preserved in the spec).

### 7. `GET /ws/v1/send_request/{send_request_id}/items`

- Path: `send_request_id` = the `SendResult.id` returned by a send call.
- Query: `search`, `status` ∈ `not-started | in-queue | sent | send-failure | delivered | delivery-failure | delivery-undetermined | system-error | blacklist`, `vote` (interactive-call only), `page`, `limit`.
- Per-item extras when `status = delivery-undetermined`: `delivery_check_reason` ∈ `deadline_reached | provider_unreachable | provider_error | not_found | provider_expired | stale_sweep | null`, plus `status_text`.
- Response 200: spec references `ApiResultPagedPhonebook` (copy-paste artefact; see Conflict C4 and Unknowns). Paged structure is assumed.
- Related: `GET /ws/v1/send_request` (filters `search`, `status` ∈ `init | pending-approval | insufficient-balance | cancelled | rejected | in-queue | sent`, `line_id`, `page`, `limit`) and `GET /ws/v1/send_request/{id}` (top-level request status). Not used by `getSMSStatus()` in this plan.

### 8. `POST /ws/v1/phone_book_data` — add contact

- Request example: `{"phone_book_id":33,"phone_book_data_id":1,"prefix":"man","mobile":"09123456781","name":"test name","attributes":[{"attribute_id":5,"value":"1378/01/24"},{"attribute_id":8,"value":"Tehran"}]}`.
- `prefix` vocabulary (from `GET /ws/v1/phone_book_data` records): `man | woman | co | org | null`. Attributes are defined per phonebook via `/ws/v1/phone_book_attribute`; `attributes[]` items are `{attribute_id: int, value: string|number}`.
- Operation schema is empty in the embedded spec; `Accept` is listed as a required header parameter. Response schema: **not documented** (Conflict C5). `Idempotency-Key` is not documented for this endpoint.
- Related: `POST /ws/v1/phone_book_data/bulk-upsert` (max 500 contacts per request per llms.txt), `POST /ws/v1/phone_book_data/excel-upsert`, `DELETE /ws/v1/phone_book_data/{id}`.

### 9. `POST /ws/v1/sms/calculate-cost` — cost estimate (in scope since owner Q9, 2026-12-20; helper `calculateCost()`)

- Security (OpenAPI): `apikey-header-Api-Key`. Only `401` is documented; no success example; response schema **not documented** (Conflict C8).
- Body (required): `text: string`, `receiver_count: integer`, `line_number: string`, `number_format` enum `english | persian`. Description mentions "Simple | Sample | PostalCode | Pattern"; costs are expressed in Toman.
- `Idempotency-Key` is **not** listed for this endpoint.
- Plan (`design.md` §12): send exactly those four body keys; `line_number` / `number_format` default to the instance values; validate locally; on 2xx + `status: "success"` return `data` verbatim in `resultData` because no success schema exists. Gate G0 re-checks items 3, 8, 8a.
- Out-of-scope siblings: `POST /ws/v1/sms/calculate-cost/peer-to-peer`, `POST /ws/v1/sms/voice/calculate-cost`, postal-line costing.

### 9a. `GET /ws/v1/lines/accessible` — accessible lines list (in scope since owner Q9, 2026-12-20; helper `getLines()`)

- Query (optional): `search` (string), `is_dedicated` (boolean, sent as `1`/`0`).
- Security (OpenAPI): `bearer` only — conflicts with llms.txt which says the `Api-Key` header is required for the web service (Conflict C6). The plan sends `Api-Key` like every other endpoint; G0 checks whether the live docs/examples confirm it.
- Response 200: schema `{ type: object, properties: {} }` — empty, so the `data` shape is **undocumented** (Conflict C8).
- `Idempotency-Key` is **not** listed for this endpoint.
- Plan (`design.md` §12): send `search` only when non-empty after trimming and `is_dedicated` only when not null (`'1'`/`'0'`); on 2xx + `status: "success"` return `data` verbatim in `resultData`. Gate G0 re-checks items 3, 7, 8, 8a.

## Conflicts and stale artefacts found

| # | Conflict | Evidence | Handling in this plan |
|---|---|---|---|
| C1 | Stale DTO schemas: `SimpleRequestDto`, `KeywordRequestDto`, `PeerToPeerRequestDto`, `SelfSampleRequestDto` use `from`, `numberFormat` (camelCase) and other legacy field names, while every operation-level schema and example uses `line_number` and `number_format` | Embedded OpenAPI components vs paths | Use operation-level schemas (`line_number`, `number_format`); Gate G0 re-checks |
| C2 | `/sms/simple`: operation schema + `to_numbers` example include `recipients`; `llms.txt` parameter list lists only `selectedPhoneBooks` | Embedded OpenAPI vs llms.txt | Primary path uses `recipients`; peer-to-peer fallback implemented behind one constant; Gate G0 decides; live probe only if owner supplies a key |
| C3 | `/sms/keywords`: llms example shows flat `{mobile, name, code}` recipients; DTO shows `attributes` objects and `type` | llms.txt vs DTO | Endpoint not used by this plan |
| C4 | `send_request` / `send_request/{id}` / `send_request/{id}/items` responses reference `ApiResultPagedPhonebook` whose description says "phonebooks" | Embedded OpenAPI | Treat as paged envelope; `getSMSStatus()` returns `unknown` when structure is not the documented paged shape; Gate G0 checks |
| C5 | `POST /phone_book_data` response schema empty; request echoed in OpenAPI `data` example includes a `bank card id` field from another endpoint | Embedded OpenAPI | Any 2xx with `status:"success"` is success; `resultData` = vendor `data` verbatim; Gate G0 checks |
| C6 | `/ws/v1/lines/accessible`, `/ws/v1/auth/logout`, `/ws/v1/orders/pay` annotated `bearer` only, though a `bearer` login flow is not described in llms.txt | Embedded OpenAPI | `auth/logout` and `orders/pay` are not used. `/ws/v1/lines/accessible` **is used** by the Q9 helper `getLines()`: the driver sends the `Api-Key` header like every other call; Gate G0 checks whether `Api-Key` is accepted (if positive evidence says it is not, `getLines()` is documented as best-effort/unverified and no bearer flow is invented) |
| C7 | `llms.txt` includes a vendor sample login request containing a password-like value | llms.txt | Never copied into code, tests, docs or artifacts |
| C8 | No success-response schema published for `POST /ws/v1/sms/calculate-cost` (only 401) or `GET /ws/v1/lines/accessible` (200 schema has empty `properties`) | Embedded OpenAPI | Helpers `calculateCost()` / `getLines()` return the vendor `data` value verbatim in `resultData` on any 2xx `status: "success"`; local validation and the standard error table still apply; Gate G0 checks for a newer schema |

## Unknowns (not documented anywhere in vendor sources)

- Error-code table beyond the `voice-otp` reasons; rate limits; maximum recipients per `simple` / `keywords` call (peer-to-peer is documented as max 1000 peers); maximum message length; maximum `limit` for paged endpoints; exact success HTTP status for `POST /phone_book_data` (assume 200 or 201); whether `Idempotency-Key` is honoured on endpoints where it is not documented (we only send it where documented); whether `schedule` must be omitted or may be `null` for patterns (schema allows `null`; plan omits it).

## Legacy ippanel endpoints (reference only, for `IppanelSMS`)

- `https://ippanel.com/services.jspd` (form POST, `op=send|credit|…`, `uname`, `pass`, `from`, `to`, `msg`, `message`)
- `https://ippanel.com/patterns/pattern` (query string `username`, `password`, `pid`, `fnum`, `tnum`, `p1`, `v1`, …)
- Not affiliated with Faraz SMS (زرین ارتباطات آسیا). Kept only as deprecated legacy code.

# FarazSMS / IranPayamak API contract — G0 live verification addendum (2026-12-20)

Dated addendum to `references/api-contract-2026-12-20.md` (the snapshot is **not** overwritten). Written from the Gate G0 report by Researchy (independent read-only researcher), which fetched the vendor's public documentation anonymously on 2026-12-20 between 15:39 and 15:45 Asia/Tehran. No account, credential or vendor contact was used; no repository file was changed by G0.

## 1. Sources actually read

| # | Source | Notes |
|---|---|---|
| S1 | `https://panel.iranpayamak.com/web-service/docs` | SPA (build `b2831af2`). Its lazy chunk `assets/index-DC3zlGhA-b2831af2.js` embeds the OpenAPI 3.1.0 document: 57 paths, 65 operations, 31 schemas. Extracted copy: `/tmp/g0-live/spec-live.json`. **No operation declares an `operationId`**, so every citation below is `METHOD path`. |
| S2 | `assets/samples-CRdSM4_V-b2831af2.js` | Vendor sample-code generator behind the docs page. |
| S3 | `https://panel.iranpayamak.com/web-service-llms.txt` | Real path has no slash after `web-service`. Byte-identical to the snapshot copy (sha256 `f4389696…`). |
| S4 | Snapshot used for the plan | `/tmp/farazsms-docs-20261220/spec-extract.json`. Live OpenAPI (S1) is semantically identical to it: **0 differences**. |

All in-scope operations accept and return `application/json` only.

## 2. Verdict

**PASS WITH DEVIATIONS.** Every in-scope operation exists with the planned method and path; no deviation blocks implementation. Items that could not be verified from public documentation are listed in §5 and are handled defensively in code.

## 3. Confirmed contract (answers to G0 items 1–10)

1. **Base URL / prefix:** base `https://api.iranpayamak.com` ("FarazSMS API"); every path starts with `/ws/v1/`.
2. **Auth and envelope:** security scheme `apikey-header-Api-Key` = `{type: apiKey, in: header, name: "Api-Key"}`, applied globally. `ApiResult*` = `{status: enum["success","error"], data: T, message: string}`, all three required. Documented 401 body: `{"status":"error","data":null,"message":"Unauthorized"}`. `Accept` header is optional (`required: false`, example `application/json`) on every in-scope operation **except** `POST /ws/v1/phone_book_data` (see C5).
3. **Endpoints used by T5–T7b (item 3):** all confirmed — see §4 for the per-endpoint shape notes.
4. **C2 — `recipients` on `POST /ws/v1/sms/simple` (item 4): CONFIRMED.** Body: `text:string`, `selectedPhoneBooks?:[{id:int*,offset?,limit?}]`, `line_number:string`, `number_format:enum["english","persian"]`, `schedule:string|null`, `recipients?:string[] minItems 1, items ^09\d{9}$`; required `[text, line_number, number_format]`; description "exactly one of recipients or selectedPhoneBooks". Vendor example `to_numbers`: `{"text":"…","recipients":["09120000000","09120000002"],"line_number":"90008361","number_format":"english"}`. 200 → `ApiResultNumber`. (llms.txt lines 172–187 are stale on this point.) **Decision: `PLAIN_SEND_MODE = 'simple'`**; the `peer-to-peer` path stays implemented behind the constant as fallback.
5. **C4 — `GET /ws/v1/send_request/{send_request_id}/items` (item 5): DEVIATION C4**, see §4. Keep defensive parsing.
6. **C5 — `POST /ws/v1/phone_book_data` (item 6): DEVIATION C5**, see §4.
7. **C6 — bearer vs Api-Key (item 7): DEVIATION C6**, see §4.
8. **Idempotency (item 8):** header `Idempotency-Key`, `in: header`, `required: false`. Accepted on exactly ten operations: `POST /ws/v1/sms/simple`, `/sms/simple-file`, `/sms/keywords`, `/sms/pattern`, `/sms/bank`, `/sms/peer-to-peer`, `/sms/peer-to-peer-file`, `/sms/bulk/send`, `/sms/voice/send`, `POST /ws/v1/voice-otp/send`. Confirmed **absent** on balance, inbox, items, `GET` and `POST /phone_book_data`, `calculate-cost` and `lines/accessible` → never sent on those. Regex `^[A-Za-z0-9._:-]{8,128}$` is machine-declared only on `voice-otp/send`; on simple/pattern/peer-to-peer the parameter schema is plain `{type:"string"}` (example `a1b2c3d4-0000-1111-2222-abcdef123456`) while the prose states 8–128 characters from letters, digits and `._:-`. The 24-hour replay description is written on pattern, peer-to-peer and other operations but is **not restated** on `sms/simple`.
8a. **Response shapes (item 8a):** `POST /ws/v1/sms/calculate-cost` publishes only a 401 response (inline `{status, message, data:null}`); no success schema. `GET /ws/v1/lines/accessible` documents 200 with an empty schema (`properties: {}`). Toman: llms.txt line 17 "Amounts/costs are in Toman unless the endpoint says otherwise"; balance `amount` is described as «موجودی تومانی». `number_format` enums: calculate-cost/simple `["english","persian"]`; pattern/peer-to-peer `["persian","english"]`.
9. **`warnings` and statuses (item 9):** `warnings` is documented only on `POST /ws/v1/sms/pattern`: the response keeps `status: "success"` and gains an optional top-level `warnings` array `[{"code":"service_pattern_on_non_service_line","message":"…","remedy":"…","suggested_lines":["3000505","90008361"]}]`, absent when nothing to warn; it is not part of any schema. On `sms/simple` it is **unverified** (passthrough of an unexpected array is harmless). `data.reason` values in the whole spec appear only on `voice-otp/send` (400 `insufficient_balance`, 409 `duplicate_in_progress`, 429 `rate_limited`, 503 `provider_unavailable` / `queue_unavailable`); simple/pattern/peer-to-peer list only 200 responses. SMS sends keep `data.reason` mapping as best-effort.
10. **Sandbox, limits, changes (item 10):** no sandbox, test mode or test key is published (the nearest is `POST /ws/v1/sms/sample`, "Send Sample SMS", which sends a real SMS to the key owner's mobile — out of scope). No rate limits are published. `peer-to-peer.peers` has `maxItems: 1000`; `simple.recipients` has `minItems: 1` and no maximum; in-scope `text` fields have no `maxLength`; inbox `limit` is documented as `default: 10` with no maximum; the typo `recievedAt` is confirmed in `InboxMessage` (required). No drift since the snapshot.

## 4. Deviations and decisions

### C2 — plain send endpoint (resolved)
`POST /ws/v1/sms/simple` takes `recipients` directly (see §3.4). `PLAIN_SEND_MODE = 'simple'`. The peer-to-peer body is also confirmed: `POST /ws/v1/sms/peer-to-peer` takes `peers` (array, `minItems 1`, `maxItems 1000`) of `{text: string, recipients?: string[] (minItems 1, ^09\d{9}$), selectedPhoneBooks?: […]}` (per peer required: `[text]`), plus top-level `line_number`, `number_format`, `schedule`; required `[peers, line_number, number_format]`; there is no top-level `text` or `recipients`. Its 200 is `ApiResultNumberArray` → `data: array<oneOf[SendResult, string]>`, where a string is the error text of a rejected peer. The planned `peers[]` payload and `SendResult|string` mapping in D7 match the vendor schema.

### C3 — pattern request `attributes` (resolved by vendor example)
`POST /ws/v1/sms/pattern` confirmed. Schema `PatternSendRequestDto`: `code:string`, `recipient:string`, `attributes:{type:"array", items:{type:"object", additionalProperties:{type:"string"}}}`, `line_number:string` (pattern `^[0-9]+$`), `number_format:enum["persian","english"]`, `schedule:string (date-time)` with the note "Maybe it must be null for patterns"; required `[code, line_number, recipient, number_format]`. The vendor example sends attributes as a keyed JSON object: `{"code":"SJ3FgPrE0C","attributes":{"var1":"1","var2":"2"},"recipient":"09120000000","line_number":"50002178584000","number_format":"english"}`. **Decision:** follow the example — send `attributes` as a JSON object with string values; always send `line_number` and `number_format`; never send `schedule`. Whether the server accepts the object form at runtime is listed in §5.

### C4 — `GET /ws/v1/send_request/{send_request_id}/items` response schema is stale
Path parameter `send_request_id:string` (example `"407328"`); query `search?`, `status?`, `vote?`, `page?`, `limit?`. The documented 200 is `$ref ApiResultPagedPhonebook` (phonebook objects `{id,title,records,attributes}` — a stale copy-paste); no schema declares the item fields. Prose vocabulary: `status` ∈ `not-started | in-queue | sent | send-failure | delivered | delivery-failure | delivery-undetermined | system-error | blacklist`; `delivery-undetermined` items also carry `delivery_check_reason` ∈ `deadline_reached | provider_unreachable | provider_error | not_found | provider_expired | stale_sweep | null` and `status_text`; interactive-call items also carry `answered`, `vote` (0–9|null), `duration_seconds` (int|null). **Decision:** parse defensively — require only the paged envelope and a string `status` per item; anything else → `'unknown'`.

### C5 — `POST /ws/v1/phone_book_data`: `Accept` required, empty schemas, `phone_book_data_id` undocumented
This is the only in-scope operation with `Accept` marked `required: true`. Request and 200 response schemas are empty objects (`{type:"object", properties:{}}`, `requestBody.required: true`). Vendor example: `{"phone_book_id":33,"phone_book_data_id":1,"prefix":"man","mobile":"09123456781","name":"test name","attributes":[{"attribute_id":5,"value":"1378/01/24"},{"attribute_id":8,"value":"Tehran"}]}`. `phone_book_data_id` is not documented anywhere (`PhonebookDataRecord`'s identifier is `id`). **Decision:** send the planned body plus `Accept: application/json`; never send `phone_book_data_id` (and reject it as an unknown key); treat any 2xx with `status:"success"` (even `data: null`) as success and return `data` verbatim; no `Idempotency-Key`.

### C6 — `GET /ws/v1/lines/accessible` is annotated `bearer` in OpenAPI
Its `security` is `[{"bearer":[]}]` — the only in-scope operation without the Api-Key scheme. Bearer-only operations in the whole spec: `POST /ws/v1/auth/logout`, `GET /ws/v1/lines/accessible`, `POST /ws/v1/orders/pay`; `voice-otp` accepts either. Contradicting evidence for Api-Key: llms.txt lines 87–90 say "Auth: Api-Key header required."; the panel UI renders `Api-Key: …`; the vendor sample generator (S2) emits `-H "Api-Key: …"` for every endpoint (zero Bearer/Authorization in the samples). There is no runtime evidence either way. **Decision:** `getLines()` keeps sending `Api-Key`, and is documented as best-effort / unverified; do not invent a bearer login flow. Query parameters: `search?` (string), `is_dedicated?` (`type: boolean`, example `"1"`), `Accept?`; 200 documents an empty object.

### 3g / 8a — helpers `calculateCost()` and `getLines()` have no success schema
Request contract of `POST /ws/v1/sms/calculate-cost` is confirmed: summary "Calculate Send SMS Cost", description "Simple | Sample | PostalCode | Pattern"; body `text:string`, `receiver_count:integer`, `line_number:string`, `number_format:enum["english","persian"]`, all required; example `{}`; no `Idempotency-Key`. Only 401 is published. A sibling `POST /ws/v1/sms/calculate-cost/peer-to-peer` exists (out of scope, also 401-only). **Decision:** unchanged — return the vendor `data` value verbatim; document Toman from the llms.txt convention; mark the success payload as unverified until a live call is possible (G7).

### 9 — `warnings` and `data.reason` scope
`warnings` is documented for `/sms/pattern` only; `/sms/simple` passthrough is best-effort (the code accepts a non-empty top-level `warnings` array on any successful send and returns it verbatim; when absent the result has exactly three keys). `data.reason` mapping is documented only for `voice-otp/send`; on SMS errors it is applied opportunistically when present.

## 5. Open items (unverifiable without credentials; handled defensively)

- Runtime acceptance of `Api-Key` on `GET /ws/v1/lines/accessible` (C6).
- Runtime success payload of `POST /ws/v1/sms/calculate-cost` (unit taken as Toman from llms.txt).
- Runtime item fields of `GET /ws/v1/send_request/{id}/items` (C4).
- Whether the server accepts pattern `attributes` as a JSON object, and whether it accepts numeric-string keys such as `"1"`.
- Whether `warnings` ever appears on `/sms/simple`; whether `data.reason` appears on SMS endpoints; whether `Idempotency-Key` is honoured on `/sms/simple` and how non-ASCII or over-long keys are treated.
- Rate limits, maximum text length, maximum recipients on `/sms/simple`, maximum inbox `limit`.
- Success body and exact HTTP status of `POST /ws/v1/phone_book_data` beyond documented 200 + empty schema; meaning of `phone_book_data_id`.
- Existence of any sandbox/test mode or test key.

None of these blocks implementation. The G7 live smoke stays deferred until the owner obtains a test account or key.

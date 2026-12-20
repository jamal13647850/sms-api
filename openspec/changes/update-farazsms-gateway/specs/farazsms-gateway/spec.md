## ADDED Requirements

> No base `farazsms-gateway` spec exists under `openspec/specs/`; these requirements are the first capability spec for the official Faraz SMS driver. Source of contract facts: `openspec/changes/update-farazsms-gateway/references/api-contract-2026-12-20.md` and its G0 addendum `openspec/changes/update-farazsms-gateway/references/api-contract-2026-12-20-addendum.md`.
>
> G0 outcome notes (2026-12-20): `POST /ws/v1/sms/simple` accepts `recipients`, so `/sms/simple` is the primary plain-send endpoint and peer-to-peer is only the `PLAIN_SEND_MODE` fallback. `GET /ws/v1/lines/accessible` is annotated `bearer` in the vendor OpenAPI while the llms.txt requires `Api-Key` for the whole web service; `getLines()` therefore stays a best-effort helper that sends `Api-Key` (never a bearer token) and is unverified against a live account until G7. The vendor publishes no success schema for `/lines/accessible` or `/sms/calculate-cost`, hence the verbatim-`data` pass-through. `warnings` is passed through by the send methods only; helper success envelopes are exactly three keys.

### Requirement: FarazSMS targets the official Faraz SMS web service
The `jamal13647850\smsapi\FarazSMS` class SHALL communicate only with the official Faraz SMS (IranPayamak) REST/JSON web service at the default base URL `https://api.iranpayamak.com`, and SHALL NOT contain or reference `ippanel.com` endpoints, ippanel credentials, or ippanel result codes.

#### Scenario: Default base URL is the official host
- **WHEN** `FarazSMS` is constructed without a custom base URL
- **THEN** every request it builds SHALL have a URL starting with `https://api.iranpayamak.com/ws/v1/`

#### Scenario: No ippanel remnants in the official driver
- **WHEN** `src/FarazSMS.php` is inspected
- **THEN** it SHALL NOT contain the strings `ippanel.com`, `services.jspd`, `patterns/pattern`, `uname`, or `op=credit`

### Requirement: Legacy ippanel implementation is preserved as a deprecated class
The previous ippanel implementation SHALL be preserved verbatim in `src/IppanelSMS.php` as class `jamal13647850\smsapi\IppanelSMS`, documented as an unofficial legacy adapter for `ippanel.com`, marked `@deprecated`, with a removal target of 3.0.

#### Scenario: Legacy class keeps old behaviour
- **WHEN** `new IppanelSMS($username, $password, $from)` is constructed
- **THEN** it SHALL accept the same four constructor parameters `(username, password, from, ?url = null)` as the previous `FarazSMS`
- **AND** its methods SHALL behave identically to the previous implementation (same endpoints, form parameters and result parsing)

#### Scenario: Legacy class is clearly marked
- **WHEN** `src/IppanelSMS.php` is inspected
- **THEN** the class docblock SHALL state that it targets `ippanel.com`, is not affiliated with Faraz SMS (زرین ارتباطات آسیا), is deprecated, and will be removed in 4.0
- **AND** the class SHALL NOT trigger a runtime deprecation notice in its constructor

#### Scenario: README explains the migration
- **WHEN** a reader opens `README.md`
- **THEN** the documentation SHALL show, for existing ippanel users, replacing `FarazSMS` with `IppanelSMS`, and for official Faraz SMS users, the new constructor with API key and line number

### Requirement: Constructor accepts API key, line number and validated options
`FarazSMS` SHALL accept `__(#[SensitiveParameter] string $apiKey, string $lineNumber, string $baseUrl = 'https://api.iranpayamak.com', string $numberFormat = 'english', int $timeoutSeconds = 30)`, validate each argument, and throw `InvalidArgumentException` on invalid configuration without including the API key value in the exception message.

#### Scenario: Valid construction
- **WHEN** constructing with a printable non-whitespace API key, a line number of ASCII digits, base URL `https://api.iranpayamak.com`, number format `english`, and timeout `30`
- **THEN** construction SHALL succeed

#### Scenario: Invalid API key rejected
- **WHEN** the API key is empty, contains whitespace, or contains CR/LF or other control characters
- **THEN** the constructor SHALL throw `InvalidArgumentException`
- **AND** the exception message SHALL NOT contain the API key value

#### Scenario: Invalid line number rejected
- **WHEN** the line number is empty or contains any character outside `0-9`
- **THEN** the constructor SHALL throw `InvalidArgumentException`

#### Scenario: Base URL policy
- **WHEN** the base URL uses `https://` without userinfo, query or fragment
- **THEN** it SHALL be accepted with any trailing slash removed
- **WHEN** the base URL uses `http://` with a host other than `localhost`, `127.0.0.1` or `[::1]`, or uses another scheme, or contains userinfo, query or fragment
- **THEN** the constructor SHALL throw `InvalidArgumentException`

#### Scenario: Invalid format or timeout rejected
- **WHEN** the number format is not `english` or `persian`, or the timeout is outside 1..120 seconds
- **THEN** the constructor SHALL throw `InvalidArgumentException`

#### Scenario: API key is masked in debug output
- **WHEN** `var_dump()` or `print_r()` is applied to a `FarazSMS` instance
- **THEN** the API key SHALL be displayed as `***`

#### Scenario: API key cannot be extracted through serialization
- **WHEN** `serialize()` is called on a `FarazSMS` instance, or `unserialize()` is asked to create one
- **THEN** PHP SHALL throw `LogicException`
- **AND** the exception message SHALL NOT contain the API key

> Note: `__debugInfo()` only affects `var_dump()`/`print_r()`; `var_export()` and an `(array)` cast still reveal private properties. The class docblock, `README.md` and `SECURITY.md` state that an instance must never be exported, cast or persisted. This is a documented PHP language limitation, not a defect.

### Requirement: Every request authenticates with the Api-Key header
`FarazSMS` SHALL send the configured key only in the `Api-Key` request header (exact case), together with `Accept: application/json` and, for POST requests, `Content-Type: application/json`.

#### Scenario: Headers on a POST request
- **WHEN** any POST request is sent
- **THEN** the request headers SHALL include `Api-Key: <key>`, `Accept: application/json`, and `Content-Type: application/json`

#### Scenario: Headers on a GET request
- **WHEN** any GET request is sent
- **THEN** the request headers SHALL include `Api-Key: <key>` and `Accept: application/json`
- **AND** the URL SHALL NOT contain the API key or any credential parameter

#### Scenario: Key never leaked in outputs
- **WHEN** any method returns a success or error response array, or an error message is produced
- **THEN** `resultData` SHALL NOT contain the API key

### Requirement: Transport enforces TLS verification, no redirects and bounded timeouts
`FarazSMS` SHALL perform HTTP calls with its own cURL transport using verified TLS, disabled redirect following, a restricted protocol set, and bounded connect and total timeouts; these settings SHALL NOT be relaxable through constructor or method input.

#### Scenario: cURL options for an HTTPS base URL
- **WHEN** cURL options are built for a request to an `https://` base URL
- **THEN** `CURLOPT_SSL_VERIFYPEER` SHALL be `true`
- **AND** `CURLOPT_SSL_VERIFYHOST` SHALL be `2`
- **AND** `CURLOPT_FOLLOWLOCATION` SHALL be `false`
- **AND** `CURLOPT_RETURNTRANSFER` SHALL be `true`
- **AND** `CURLOPT_TIMEOUT` SHALL equal the configured timeout
- **AND** `CURLOPT_CONNECTTIMEOUT` SHALL equal `min(10, timeoutSeconds)`
- **AND** `CURLOPT_PROTOCOLS` SHALL be `CURLPROTO_HTTPS`

#### Scenario: Redirect response is not followed
- **WHEN** the server answers with HTTP 301, 302, 303, 307 or 308
- **THEN** the driver SHALL NOT issue a second request
- **AND** it SHALL return `status => false`, `resultCode` equal to the 3xx code, and a Persian message stating that an unexpected redirect stopped the request

#### Scenario: Transport failure
- **WHEN** cURL fails before any HTTP response is received (DNS, connect, TLS or timeout error)
- **THEN** the driver SHALL return `status => false`, `resultCode => -2`, and a Persian message followed by the cURL error text after it has been sanitised: C0, DEL and C1 control characters replaced by a space, occurrences of the configured API key (at least 4 characters) replaced by `***`, and the text truncated to 300 UTF-8 characters
- **AND** if nothing but control characters and whitespace remains, the message SHALL contain the generic text `cURL error <errno>` instead

#### Scenario: AbstractGateway is not modified
- **WHEN** the change diff is inspected
- **THEN** `src/AbstractGateway.php` SHALL be unchanged

### Requirement: Responses are normalised to the standard envelope with Persian errors
Every array-returning method SHALL return `['status' => bool, 'resultCode' => int, 'resultData' => mixed]`, classifying responses using the official envelope `{status: "success"|"error", data, message}` and mapping failures to the documented `resultCode` values and Persian messages.

#### Scenario: Success response
- **WHEN** the HTTP status is 2xx and the JSON body has `status` equal to `success` and a valid endpoint payload
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and the endpoint-specific `resultData`

#### Scenario: Empty body
- **WHEN** the HTTP response body is an empty string and the HTTP status is below 400 (in practice 2xx)
- **THEN** the driver SHALL return `status => false`, `resultCode => -5`, and the Persian message «پاسخ خالی از سرویس‌دهنده پیامک دریافت شد.»
- **AND** for HTTP status 3xx or 400 and above the HTTP-code rules below apply instead, never `-5`

#### Scenario: Invalid JSON
- **WHEN** the response body is not valid JSON and the HTTP status is below 400
- **THEN** the driver SHALL return `status => false`, `resultCode => -3`, and the Persian message «پاسخ سرویس‌دهنده پیامک JSON معتبر نیست.»
- **AND** for HTTP status 400 and above the HTTP-code rules below apply instead, never `-3`

#### Scenario: Invalid structure
- **WHEN** the JSON body is valid JSON received with an HTTP status below 400 but lacks a `status` string of `success` or `error`, or a 2xx success payload lacks the required fields for the called method
- **THEN** the driver SHALL return `status => false`, `resultCode => -4`, and the Persian message «ساختار پاسخ سرویس‌دهنده پیامک نامعتبر است.»
- **AND** for HTTP status 400 and above the HTTP-code rules below apply instead, never `-4`

#### Scenario: HTTP error statuses with unusable bodies still report the HTTP code
- **WHEN** the HTTP status is 400 or above and the body is empty, not JSON, or JSON without a valid envelope `status`
- **THEN** the driver SHALL return `status => false`, `resultCode` equal to the HTTP status code, and the generic Persian message for that HTTP status defined in design.md §6
- **AND** when the body is a valid error envelope, a specific Persian message for the status or a recognised `data.reason` SHALL be used, with the provider detail appended in parentheses (see the sanitisation scenario)

#### Scenario: Appended provider detail is sanitised
- **WHEN** an error message includes provider-supplied detail (envelope `message` or the joined 422 field messages) or a cURL transport error text
- **THEN** C0, DEL and C1 control characters SHALL be replaced by a space, occurrences of the configured API key (at least 4 characters) SHALL be replaced by `***`, and the result SHALL be truncated to 300 UTF-8 characters
- **AND** the detail is otherwise kept verbatim and is not HTML-escaped
- **AND** when a recognised `data.reason` is mapped, the fixed Persian explanation SHALL be returned without appended detail

#### Scenario: HTTP 401 Unauthorized
- **WHEN** the server answers HTTP 401 with `{"status":"error","data":null,"message":"Unauthorized"}`
- **THEN** the driver SHALL return `status => false`, `resultCode => 401`, and the Persian message «کلید دسترسی (Api-Key) نامعتبر یا غیرفعال است.»

#### Scenario: HTTP 422 validation error with field messages
- **WHEN** the server answers HTTP 422 with `{"status":"error","message":"The bank card id field is required.","data":{"bank_card_id":["The bank card id field is required."]}}`
- **THEN** the driver SHALL return `status => false`, `resultCode => 422`
- **AND** `resultData` SHALL be a Persian validation error message followed by at most five provider field messages joined with «؛ »
- **AND** the machine-readable `data.reason` key SHALL NOT be treated as a field message; when `reason` is not a recognised value and no field message is available, the envelope `message` SHALL be used as the appended detail (or no detail when `message` is empty)

#### Scenario: Error reason mapping
- **WHEN** an error body contains `data.reason` equal to `insufficient_balance`, `duplicate_in_progress`, `rate_limited`, `provider_unavailable` or `queue_unavailable`
- **THEN** `resultData` SHALL contain the corresponding Persian message defined in design.md §6
- **AND** `resultCode` SHALL be the HTTP status code
- **AND** when `data.reason` is an unrecognised value, the status-based Persian message SHALL be returned and the unrecognised reason string SHALL NOT appear in `resultData`

#### Scenario: HTTP 200 with error status
- **WHEN** the HTTP status is 200 but the JSON `status` is `error`
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian message that includes the provider `message` when it is a non-empty string

#### Scenario: 5xx error
- **WHEN** the server answers with any 5xx HTTP status
- **THEN** the driver SHALL return `status => false`, `resultCode` equal to the HTTP status code, and a Persian message stating that the provider is temporarily unavailable (whether the body is an error envelope, empty, or not JSON)
- **AND** the driver SHALL NOT retry the request automatically

### Requirement: sendSMS and sendOneSMSToMultiNumber send plain text through the official simple-send endpoint
`sendSMS(string|array $to, string $message, ?string $idempotencyKey = null)` and `sendOneSMSToMultiNumber(array $to, string $message, ?string $idempotencyKey = null)` SHALL send one plain message to one or more recipients using `POST /ws/v1/sms/simple` with `text`, `recipients`, `line_number` and `number_format`, and return the send request id as an integer in `resultData`.

#### Scenario: Single recipient
- **WHEN** calling `sendSMS('09123456789', 'سلام')`
- **THEN** the driver SHALL POST JSON `{"text":"سلام","recipients":["09123456789"],"line_number":"<line>","number_format":"english"}` to `<base>/ws/v1/sms/simple`
- **AND** `schedule` SHALL NOT be present in the body

#### Scenario: Multiple recipients and number normalisation
- **WHEN** calling `sendSMS(['+989123456789', '0912 345 6789'], 'متن')` or the equivalent comma-separated string
- **THEN** `recipients` SHALL contain each normalised number in `09xxxxxxxxx` form, in input order, without duplicates being removed

#### Scenario: Successful send returns the request id
- **WHEN** the response is HTTP 200 with `{"status":"success","data":{"id":12345,"type":"simple","status":"sent","metadata":null,"schedule":null},"message":null}`
- **THEN** the driver SHALL return `['status' => true, 'resultCode' => 0, 'resultData' => 12345]`

#### Scenario: Warnings are passed through without failing
- **WHEN** a successful send response contains a non-empty top-level `warnings` array
- **THEN** the returned array SHALL additionally contain `'warnings'` with the provider array verbatim
- **AND** `status` SHALL remain `true`
- **AND** the entries are provider-controlled text passed through unescaped and without a length limit; callers must escape and limit them before display or logging

#### Scenario: Invalid recipient or empty message
- **WHEN** any recipient is invalid after normalisation, the recipient list is empty, or the message is empty after trimming
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message naming the offending row index or the empty message
- **AND** no HTTP request SHALL be sent

#### Scenario: Peer-to-peer fallback mode
- **WHEN** the plain-send mode is set to the peer-to-peer fallback
- **THEN** the driver SHALL POST `{"peers":[{"text":"<message>","recipients":[...]}],"line_number":"<line>","number_format":"<format>"}` to `<base>/ws/v1/sms/peer-to-peer`
- **AND** it SHALL return the integer `id` of the single returned `SendResult`

### Requirement: sendSMSByPattern sends one pattern message per call
`sendSMSByPattern(string $to, string $message, int|string $bodyId, array $parameters, ?string $idempotencyKey = null)` SHALL send the pattern identified by `$bodyId` to the single recipient `$to` using `POST /ws/v1/sms/pattern`, ignoring `$message`.

#### Scenario: Pattern request shape
- **WHEN** calling `sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['var1' => 1, 'var2' => 'علی'])`
- **THEN** the driver SHALL POST JSON to `<base>/ws/v1/sms/pattern` with `code` as string `"SJ3FgPrE0C"`, `recipient` `"09120000000"`, `attributes` as the JSON object `{"var1":"1","var2":"علی"}`, `line_number`, and `number_format`
- **AND** `attributes` SHALL be JSON-encoded as an object, not an array

#### Scenario: Empty attributes are omitted
- **WHEN** `$parameters` is an empty array
- **THEN** the body SHALL NOT contain an `attributes` key

#### Scenario: Invalid pattern parameters
- **WHEN** `$parameters` is a non-empty list as defined by `array_is_list()` (for example `[1, 2]`, `['a', 'b']` or `['0' => 'a', '1' => 'b']`), contains a non-scalar value, has an empty key (after trimming), or has two keys that become identical after trimming; or `$bodyId` is empty after trimming; or `$to` is not a valid number
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message
- **AND** no HTTP request SHALL be sent

#### Scenario: Numeric keys stay a JSON object
- **WHEN** `$parameters` is a non-list array whose keys are integers, such as `['1' => 'a', '2' => 'b']` (PHP keys 1 and 2) or `[' 0 ' => 'a']`
- **THEN** the keys SHALL be treated as pattern variable names and `attributes` SHALL be sent as a JSON object (`{"1":"a","2":"b"}`, `{"0":"a"}`), never as a JSON array

#### Scenario: Pattern warnings
- **WHEN** the pattern response has `status: "success"` and a top-level `warnings` array such as `[{"code":"service_pattern_on_non_service_line","message":"…","remedy":"…","suggested_lines":["3000505"]}]`
- **THEN** the returned array SHALL include `'warnings'` verbatim and `status => true`, `resultCode => 0`, `resultData => (int) data.id`

### Requirement: sendMultiSMSToMultiNumber sends different messages in one peer-to-peer call
`sendMultiSMSToMultiNumber(array $msNum, ?string $idempotencyKey = null)` SHALL accept the legacy map `[number => message]` and send one `POST /ws/v1/sms/peer-to-peer` request with one peer per entry, returning per-peer results.

#### Scenario: Request mapping
- **WHEN** calling `sendMultiSMSToMultiNumber(['09120000000' => 'سلام علی', '09120000002' => 'سلام رضا'])`
- **THEN** the driver SHALL POST JSON with `peers` equal to `[{"text":"سلام علی","recipients":["09120000000"]},{"text":"سلام رضا","recipients":["09120000002"]}]`, `line_number`, and `number_format`

#### Scenario: All peers accepted
- **WHEN** the response `data` is `[{"id":11,"type":"peer-to-peer","status":"sent","metadata":null,"schedule":null},{"id":12,"type":"peer-to-peer","status":"sent","metadata":null,"schedule":null}]`
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and `resultData` equal to `[['status'=>true,'id'=>11,'message'=>null],['status'=>true,'id'=>12,'message'=>null]]`

#### Scenario: Partially rejected peers
- **WHEN** the response `data` is `[{"id":11,…},"شماره نامعتبر است"]`
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`
- **AND** `resultData[0]` SHALL be `['status' => true, 'id' => 11, 'message' => null]`
- **AND** `resultData[1]` SHALL be `['status' => false, 'id' => null, 'message' => 'شماره نامعتبر است']`
- **AND** the per-peer rejection strings are provider-controlled text kept verbatim (not escaped or length-limited); callers must escape and limit them before display or logging

#### Scenario: Unsupported input
- **WHEN** the map is empty, has more than 1000 entries, contains a message that is empty after trimming, or a key that is not a valid mobile number
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message
- **AND** no HTTP request SHALL be sent and no automatic chunking SHALL occur

#### Scenario: Mismatched response length
- **WHEN** the success response `data` is not a list with exactly one element per input peer
- **THEN** the driver SHALL return `status => false`, `resultCode => -4`

### Requirement: getCredit returns the Toman balance or zero
`getCredit(): int` SHALL call `GET /ws/v1/account/balance` and return the integer `data.balanceAmount` in Toman, or `0` on any failure.

#### Scenario: Successful balance retrieval
- **WHEN** the response is `{"status":"success","message":null,"data":{"balanceAmount":5000,"balanceCount":25,"details":[{"count":25,"rate":200,"amount":5000}]}}`
- **THEN** `getCredit()` SHALL return `5000`

#### Scenario: Failure returns zero
- **WHEN** the request fails with a transport error, HTTP 401, invalid JSON, or a response without a numeric `balanceAmount`
- **THEN** `getCredit()` SHALL return `0` and SHALL NOT throw

#### Scenario: No idempotency header on balance
- **WHEN** `getCredit()` performs its request
- **THEN** the request SHALL be a GET without `Idempotency-Key`

### Requirement: receiveSMS returns the paged inbox payload
`receiveSMS(int $page = 1, int $limit = 10): array` SHALL call `GET /ws/v1/inbox` with `page` and `limit` query parameters and return the provider paged `data` object verbatim in `resultData`.

#### Scenario: Default paging
- **WHEN** calling `receiveSMS()`
- **THEN** the driver SHALL GET `<base>/ws/v1/inbox?page=1&limit=10`

#### Scenario: Successful inbox response
- **WHEN** the response `data` is `{"current_page":1,"data":[{"from":"09120000000","to":"90008361","text":"سلام","recievedAt":"2026-12-20T10:00:00+03:30"}],"per_page":10,"total":1,"last_page":1,"from":1,"to":1}`
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and `resultData` equal to that object unchanged (including the `recievedAt` spelling)

#### Scenario: Invalid paging arguments
- **WHEN** `$page < 1` or `$limit < 1` or `$limit > 100`
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message
- **AND** no HTTP request SHALL be sent

#### Scenario: Malformed paged payload
- **WHEN** the success response `data` is not an array containing `current_page`, `data` (list), `last_page`, and `total`
- **THEN** the driver SHALL return `status => false`, `resultCode => -4`

### Requirement: getSMSStatus aggregates send-request items into a normalised status
`getSMSStatus($messageId): string` SHALL read `GET /ws/v1/send_request/{id}/items` for the send request id, page through all items (page size 100, at most 20 pages), and return one of `pending`, `sent`, `delivered`, `failed`, `unknown`.

#### Scenario: Invalid message id
- **WHEN** `$messageId` is not an integer or digit string matching `^[1-9][0-9]*$`
- **THEN** `getSMSStatus()` SHALL return `unknown` without any HTTP request

#### Scenario: Pending items
- **WHEN** any item has status `not-started` or `in-queue`
- **THEN** `getSMSStatus()` SHALL return `pending`

#### Scenario: All delivered
- **WHEN** there is at least one item and every item has status `delivered`
- **THEN** `getSMSStatus()` SHALL return `delivered`

#### Scenario: Sent but not final
- **WHEN** there is no pending item and at least one item has status `sent` or `delivered`, but not all are `delivered`
- **THEN** `getSMSStatus()` SHALL return `sent`

#### Scenario: All failed
- **WHEN** every item has a status in `send-failure`, `delivery-failure`, `system-error`, `blacklist`
- **THEN** `getSMSStatus()` SHALL return `failed`

#### Scenario: Indeterminate or undetermined items
- **WHEN** items exist but the rules above do not match, for example all items are `delivery-undetermined` or an item has an unknown status value
- **THEN** `getSMSStatus()` SHALL return `unknown`

#### Scenario: Pagination and truncation
- **WHEN** the first page reports `last_page` equal to 3
- **THEN** the driver SHALL request pages 2 and 3 with `limit=100` before aggregating
- **WHEN** `last_page` is greater than 20, or any request or response is invalid
- **THEN** `getSMSStatus()` SHALL return `unknown`

#### Scenario: Status lookup never throws and bounds its requests
- **WHEN** an unexpected runtime error occurs while a status is being determined (for example a transport seam throws), or every queued response is exhausted
- **THEN** `getSMSStatus()` SHALL return `unknown` instead of throwing
- **AND** one call SHALL make at most 20 sequential HTTP requests, each bounded by the configured timeout

### Requirement: addContact creates a phonebook contact
`addContact(array $contactInfo): array` SHALL validate the contact fields and send `POST /ws/v1/phone_book_data` with `phone_book_id`, normalised `mobile`, and the optional `name`, `prefix` and `attributes` fields.

#### Scenario: Valid contact
- **WHEN** calling `addContact(['phone_book_id' => 33, 'mobile' => '+989123456781', 'name' => 'علی', 'prefix' => 'man', 'attributes' => [['attribute_id' => 8, 'value' => 'Tehran']]])`
- **THEN** the driver SHALL POST JSON `{"phone_book_id":33,"mobile":"09123456781","name":"علی","prefix":"man","attributes":[{"attribute_id":8,"value":"Tehran"}]}` to `<base>/ws/v1/phone_book_data`
- **AND** no `Idempotency-Key` header SHALL be sent

#### Scenario: Successful creation
- **WHEN** the server answers HTTP 200 or 201 with an envelope whose `status` is `success`
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and `resultData` equal to the provider `data` value verbatim

#### Scenario: Invalid contact input
- **WHEN** `phone_book_id` is missing or not a positive integer, `mobile` is missing or invalid, `prefix` is not one of `man`, `woman`, `co`, `org`, `attributes` is not a list of `{attribute_id, value}` with positive integer `attribute_id` and scalar `value`, or an unknown key is present
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message naming the offending key
- **AND** no HTTP request SHALL be sent
- **AND** for an unknown key, the offending key is echoed in the message after C0/DEL/C1 control characters are replaced by a space, occurrences of the configured API key (at least 4 characters) are replaced by `***`, and the text is truncated to 50 UTF-8 characters

### Requirement: Write calls carry a valid Idempotency-Key
Each write method SHALL send an `Idempotency-Key` header matching `^[A-Za-z0-9._:-]{8,128}$`: a caller-supplied key when the optional parameter is given, otherwise a freshly generated UUID v4.

#### Scenario: Generated key
- **WHEN** `sendSMS`, `sendOneSMSToMultiNumber`, `sendSMSByPattern` or `sendMultiSMSToMultiNumber` is called without `$idempotencyKey`
- **THEN** the request SHALL include an `Idempotency-Key` header equal to a lower-case UUID v4 (36 characters, version nibble 4, variant bits `10`)

#### Scenario: Caller-supplied key
- **WHEN** the caller passes `$idempotencyKey` equal to `order-1234-retry-2`
- **THEN** the request SHALL use exactly that header value

#### Scenario: Invalid caller-supplied key
- **WHEN** the caller passes an `$idempotencyKey` that does not match `^[A-Za-z0-9._:-]{8,128}$`
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message
- **AND** no HTTP request SHALL be sent

#### Scenario: No idempotency header on reads, contact creation or helper calls
- **WHEN** `getCredit`, `receiveSMS`, `getSMSStatus`, `addContact`, `getLines` or `calculateCost` performs its request
- **THEN** the request SHALL NOT include an `Idempotency-Key` header

### Requirement: getLines lists accessible lines through the vendor endpoint
`getLines(?string $search = null, ?bool $isDedicated = null): array` SHALL be a public helper on `FarazSMS` (beyond the `Gateway` interface, so the `SMS` facade does not expose it) that sends `GET /ws/v1/lines/accessible` with the standard `Api-Key` header and returns the vendor `data` value verbatim in `resultData`. (Best-effort: the vendor annotates this endpoint `bearer`, so live acceptance is unverified until G7; the helper never sends a bearer token or credentials in the query.)

#### Scenario: Request without filters
- **WHEN** calling `getLines()` with no arguments
- **THEN** the driver SHALL send `GET <base>/ws/v1/lines/accessible` with no query string
- **AND** the request SHALL carry the `Api-Key` header and SHALL NOT carry an `Idempotency-Key` header

#### Scenario: Request with filters
- **WHEN** calling `getLines(' 0912 ', true)` or `getLines('', false)`
- **THEN** the query string SHALL be `search=0912&is_dedicated=1` in the first case (trimmed `search`, boolean as `1`/`0`)
- **AND** the query string SHALL be `is_dedicated=0` in the second case (empty or whitespace-only `search` is omitted)

#### Scenario: Successful response is passed through verbatim
- **WHEN** the server answers HTTP 2xx with a JSON envelope whose `status` is `success`
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and `resultData` equal to the envelope's `data` value verbatim (an array, object, string, number or `null` as received, without reshaping)

#### Scenario: Helper errors follow the standard error table
- **WHEN** the transport fails, the body is empty or not valid JSON, the envelope is invalid, the HTTP status is 3xx or 4xx/5xx, or a 2xx envelope has `status: "error"`
- **THEN** the driver SHALL return the same `status => false` envelope and Persian message that the standard response rules define for those cases

### Requirement: calculateCost estimates the cost of a simple message in Toman
`calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null): array` SHALL be a public helper on `FarazSMS` (beyond the `Gateway` interface) that validates its arguments locally and sends `POST /ws/v1/sms/calculate-cost`, returning the vendor `data` value verbatim in `resultData`.

#### Scenario: Request with instance defaults
- **WHEN** calling `calculateCost('سلام', 3)` on an instance constructed with line `3000500600` and format `english`
- **THEN** the driver SHALL POST JSON `{"text":"سلام","receiver_count":3,"line_number":"3000500600","number_format":"english"}` to `<base>/ws/v1/sms/calculate-cost`
- **AND** the request SHALL carry the `Api-Key` header, `Accept: application/json`, `Content-Type: application/json`, and SHALL NOT carry an `Idempotency-Key` header

#### Scenario: Request overrides
- **WHEN** calling `calculateCost('Hello', 1, '3000123456', 'persian')`
- **THEN** the body SHALL contain `"line_number":"3000123456"` and `"number_format":"persian"`

#### Scenario: Successful response is passed through verbatim
- **WHEN** the server answers HTTP 2xx with a JSON envelope whose `status` is `success`
- **THEN** the driver SHALL return `status => true`, `resultCode => 0`, and `resultData` equal to the envelope's `data` value verbatim (costs are in Toman as published by the vendor, without unit conversion)

#### Scenario: Local validation rejects bad arguments before any request
- **WHEN** `$text` is empty or whitespace-only
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and the Persian message `متن پیام نمی‌تواند خالی باشد.`
- **WHEN** `$receiverCount` is less than 1
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and the Persian message `تعداد گیرندگان باید حداقل ۱ باشد.`
- **WHEN** `$lineNumber` is given (or inherited from the instance) and does not match `^[0-9]+$`, or `$numberFormat` is given (or inherited) and is not `english` or `persian`
- **THEN** the driver SHALL return `status => false`, `resultCode => -1`, and a Persian validation message
- **AND** in every rejected case no HTTP request SHALL be sent

#### Scenario: Helper errors follow the standard error table
- **WHEN** the transport fails, the body is empty or not valid JSON, the envelope is invalid, the HTTP status is 3xx or 4xx/5xx, or a 2xx envelope has `status: "error"`
- **THEN** the driver SHALL return the same `status => false` envelope and Persian message that the standard response rules define for those cases

### Requirement: Driver is testable offline and live tests are opt-in
`FarazSMS` SHALL expose `protected` transport seams (`httpRequest`, `buildCurlOptions`, `plainSendMode`) so unit tests can run without network access or credentials, and the live test file SHALL be skipped unless explicitly enabled.

#### Scenario: Default unit run is offline
- **WHEN** running `vendor/bin/phpunit tests/FarazSMSTest.php`
- **THEN** the suite SHALL pass with no environment variables, no `.env` values, and no network connections

#### Scenario: Live tests skipped by default
- **WHEN** running PHPUnit without `FARAZSMS_LIVE=1` in the process environment (the project `.env` file is not loaded in that case)
- **THEN** every test in `tests/FarazSMSLiveTest.php` SHALL be marked skipped

#### Scenario: Live tests require complete configuration
- **WHEN** `FARAZSMS_LIVE=1` is set in the process environment but `FARAZSMS_API_KEY`, `FARAZSMS_LINE`, or `TEST_RECIPIENT_1` is missing from the environment and `.env`
- **THEN** the live tests SHALL be skipped rather than fail
- **AND** the optional `FARAZSMS_LIVE_PATTERN_CODE` and `FARAZSMS_LIVE_PHONE_BOOK_ID` gates SHALL only add the pattern-send and contact-creation tests when set

#### Scenario: No undeclared mbstring dependency
- **WHEN** `src/FarazSMS.php` and `composer.json` are inspected
- **THEN** `src/FarazSMS.php` SHALL NOT call any `mb_*` function (UTF-8 truncation uses PCRE with the `/u` modifier)
- **AND** `composer.json` `require` SHALL NOT list `ext-mbstring` and SHALL stay unchanged by this change (`php`, `ext-curl`, `ext-json`, `ext-soap`, `vlucas/phpdotenv`, as before)

#### Scenario: No real credentials in repository files
- **WHEN** `src/`, `tests/`, `README.md`, `.env.example` and `openspec/` are searched for credential-like values
- **THEN** only obvious placeholders (for example `dummy-key-for-unit-tests`, `your_faraz_api_key`, `'3000123456'`, `FARAZSMS_API_KEY=`) SHALL be present

### Requirement: Documentation and configuration describe the official driver
`README.md`, `.env.example`, `composer.json` keywords and source docblocks SHALL describe the official Faraz SMS driver consistently with the implemented constructor, endpoints and result semantics. `test.php` is a local, gitignored developer script (`.gitignore:2`; absent from `HEAD`): the working copy is updated for manual testing, but it is **not** force-added, **not** staged and **not** part of the release commit, so `README.md` is the authoritative user documentation.

#### Scenario: Environment example
- **WHEN** `.env.example` is inspected
- **THEN** it SHALL define `FARAZSMS_API_KEY=` and `FARAZSMS_LINE=` with a comment naming the official API and the panel Access Keys location
- **AND** it SHALL NOT define `FARAZSMS_USERNAME`, `FARAZSMS_PASSWORD` or `FARAZSMS_FROM`
- **AND** it SHALL NOT reference `ippanel.com` for FarazSMS
- **AND** `FARAZSMS_BASE_URL` SHALL appear only as a commented, optional entry marked as a convention passed by the application's own bootstrap code as the third constructor argument (never read automatically)

#### Scenario: README FarazSMS content
- **WHEN** the README FarazSMS sections are inspected
- **THEN** the constructor example SHALL be `new FarazSMS($apiKey, $lineNumber)` with the official base URL
- **AND** the credit example SHALL state that the returned value is in Toman
- **AND** the pattern example SHALL use a string pattern code and a keyed attributes array
- **AND** the error-code table SHALL include `-5` for an empty provider response
- **AND** no FarazSMS section SHALL show `ippanel.com`, username/password authentication, or a numeric ippanel pattern id

#### Scenario: Local example script (when present)
- **WHEN** the local, gitignored `test.php` is inspected on the developer machine
- **THEN** `$farazConfig` SHALL use the placeholder values `'api_key' => 'your_faraz_api_key'` and `'line' => '3000123456'` (digits only) and `testFarazSMS()` SHALL construct `new FarazSMS($config['api_key'], $config['line'])`
- **AND** `test.php` SHALL NOT appear in `git status` of the release commit (it is ignored and untracked)

#### Scenario: Composer keywords
- **WHEN** `composer.json` is inspected
- **THEN** `keywords` SHALL contain `iranpayamak` and still contain `farazsms`

### Requirement: Other gateways, the facade and shared infrastructure are unchanged
The change SHALL NOT modify `Gateway`, `AbstractGateway`, `SMS`, the other six gateways, or the existing test suite.

#### Scenario: Unchanged files
- **WHEN** the final diff is inspected
- **THEN** `src/AbstractGateway.php`, `src/Gateway.php`, `src/SMS.php`, `src/Elanak.php`, `src/FaraPayamak.php`, `src/MedianaSMS.php`, `src/Melipayamak.php`, `src/Payamito.php`, `src/SMSir.php`, `tests/MelipayamakTest.php` and `phpunit.xml` SHALL be unchanged

#### Scenario: Facade compatibility
- **WHEN** `new SMS(new FarazSMS($apiKey, $lineNumber))` is used
- **THEN** all eight facade methods SHALL forward to the driver with interface-compatible arguments and return the driver's results unchanged

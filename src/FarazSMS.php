<?php
declare(strict_types=1);

namespace jamal13647850\smsapi;

use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

/**
 * FarazSMS Gateway Implementation (official IranPayamak web service)
 *
 * Adapter for the official Faraz SMS web service, IranPayamak (https://api.iranpayamak.com).
 * All calls go to the REST endpoints under /ws/v1, authenticate with the `Api-Key` request
 * header and exchange JSON. Amounts (wallet balance, calculated cost) are denominated in
 * Toman and are returned exactly as sent by the vendor. The previous unofficial adapter has
 * been moved to {@see IppanelSMS} and is deprecated.
 *
 * Constructor:
 *   new FarazSMS(string $apiKey, string $lineNumber, string $baseUrl = 'https://api.iranpayamak.com',
 *                string $numberFormat = 'english', int $timeoutSeconds = 30)
 * The API key is masked as `***` in debug dumps (var_dump/print_r) and is never placed in
 * request URLs, result payloads, error messages, exceptions or logs, and is sent only in the
 * `Api-Key` header. Instances refuse serialize()/unserialize() with a LogicException. PHP's
 * var_export() and `(array)` cast still reveal private properties, so never var_export(),
 * cast or otherwise persist an instance. See SECURITY.md.
 *
 * Endpoints used (base URL + path):
 *  - POST /ws/v1/sms/simple                 plain send (PLAIN_SEND_MODE = 'simple')
 *  - POST /ws/v1/sms/peer-to-peer            per-recipient send; fallback plain send mode
 *  - POST /ws/v1/sms/pattern                 pattern send with keyed attributes
 *  - GET  /ws/v1/account/balance             wallet balance (Toman; balanceAmount)
 *  - GET  /ws/v1/inbox                       received messages (paged)
 *  - GET  /ws/v1/send_request/{id}/items     delivery status items of a send request (paged)
 *  - POST /ws/v1/phone_book_data             add a contact to a phone book
 *  - GET  /ws/v1/lines/accessible            helper getLines() — best effort, vendor schema unpublished
 *  - POST /ws/v1/sms/calculate-cost          helper calculateCost() — best effort, vendor schema unpublished
 *
 * Response format: every public method returns the library standard array
 * `['status' => bool, 'resultCode' => int, 'resultData' => mixed]`; successful send responses
 * may carry an extra `'warnings'` key copied verbatim from the vendor response. `resultData`
 * of the send methods is the vendor send request id (int), which is the id accepted by
 * getSMSStatus(). `warnings` entries and the per-peer rejection messages returned by
 * sendMultiSMSToMultiNumber() are provider-controlled text passed through verbatim (not
 * HTML-escaped or length-limited); callers must escape and limit them before display or logging.
 *
 * Result codes:
 *   0     success
 *  -5     empty response body (HTTP status below 400)
 *  -4     response envelope or endpoint payload has an invalid structure (HTTP status below 400)
 *  -3     response body is not valid JSON (HTTP status below 400)
 *  -2     transport (cURL) failure; the cURL error text is control-character stripped,
 *         API-key redacted and truncated to 300 characters
 *  -1     local validation failure, or provider `status: "error"` on HTTP 2xx, or a
 *         partially rejected multi-peer send (resultCode -1, resultData = per-peer entries)
 *  -     HTTP error status codes (3xx, 400, 401, 403, 404, 409, 422, 429, 5xx and any other
 *        status ≥ 400) are always returned as resultCode together with a Persian message,
 *        even when the body is empty, not JSON or not a valid envelope (the generic HTTP
 *        status message is used then); redirects are never followed and no request is ever
 *        retried automatically.
 *
 * Write operations on SMS endpoints accept an optional `?string $idempotencyKey` as their
 * last parameter; when omitted a lower-case UUID v4 is generated per call. Reads, addContact
 * and the two helpers never send an `Idempotency-Key` header.
 *
 * Request bodies, request headers (including the API key) and raw responses are never
 * written to output, logs or exceptions.
 *
 * @author Sayyed Jamal Ghasemi
 * @since 3.0.0
 * @see https://api.iranpayamak.com
 * @see IppanelSMS Legacy unofficial adapter (deprecated)
 */
class FarazSMS extends AbstractGateway
{
    /** Default base URL of the official IranPayamak web service. */
    public const DEFAULT_BASE_URL = 'https://api.iranpayamak.com';

    /** Plain send endpoint (used when PLAIN_SEND_MODE is 'simple'). */
    public const ENDPOINT_SMS_SIMPLE = '/ws/v1/sms/simple';

    /** Pattern send endpoint. */
    public const ENDPOINT_SMS_PATTERN = '/ws/v1/sms/pattern';

    /** Per-recipient (peer-to-peer) send endpoint. */
    public const ENDPOINT_SMS_PEER_TO_PEER = '/ws/v1/sms/peer-to-peer';

    /** Wallet balance endpoint (Toman). */
    public const ENDPOINT_BALANCE = '/ws/v1/account/balance';

    /** Incoming messages endpoint (paged). */
    public const ENDPOINT_INBOX = '/ws/v1/inbox';

    /** Send-request delivery items endpoint; sprintf() format taking the numeric request id. */
    public const ENDPOINT_SEND_REQUEST_ITEMS = '/ws/v1/send_request/%d/items';

    /** Phone book data endpoint (add contact). */
    public const ENDPOINT_PHONE_BOOK_DATA = '/ws/v1/phone_book_data';

    /** Accessible lines endpoint (helper getLines(); vendor success schema unpublished). */
    public const ENDPOINT_LINES_ACCESSIBLE = '/ws/v1/lines/accessible';

    /** Cost calculation endpoint (helper calculateCost(); vendor success schema unpublished). */
    public const ENDPOINT_SMS_CALCULATE_COST = '/ws/v1/sms/calculate-cost';

    /** Number format: Latin digits. */
    public const NUMBER_FORMAT_ENGLISH = 'english';

    /** Number format: Persian digits. */
    public const NUMBER_FORMAT_PERSIAN = 'persian';

    /** Allowed values for the number format. */
    public const NUMBER_FORMATS = ['english', 'persian'];

    /** Plain send mode: POST /ws/v1/sms/simple with a shared recipient list. */
    public const PLAIN_SEND_MODE_SIMPLE = 'simple';

    /** Plain send mode: POST /ws/v1/sms/peer-to-peer with one peer carrying all recipients. */
    public const PLAIN_SEND_MODE_PEER_TO_PEER = 'peer-to-peer';

    /** Plain send mode used by sendSMS()/sendOneSMSToMultiNumber(); subclasses may override plainSendMode(). */
    public const PLAIN_SEND_MODE = self::PLAIN_SEND_MODE_SIMPLE;

    /** Default request timeout in seconds (redeclared public for configuration visibility). */
    public const DEFAULT_TIMEOUT = 30;

    /** Maximum accepted timeout in seconds. */
    public const MAX_TIMEOUT = 120;

    /** Default page size of inbox requests. */
    public const DEFAULT_INBOX_LIMIT = 10;

    /** Maximum accepted page size of inbox requests. */
    public const MAX_INBOX_LIMIT = 100;

    /** Maximum number of peers accepted by sendMultiSMSToMultiNumber(). */
    public const MAX_PEER_COUNT = 1000;

    /** Page size used while reading send-request delivery items. */
    public const STATUS_PAGE_LIMIT = 100;

    /** Upper bound of item pages read by getSMSStatus(). */
    public const STATUS_MAX_PAGES = 20;

    /** User-Agent header sent with every request. */
    public const USER_AGENT = 'sms-api-farazsms/2.0';

    /** Allowed contact prefixes of the phone book endpoint. */
    public const PREFIXES = ['man', 'woman', 'co', 'org'];

    /** Item statuses that are not final (getSMSStatus). */
    private const PENDING_ITEM_STATUSES = ['not-started', 'in-queue'];

    /** Item statuses that mean the item was accepted for delivery without being delivered (getSMSStatus). */
    private const SENT_ITEM_STATUSES = ['sent', 'delivered'];

    /** Item statuses that count as a final failure (getSMSStatus). */
    private const FAILURE_ITEM_STATUSES = ['send-failure', 'delivery-failure', 'system-error', 'blacklist'];

    /**
     * Allowed Idempotency-Key values.
     *
     * The vendor documents the 24-hour replay window and the accepted key format in prose
     * (help centre and web-service guide); the OpenAPI descriptions of the SMS operations do
     * not restate the window or declare a key pattern, so the 8..128 character rule below is
     * a defensive local guard that follows the documented example values.
     */
    private const IDEMPOTENCY_KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/D';

    /** Normalised Iranian mobile number. */
    private const MOBILE_PATTERN = '/^09\d{9}$/D';

    /** Line number: digits only. */
    private const LINE_PATTERN = '/^[0-9]+$/D';

    /** Printable, non-whitespace ASCII characters (API key policy). */
    private const API_KEY_PATTERN = '/^[\x21-\x7E]+$/D';

    /** Maximum length of provider-supplied detail appended to error messages. */
    private const MAX_DETAIL_LENGTH = 300;

    /** Local validation: empty or whitespace-only message text. */
    private const ERR_EMPTY_MESSAGE = 'متن پیام نمی‌تواند خالی باشد.';

    /** Transport: empty response body. */
    private const ERR_EMPTY_BODY = 'پاسخ خالی از سرویس‌دهنده پیامک دریافت شد.';

    /** Envelope: response body is not valid JSON. */
    private const ERR_INVALID_JSON = 'پاسخ سرویس‌دهنده پیامک JSON معتبر نیست.';

    /** Envelope or endpoint payload: invalid structure. */
    private const ERR_INVALID_STRUCTURE = 'ساختار پاسخ سرویس‌دهنده پیامک نامعتبر است.';

    /** Transport: unexpected HTTP redirect (redirects are never followed). */
    private const ERR_REDIRECT = 'ریدایرکت غیرمنتظره از سوی سرویس‌دهنده پیامک؛ درخواست متوقف شد.';

    /** Envelope: provider rejected the request with status "error" on HTTP 2xx. */
    private const ERR_PROVIDER_REJECTED = 'سرویس‌دهنده پیامک درخواست را رد کرد';

    /** Transport: prefix of cURL error messages (the cURL error text is appended). */
    private const ERR_TRANSPORT_PREFIX = 'خطا در ارتباط با سرویس‌دهنده پیامک: ';

    /** Local: payload could not be encoded as JSON (for example invalid UTF-8 text). */
    private const ERR_JSON_ENCODE = 'پیام یا داده ارسالی قابل تبدیل به JSON معتبر نیست.';

    /** Local: offending recipient row (1-based). */
    private const ERR_RECIPIENT_ROW = 'شماره گیرنده در ردیف %d نامعتبر است.';

    /** Local: no recipient was supplied. */
    private const ERR_RECIPIENTS_REQUIRED = 'حداقل یک شماره گیرنده الزامی است.';

    /** Local: recipient number invalid (pattern send). */
    private const ERR_INVALID_RECIPIENT = 'شماره گیرنده نامعتبر است.';

    /** Local: pattern code is empty after trimming. */
    private const ERR_EMPTY_PATTERN_CODE = 'کد الگو نمی‌تواند خالی باشد.';

    /** Local: pattern attributes are not a keyed map of scalar values. */
    private const ERR_PATTERN_ATTRIBUTES = 'ویژگی‌های الگو باید آرایه‌ای کلیددار از نام متغیرها به مقادیر ساده (رشته، عدد یا بولین) باشد.';

    /** Local: Idempotency-Key does not match the accepted format. */
    private const ERR_INVALID_IDEMPOTENCY_KEY = 'کلید Idempotency-Key نامعتبر است؛ طول آن باید بین ۸ تا ۱۲۸ کاراکتر و شامل حروف لاتین، ارقام و نویسه‌های . _ : - باشد.';

    /** Local: sendMultiSMSToMultiNumber() received an empty map. */
    private const ERR_MULTI_EMPTY = 'حداقل یک پیام برای ارسال الزامی است.';

    /** Local: sendMultiSMSToMultiNumber() received more than MAX_PEER_COUNT entries. */
    private const ERR_MULTI_TOO_MANY = 'حداکثر ۱۰۰۰ پیام در هر درخواست مجاز است.';

    /** Local: message of the given row (1-based) is empty. */
    private const ERR_MULTI_ROW_MESSAGE = 'متن پیام در ردیف %d نمی‌تواند خالی باشد.';

    /** Local: inbox page number below 1. */
    private const ERR_INVALID_PAGE = 'شماره صفحه باید حداقل ۱ باشد.';

    /** Local: inbox page size outside 1..MAX_INBOX_LIMIT. */
    private const ERR_INVALID_LIMIT = 'تعداد آیتم‌های هر صفحه باید بین ۱ تا ۱۰۰ باشد.';

    /** Local: receiver count below 1 (calculateCost). */
    private const ERR_INVALID_RECEIVER_COUNT = 'تعداد گیرندگان باید حداقل ۱ باشد.';

    /** Local: line number is not digits only. */
    private const ERR_INVALID_LINE = 'شماره خط نامعتبر است؛ شماره خط باید فقط شامل ارقام 0 تا 9 باشد.';

    /** Local: number format is not english|persian. */
    private const ERR_INVALID_NUMBER_FORMAT = 'قالب شماره گیرندگان نامعتبر است؛ مقادیر مجاز: english یا persian.';

    /** Local: constructor timeout outside 1..MAX_TIMEOUT. */
    private const ERR_INVALID_TIMEOUT = 'مهلت زمانی (timeoutSeconds) باید عددی بین 1 تا 120 باشد.';

    /** Local: constructor API key is empty or contains whitespace/non-printable characters. */
    private const ERR_INVALID_API_KEY = 'کلید دسترسی (Api-Key) نامعتبر است؛ باید رشته‌ای غیرخالی از کاراکترهای قابل چاپ ASCII بدون فاصله باشد.';

    /** Local: constructor base URL violates the URL policy. */
    private const ERR_INVALID_BASE_URL = 'آدرس پایه (baseUrl) نامعتبر است؛ باید نشانی https معتبر بدون اطلاعات ورود، query یا fragment باشد؛ http فقط برای localhost، 127.0.0.1 و [::1] مجاز است.';

    /** Local: addContact() received an unknown key. */
    private const ERR_CONTACT_UNKNOWN_KEY = 'کلید ناشناخته «%s» در اطلاعات مخاطب مجاز نیست.';

    /** Local: addContact() phone_book_id missing or not a positive int. */
    private const ERR_CONTACT_PHONE_BOOK_ID = 'فیلد phone_book_id الزامی است و باید عدد صحیح مثبت باشد.';

    /** Local: addContact() mobile missing or not a valid Iranian mobile number. */
    private const ERR_CONTACT_MOBILE = 'فیلد mobile الزامی است و باید شماره موبایل معتبر ایرانی باشد.';

    /** Local: addContact() name is not a string. */
    private const ERR_CONTACT_NAME = 'فیلد name باید رشته باشد.';

    /** Local: addContact() prefix is not in PREFIXES. */
    private const ERR_CONTACT_PREFIX = 'فیلد prefix نامعتبر است؛ مقادیر مجاز: man، woman، co، org.';

    /** Local: addContact() attributes is not a list of {attribute_id, value} items. */
    private const ERR_CONTACT_ATTRIBUTES = 'فیلد attributes باید فهرستی از آیتم‌های دارای attribute_id (عدد صحیح مثبت) و value (رشته، عدد یا عدد اعشاری) باشد.';

    /**
     * Persian messages for the machine-readable `data.reason` values of the provider.
     *
     * @var array<string, string>
     */
    private const REASON_MESSAGES = [
        'insufficient_balance' => 'موجودی کیف پول کافی نیست.',
        'duplicate_in_progress' => 'درخواست با همین شناسه در حال پردازش است؛ همان Idempotency-Key را دوباره ارسال کنید.',
        'rate_limited' => 'تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.',
        'provider_unavailable' => 'سرویس‌دهنده پیامک موقتاً در دسترس نیست؛ لطفاً دوباره تلاش کنید.',
        'queue_unavailable' => 'سرویس‌دهنده پیامک موقتاً در دسترس نیست؛ لطفاً دوباره تلاش کنید.',
    ];

    /** API key; sent only in the `Api-Key` request header. */
    private string $apiKey;

    /** Sender line number (digits only). */
    private string $lineNumber;

    /** Base URL without a trailing slash. */
    private string $baseUrl;

    /** Number format: 'english' or 'persian'. */
    private string $numberFormat;

    /** Request timeout in seconds (1..MAX_TIMEOUT). */
    private int $timeoutSeconds;

    /**
     * Create a FarazSMS gateway bound to the official IranPayamak web service.
     *
     * @param string $apiKey         API key created in the panel (خدمات و وب‌سرویس → لیست کلیدهای دسترسی). Must be a non-empty string of printable, non-whitespace ASCII characters. Never included in exception messages or output.
     * @param string $lineNumber     Sender line number; digits 0-9 only.
     * @param string $baseUrl        Base URL; must be https (http is accepted only for localhost, 127.0.0.1 and [::1]) without userinfo, query or fragment. A trailing slash is removed.
     * @param string $numberFormat   Recipient number format: 'english' (default) or 'persian'.
     * @param int $timeoutSeconds    Request timeout in seconds, 1..120 (default 30).
     *
     * @throws InvalidArgumentException When any argument violates the rules above. Messages never contain the API key.
     */
    public function __construct(
        #[SensitiveParameter] string $apiKey,
        string $lineNumber,
        string $baseUrl = self::DEFAULT_BASE_URL,
        string $numberFormat = self::NUMBER_FORMAT_ENGLISH,
        int $timeoutSeconds = self::DEFAULT_TIMEOUT
    ) {
        if ($apiKey === '' || preg_match(self::API_KEY_PATTERN, $apiKey) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID_API_KEY);
        }

        if (preg_match(self::LINE_PATTERN, $lineNumber) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID_LINE);
        }

        if (!$this->isValidBaseUrl($baseUrl)) {
            throw new InvalidArgumentException(self::ERR_INVALID_BASE_URL);
        }

        if (!in_array($numberFormat, self::NUMBER_FORMATS, true)) {
            throw new InvalidArgumentException(self::ERR_INVALID_NUMBER_FORMAT);
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > self::MAX_TIMEOUT) {
            throw new InvalidArgumentException(self::ERR_INVALID_TIMEOUT);
        }

        $this->apiKey = $apiKey;
        $this->lineNumber = $lineNumber;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->numberFormat = $numberFormat;
        $this->timeoutSeconds = $timeoutSeconds;
    }

    /**
     * Hide the API key from PHP debugging output (it is masked as `***`).
     *
     * Only var_dump() and print_r() honour this method. var_export(), serialize() and an
     * `(array)` cast do not; serialize() is blocked by __serialize(), but var_export() and an
     * `(array)` cast still reveal private properties, so never export or cast an instance.
     *
     * @return array<string, mixed> Debug representation with the API key masked as `***`.
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '***',
            'lineNumber' => $this->lineNumber,
            'baseUrl' => $this->baseUrl,
            'numberFormat' => $this->numberFormat,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }

    /**
     * Refuse serialization so the API key can never leave the object through serialize().
     *
     * @return array<string, mixed> Never returns.
     * @throws LogicException Always; the message never contains the API key.
     */
    public function __serialize(): array
    {
        throw new \LogicException('FarazSMS instances hold an API key and cannot be serialized.');
    }

    /**
     * Refuse unserialization for the same reason as __serialize().
     *
     * @param array<mixed> $data Serialized payload (ignored).
     * @throws LogicException Always; the message never contains the API key.
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('FarazSMS instances hold an API key and cannot be unserialized.');
    }

    /**
     * Send one text message to one or more recipients (POST /ws/v1/sms/simple).
     *
     * Recipients may be a single number, an array of numbers or a comma-separated string;
     * each entry is normalised to 09xxxxxxxxx (the abstract gateway normaliser accepts
     * 09…, 9…, +98… and 98… forms and strips separators). Input order and duplicates are
     * preserved. The message text is sent verbatim (never trimmed, no length limit).
     *
     * When plainSendMode() returns 'peer-to-peer', the same logical call is sent to
     * POST /ws/v1/sms/peer-to-peer as a single peer with all recipients.
     *
     * @param string|array<int|string, string> $to Recipient number(s).
     * @param string $message Message text.
     * @param string|null $idempotencyKey Optional Idempotency-Key (8..128 chars of A-Z a-z 0-9 . _ : -). A lower-case UUID v4 is generated when null.
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response; on success resultData is the integer send request id (accepted by getSMSStatus()) and `warnings` is copied verbatim when the provider returned a non-empty warnings array.
     */
    public function sendSMS(string|array $to, string $message, ?string $idempotencyKey = null): array
    {
        if (trim($message) === '') {
            return self::error(-1, self::ERR_EMPTY_MESSAGE);
        }

        $recipients = $this->normalizeRecipients($to);
        if (!$recipients['ok']) {
            return self::error(-1, $recipients['message']);
        }

        $key = $this->resolveIdempotencyKey($idempotencyKey);
        if ($key === null) {
            return self::error(-1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        }

        if ($this->plainSendMode() === self::PLAIN_SEND_MODE_PEER_TO_PEER) {
            $payload = [
                'peers' => [
                    [
                        'text' => $message,
                        'recipients' => $recipients['numbers'],
                    ],
                ],
                'line_number' => $this->lineNumber,
                'number_format' => $this->numberFormat,
            ];

            $response = $this->requestJson('POST', self::ENDPOINT_SMS_PEER_TO_PEER, [], $payload, $key);
            if ($response['status'] !== true) {
                return $response;
            }

            $data = $response['_json']['data'] ?? null;
            if (!is_array($data) || !array_is_list($data) || count($data) !== 1) {
                return self::error(-4, self::ERR_INVALID_STRUCTURE);
            }

            $id = $this->extractSendId($data[0]);
            if ($id === null) {
                return self::error(-4, self::ERR_INVALID_STRUCTURE);
            }

            return $this->successResult($id, $response['_json']);
        }

        $payload = [
            'text' => $message,
            'recipients' => $recipients['numbers'],
            'line_number' => $this->lineNumber,
            'number_format' => $this->numberFormat,
        ];

        $response = $this->requestJson('POST', self::ENDPOINT_SMS_SIMPLE, [], $payload, $key);
        if ($response['status'] !== true) {
            return $response;
        }

        $id = $this->extractSendId($response['_json']['data'] ?? null);
        if ($id === null) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        return $this->successResult($id, $response['_json']);
    }

    /**
     * Send the same message to several numbers (delegates to sendSMS()).
     *
     * @param array<int|string, string> $to Recipient numbers.
     * @param string $message Message text.
     * @param string|null $idempotencyKey Optional Idempotency-Key; generated as UUID v4 when null.
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response; on success resultData is the integer send request id.
     */
    public function sendOneSMSToMultiNumber(array $to, string $message, ?string $idempotencyKey = null): array
    {
        return $this->sendSMS($to, $message, $idempotencyKey);
    }

    /**
     * Plain send mode used by sendSMS(): 'simple' (POST /ws/v1/sms/simple) or 'peer-to-peer'.
     *
     * Subclasses may override this method to switch the plain send endpoint; the default
     * returns the PLAIN_SEND_MODE constant.
     *
     * @return string One of the PLAIN_SEND_MODE_* constants.
     */
    protected function plainSendMode(): string
    {
        return static::PLAIN_SEND_MODE;
    }

    /**
     * Send a predefined pattern message with keyed attributes (POST /ws/v1/sms/pattern).
     *
     * The pattern code is the string code from the official panel (for example "SJ3FgPrE0C").
     * `$message` is ignored: pattern texts are defined in the panel. Attributes are sent as a
     * JSON object of variable name => string value; scalar values are cast to string
     * (bool true → "1", false → "0"). An empty `$parameters` array omits the `attributes` key.
     * Keys with integer values (for example "1" or "2") are accepted as variable names and
     * stay a JSON object; only positional lists rejected by `array_is_list()` are refused.
     *
     * @param string $to Recipient mobile number (normalised to 09xxxxxxxxx).
     * @param string $message Ignored; kept for Gateway interface compatibility.
     * @param int|string $bodyId Pattern code (string from the official panel); trimmed and must not be empty.
     * @param array<array-key, mixed> $parameters Keyed map of pattern variable name => scalar value (string|int|float|bool). Lists and non-scalar values are rejected.
     * @param string|null $idempotencyKey Optional Idempotency-Key; generated as UUID v4 when null.
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response; on success resultData is the integer send request id and `warnings` is copied verbatim when present.
     */
    public function sendSMSByPattern(string $to, string $message, int|string $bodyId, array $parameters, ?string $idempotencyKey = null): array
    {
        $code = trim((string) $bodyId);
        if ($code === '') {
            return self::error(-1, self::ERR_EMPTY_PATTERN_CODE);
        }

        $recipient = $this->normalizePhoneNumbers($to);
        if (!is_string($recipient) || preg_match(self::MOBILE_PATTERN, $recipient) !== 1) {
            return self::error(-1, self::ERR_INVALID_RECIPIENT);
        }

        $attributes = $this->normalizePatternAttributes($parameters);
        if ($attributes === null) {
            return self::error(-1, self::ERR_PATTERN_ATTRIBUTES);
        }

        $key = $this->resolveIdempotencyKey($idempotencyKey);
        if ($key === null) {
            return self::error(-1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        }

        $payload = [
            'code' => $code,
            'recipient' => $recipient,
        ];
        if ($attributes !== []) {
            // Cast to object so numeric variable names never serialise as a JSON list:
            // PHP stores numeric-string array keys as ints, and json_encode() would emit a
            // JSON array once those keys form a consecutive 0-based sequence.
            $payload['attributes'] = (object) $attributes;
        }
        $payload['line_number'] = $this->lineNumber;
        $payload['number_format'] = $this->numberFormat;

        $response = $this->requestJson('POST', self::ENDPOINT_SMS_PATTERN, [], $payload, $key);
        if ($response['status'] !== true) {
            return $response;
        }

        $id = $this->extractSendId($response['_json']['data'] ?? null);
        if ($id === null) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        return $this->successResult($id, $response['_json']);
    }

    /**
     * Get the wallet balance in Toman (GET /ws/v1/account/balance).
     *
     * Uses `data.balanceAmount` (Toman), not `balanceCount` (SMS count). The header
     * `Idempotency-Key` is never sent. Any failure (transport error, HTTP error, invalid
     * JSON, non-numeric balance) returns 0. The whole body is wrapped in a Throwable guard
     * (like getSMSStatus()), so even an unexpected runtime error collapses to 0 and this
     * method never throws.
     *
     * @return int Wallet balance in Toman, or 0 when it cannot be retrieved.
     */
    public function getCredit(): int
    {
        try {
            $response = $this->requestJson('GET', self::ENDPOINT_BALANCE);
            if (($response['status'] ?? false) !== true) {
                return 0;
            }

            $data = $response['_json']['data'] ?? null;
            if (!is_array($data) || !array_key_exists('balanceAmount', $data)) {
                return 0;
            }

            $balance = $data['balanceAmount'];
            if (is_int($balance)) {
                return $balance;
            }
            if (is_float($balance)) {
                return (int) $balance;
            }
            if (is_string($balance) && is_numeric($balance)) {
                return (int) $balance;
            }

            return 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Receive incoming SMS messages, one page at a time (GET /ws/v1/inbox).
     *
     * @param int $page Page number, at least 1 (default 1).
     * @param int $limit Page size, 1..100 (default 10).
     * @return array{status: bool, resultCode: int, resultData: mixed} Standard response; on success resultData is the vendor paged object (`current_page`, `data`, `per_page`, `total`, `last_page`, …) returned verbatim, including the vendor spelling `recievedAt`.
     */
    public function receiveSMS(int $page = 1, int $limit = self::DEFAULT_INBOX_LIMIT): array
    {
        if ($page < 1) {
            return self::error(-1, self::ERR_INVALID_PAGE);
        }
        if ($limit < 1 || $limit > self::MAX_INBOX_LIMIT) {
            return self::error(-1, self::ERR_INVALID_LIMIT);
        }

        $response = $this->requestJson('GET', self::ENDPOINT_INBOX, ['page' => $page, 'limit' => $limit]);
        if ($response['status'] !== true) {
            return $response;
        }

        $data = $response['_json']['data'] ?? null;
        if (
            !is_array($data)
            || !array_key_exists('current_page', $data)
            || !array_key_exists('data', $data)
            || !is_array($data['data'])
            || !array_is_list($data['data'])
            || !array_key_exists('last_page', $data)
            || !array_key_exists('total', $data)
        ) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        return $this->successResult($data, $response['_json'], false);
    }

    /**
     * Aggregate delivery status of a send request (GET /ws/v1/send_request/{id}/items).
     *
     * Reads the delivery items page by page (100 items per page, at most 20 pages) and
     * aggregates the vendor item statuses (`not-started`, `in-queue`, `sent`, `delivered`,
     * `send-failure`, `delivery-failure`, `system-error`, `blacklist`, `delivery-undetermined`,
     * …) in this precedence:
     *  1. no items                              → 'unknown'
     *  2. any item not-started or in-queue      → 'pending'
     *  3. every item delivered                  → 'delivered'
     *  4. any item sent or delivered, no pending→ 'sent'
     *  5. every item is a final failure         → 'failed'
     *  6. anything else (e.g. delivery-undetermined alone, unknown vendor status) → 'unknown'
     * Invalid ids and any failure also return 'unknown'; this method never throws. The whole
     * body is wrapped in a Throwable guard (like getCredit()), so even an unexpected runtime
     * error collapses to 'unknown'. At most STATUS_MAX_PAGES (20) sequential HTTP requests
     * are made, each bounded by the configured timeout.
     *
     * @param mixed $messageId Send request id returned as resultData by the send methods: a positive int or a digit string matching /^[1-9][0-9]*$/.
     * @return string One of 'pending', 'sent', 'delivered', 'failed', 'unknown'.
     */
    public function getSMSStatus($messageId): string
    {
        try {
            $id = $this->normalizeMessageId($messageId);
            if ($id === null) {
                return 'unknown';
            }

            $statuses = [];
            $page = 1;
            $lastPage = 1;
            $requests = 0;

            do {
                if ($requests >= self::STATUS_MAX_PAGES) {
                    return 'unknown';
                }
                $requests++;

                $response = $this->requestJson(
                    'GET',
                    sprintf(self::ENDPOINT_SEND_REQUEST_ITEMS, $id),
                    ['limit' => self::STATUS_PAGE_LIMIT, 'page' => $page]
                );
                if (($response['status'] ?? false) !== true) {
                    return 'unknown';
                }

                $data = $response['_json']['data'] ?? null;
                if (
                    !is_array($data)
                    || !array_key_exists('data', $data)
                    || !is_array($data['data'])
                    || !array_is_list($data['data'])
                    || !array_key_exists('last_page', $data)
                ) {
                    return 'unknown';
                }

                $reportedLastPage = $this->toPositiveInt($data['last_page']);
                if ($reportedLastPage === null || $reportedLastPage > self::STATUS_MAX_PAGES) {
                    return 'unknown';
                }

                foreach ($data['data'] as $item) {
                    if (!is_array($item) || !array_key_exists('status', $item) || !is_string($item['status'])) {
                        return 'unknown';
                    }
                    $statuses[] = $item['status'];
                }

                $lastPage = $reportedLastPage;
                $page++;
            } while ($page <= $lastPage);

            if ($statuses === []) {
                return 'unknown';
            }

            foreach ($statuses as $status) {
                if (in_array($status, self::PENDING_ITEM_STATUSES, true)) {
                    return 'pending';
                }
            }

            $allDelivered = true;
            foreach ($statuses as $status) {
                if ($status !== 'delivered') {
                    $allDelivered = false;
                    break;
                }
            }
            if ($allDelivered) {
                return 'delivered';
            }

            foreach ($statuses as $status) {
                if (in_array($status, self::SENT_ITEM_STATUSES, true)) {
                    return 'sent';
                }
            }

            foreach ($statuses as $status) {
                if (!in_array($status, self::FAILURE_ITEM_STATUSES, true)) {
                    return 'unknown';
                }
            }

            return 'failed';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /**
     * Add a contact to a phone book (POST /ws/v1/phone_book_data).
     *
     * Accepted keys (all others are rejected, including `phone_book_data_id`):
     *  - phone_book_id (required): positive int, not a numeric string or float
     *  - mobile (required): Iranian mobile number, normalised to 09xxxxxxxxx
     *  - name (optional): string
     *  - prefix (optional): one of 'man', 'woman', 'co', 'org'
     *  - attributes (optional): list of ['attribute_id' => positive int, 'value' => string|int|float]
     * No Idempotency-Key header is sent. Per the vendor contract, `Accept: application/json`
     * is required and any 2xx response with envelope status "success" is a success, even when
     * `data` is null; `data` is returned verbatim.
     *
     * @param array<string, mixed> $contactInfo Contact fields as described above.
     * @return array{status: bool, resultCode: int, resultData: mixed} Standard response; on success resultData is the vendor `data` value verbatim.
     */
    public function addContact(array $contactInfo): array
    {
        $allowedKeys = ['phone_book_id', 'mobile', 'name', 'prefix', 'attributes'];
        foreach (array_keys($contactInfo) as $key) {
            if (!is_string($key) || !in_array($key, $allowedKeys, true)) {
                // The caller-supplied key is echoed back in the message, so it is sanitised
                // and capped first (no control characters, API key redacted, max 50 chars).
                return self::error(-1, sprintf(self::ERR_CONTACT_UNKNOWN_KEY, $this->sanitizeDetail((string) $key, 50)));
            }
        }

        if (!array_key_exists('phone_book_id', $contactInfo) || !is_int($contactInfo['phone_book_id']) || $contactInfo['phone_book_id'] < 1) {
            return self::error(-1, self::ERR_CONTACT_PHONE_BOOK_ID);
        }

        if (!array_key_exists('mobile', $contactInfo) || !is_string($contactInfo['mobile'])) {
            return self::error(-1, self::ERR_CONTACT_MOBILE);
        }
        $mobile = $this->normalizePhoneNumbers($contactInfo['mobile']);
        if (!is_string($mobile) || preg_match(self::MOBILE_PATTERN, $mobile) !== 1) {
            return self::error(-1, self::ERR_CONTACT_MOBILE);
        }

        $payload = [
            'phone_book_id' => $contactInfo['phone_book_id'],
            'mobile' => $mobile,
        ];

        if (array_key_exists('name', $contactInfo)) {
            if (!is_string($contactInfo['name'])) {
                return self::error(-1, self::ERR_CONTACT_NAME);
            }
            $payload['name'] = $contactInfo['name'];
        }

        if (array_key_exists('prefix', $contactInfo)) {
            if (!is_string($contactInfo['prefix']) || !in_array($contactInfo['prefix'], self::PREFIXES, true)) {
                return self::error(-1, self::ERR_CONTACT_PREFIX);
            }
            $payload['prefix'] = $contactInfo['prefix'];
        }

        if (array_key_exists('attributes', $contactInfo)) {
            $attributes = $contactInfo['attributes'];
            if (!is_array($attributes) || !array_is_list($attributes)) {
                return self::error(-1, self::ERR_CONTACT_ATTRIBUTES);
            }

            $normalizedAttributes = [];
            foreach ($attributes as $item) {
                if (!is_array($item) || count($item) !== 2 || !array_key_exists('attribute_id', $item) || !array_key_exists('value', $item)) {
                    return self::error(-1, self::ERR_CONTACT_ATTRIBUTES);
                }
                if (!is_int($item['attribute_id']) || $item['attribute_id'] < 1) {
                    return self::error(-1, self::ERR_CONTACT_ATTRIBUTES);
                }
                $value = $item['value'];
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    return self::error(-1, self::ERR_CONTACT_ATTRIBUTES);
                }
                $normalizedAttributes[] = [
                    'attribute_id' => $item['attribute_id'],
                    'value' => $value,
                ];
            }
            $payload['attributes'] = $normalizedAttributes;
        }

        $response = $this->requestJson('POST', self::ENDPOINT_PHONE_BOOK_DATA, [], $payload);
        if ($response['status'] !== true) {
            return $response;
        }

        $json = $response['_json'];

        return [
            'status' => true,
            'resultCode' => 0,
            'resultData' => $json['data'] ?? null,
        ];
    }

    /**
     * List accessible lines (GET /ws/v1/lines/accessible).
     *
     * Helper method outside the Gateway interface: it is available on FarazSMS only and is
     * not exposed by the SMS facade. No Idempotency-Key is sent. The vendor does not publish
     * a success schema for this endpoint (it publishes only a 401 response and its OpenAPI
     * annotation marks the operation as bearer-only while llms.txt, the panel and the vendor
     * sample generator use Api-Key); the request therefore authenticates with `Api-Key` on a
     * best-effort basis and `resultData` is the vendor `data` value returned verbatim (array,
     * object, string, number or null), with no reshaping.
     *
     * @param string|null $search Optional search term; trimmed and omitted when null or whitespace-only.
     * @param bool|null $isDedicated Optional dedicated-line filter; sent as is_dedicated=1 or is_dedicated=0, omitted when null.
     * @return array{status: bool, resultCode: int, resultData: mixed} Standard response; errors follow the standard table.
     */
    public function getLines(?string $search = null, ?bool $isDedicated = null): array
    {
        $query = [];
        if ($search !== null && trim($search) !== '') {
            $query['search'] = trim($search);
        }
        if ($isDedicated !== null) {
            $query['is_dedicated'] = $isDedicated ? '1' : '0';
        }

        $response = $this->requestJson('GET', self::ENDPOINT_LINES_ACCESSIBLE, $query);
        if ($response['status'] !== true) {
            return $response;
        }

        return $this->successResult($response['_json']['data'] ?? null, $response['_json'], false);
    }

    /**
     * Estimate the cost of a message in Toman (POST /ws/v1/sms/calculate-cost).
     *
     * Helper method outside the Gateway interface: it is available on FarazSMS only and is
     * not exposed by the SMS facade. No Idempotency-Key is sent. The vendor publishes no
     * success schema (only a 401 response and an empty 200 schema); `resultData` is the
     * vendor `data` value returned verbatim (for example {"cost": 1234} or a number) in Toman,
     * with no unit conversion or casting.
     *
     * Validation happens before any request is sent: the text must not be empty or
     * whitespace-only (it is sent verbatim, untrimmed), receiverCount must be at least 1,
     * the line number must be digits only and the number format must be 'english' or 'persian'.
     *
     * @param string $text Message text (sent verbatim).
     * @param int $receiverCount Number of recipients, at least 1.
     * @param string|null $lineNumber Optional line number override; defaults to the instance line number.
     * @param string|null $numberFormat Optional number format override ('english'|'persian'); defaults to the instance number format.
     * @return array{status: bool, resultCode: int, resultData: mixed} Standard response; on validation failure resultCode is -1 and resultData holds a Persian message.
     */
    public function calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null): array
    {
        if (trim($text) === '') {
            return self::error(-1, self::ERR_EMPTY_MESSAGE);
        }

        if ($receiverCount < 1) {
            return self::error(-1, self::ERR_INVALID_RECEIVER_COUNT);
        }

        $effectiveLine = $lineNumber ?? $this->lineNumber;
        if (preg_match(self::LINE_PATTERN, $effectiveLine) !== 1) {
            return self::error(-1, self::ERR_INVALID_LINE);
        }

        $effectiveFormat = $numberFormat ?? $this->numberFormat;
        if (!in_array($effectiveFormat, self::NUMBER_FORMATS, true)) {
            return self::error(-1, self::ERR_INVALID_NUMBER_FORMAT);
        }

        $payload = [
            'text' => $text,
            'receiver_count' => $receiverCount,
            'line_number' => $effectiveLine,
            'number_format' => $effectiveFormat,
        ];

        $response = $this->requestJson('POST', self::ENDPOINT_SMS_CALCULATE_COST, [], $payload);
        if ($response['status'] !== true) {
            return $response;
        }

        return $this->successResult($response['_json']['data'] ?? null, $response['_json'], false);
    }

    /**
     * Send different messages to different numbers (POST /ws/v1/sms/peer-to-peer).
     *
     * Each entry of `$msNum` (number => message) becomes one peer with exactly one recipient;
     * entries are never merged. Order is preserved. At most 1000 entries are accepted.
     * A successful HTTP call may still reject individual peers: the response `data` list must
     * contain exactly one element per peer in the same order. An accepted peer is an object
     * carrying an `id` and becomes ['status' => true, 'id' => int, 'message' => null]; a
     * rejected peer is a plain rejection string and becomes ['status' => false, 'id' => null,
     * 'message' => string]. When at least one peer was rejected the overall `status` is false
     * and `resultCode` is -1 while `resultData` still holds every peer entry. A response list
     * of the wrong length or an element that is neither a rejection string nor a valid send
     * payload returns -4. A single Idempotency-Key header is sent with the one request.
     *
     * @param array<int|string, mixed> $msNum Map of mobile number => message text (non-empty string).
     * @param string|null $idempotencyKey Optional Idempotency-Key; generated as UUID v4 when null.
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response; on success resultData is the list of per-peer entries ['status' => bool, 'id' => int|null, 'message' => string|null].
     */
    public function sendMultiSMSToMultiNumber(array $msNum, ?string $idempotencyKey = null): array
    {
        if ($msNum === []) {
            return self::error(-1, self::ERR_MULTI_EMPTY);
        }
        if (count($msNum) > self::MAX_PEER_COUNT) {
            return self::error(-1, self::ERR_MULTI_TOO_MANY);
        }

        $peers = [];
        $row = 0;
        foreach ($msNum as $number => $text) {
            $row++;
            $normalized = $this->normalizePhoneNumbers(trim((string) $number));
            if (!is_string($normalized) || preg_match(self::MOBILE_PATTERN, $normalized) !== 1) {
                return self::error(-1, sprintf(self::ERR_RECIPIENT_ROW, $row));
            }
            if (!is_string($text) || trim($text) === '') {
                return self::error(-1, sprintf(self::ERR_MULTI_ROW_MESSAGE, $row));
            }
            $peers[] = [
                'text' => $text,
                'recipients' => [$normalized],
            ];
        }

        $key = $this->resolveIdempotencyKey($idempotencyKey);
        if ($key === null) {
            return self::error(-1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        }

        $payload = [
            'peers' => $peers,
            'line_number' => $this->lineNumber,
            'number_format' => $this->numberFormat,
        ];

        $response = $this->requestJson('POST', self::ENDPOINT_SMS_PEER_TO_PEER, [], $payload, $key);
        if ($response['status'] !== true) {
            return $response;
        }

        $json = $response['_json'];
        $data = $json['data'] ?? null;
        if (!is_array($data) || !array_is_list($data) || count($data) !== count($peers)) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        $entries = [];
        $allAccepted = true;
        foreach ($data as $element) {
            if (is_string($element)) {
                $entries[] = [
                    'status' => false,
                    'id' => null,
                    'message' => $element,
                ];
                $allAccepted = false;
                continue;
            }

            $id = $this->extractSendId($element);
            if ($id === null) {
                return self::error(-4, self::ERR_INVALID_STRUCTURE);
            }

            $entries[] = [
                'status' => true,
                'id' => $id,
                'message' => null,
            ];
        }

        $result = [
            'status' => $allAccepted,
            'resultCode' => $allAccepted ? 0 : -1,
            'resultData' => $entries,
        ];
        if (isset($json['warnings']) && is_array($json['warnings']) && $json['warnings'] !== []) {
            $result['warnings'] = $json['warnings'];
        }

        return $result;
    }

    /**
     * Parse a raw successful response body (AbstractGateway contract).
     *
     * Kept only to satisfy the abstract parent; the driver itself uses the transport method
     * {@see httpRequest()} together with {@see interpretResponse()}. The body is interpreted
     * as the body of an HTTP 200 response.
     *
     * @param string $response Raw response body.
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response.
     */
    protected function parseResponse(string $response): array
    {
        $result = $this->interpretResponse([
            'errno' => 0,
            'error' => '',
            'httpCode' => 200,
            'body' => $response,
        ]);

        if (($result['status'] ?? false) === true) {
            $json = $result['_json'];
            unset($result['_json']);

            return $this->successResult($result['resultData'], $json);
        }

        return $result;
    }

    /**
     * Build the cURL option set for one request.
     *
     * TLS verification is always on and redirects are never followed: the `Api-Key` header
     * must only ever be sent to the configured host over a verified connection, and a 3xx
     * response is surfaced by status code rather than by replaying the request to a redirect
     * target. The response is returned as a string, the accepted protocol set is HTTPS only
     * except for http loopback base URLs, and both the total timeout and the connection
     * timeout are bounded by the configured timeout (connection timeout is additionally
     * capped at 10 seconds).
     *
     * @param string $method HTTP method ('GET' or 'POST').
     * @param string $url Full request URL.
     * @param array<int, string> $headers Request headers.
     * @param string|null $body JSON request body for POST, null for GET.
     * @return array<int, mixed> cURL option map suitable for curl_setopt_array().
     */
    protected function buildCurlOptions(string $method, string $url, array $headers, ?string $body): array
    {
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => $this->isLoopbackHttp($url)
                ? (CURLPROTO_HTTP | CURLPROTO_HTTPS)
                : CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(self::DEFAULT_CONNECT_TIMEOUT, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => self::USER_AGENT,
        ];

        if (strtoupper($method) === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        }

        return $options;
    }

    /**
     * Execute one HTTP request with cURL and return raw transport facts.
     *
     * A fresh handle is created per call; the handle is never logged and no explicit close call
     * is made (handles are freed automatically at the end of the request). The response body,
     * request headers and API key are never written to output or logs.
     *
     * @param string $method HTTP method ('GET' or 'POST').
     * @param string $url Full request URL.
     * @param array<int, string> $headers Request headers.
     * @param string|null $body JSON request body for POST, null for GET.
     * @return array{errno: int, error: string, httpCode: int, body: string} Transport facts; errno -1 with error 'curl_init failed' when the handle cannot be created.
     */
    protected function httpRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            return ['errno' => -1, 'error' => 'curl_init failed', 'httpCode' => 0, 'body' => ''];
        }

        $configured = curl_setopt_array($curl, $this->buildCurlOptions($method, $url, $headers, $body));
        if ($configured === false) {
            return ['errno' => -1, 'error' => 'curl_setopt_array failed', 'httpCode' => 0, 'body' => ''];
        }

        $response = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return [
            'errno' => $errno,
            'error' => $error,
            'httpCode' => $httpCode,
            'body' => is_string($response) ? $response : '',
        ];
    }

    /**
     * Generate a lower-case UUID v4 idempotency key from 16 cryptographically secure random bytes.
     *
     * @return string 36-character lower-case UUID v4 (version nibble 4, RFC 4122 variant bits 10).
     * @throws \Random\RandomException When no secure random source is available.
     */
    protected function generateIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Validate an Idempotency-Key value.
     *
     * @param string $key Candidate key.
     * @return bool True when the key is 8..128 characters of A-Z a-z 0-9 . _ : -.
     */
    private function isValidIdempotencyKey(string $key): bool
    {
        return preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) === 1;
    }

    /**
     * Return the caller's key when valid, a fresh UUID v4 when null, or null when invalid.
     *
     * @param string|null $idempotencyKey Caller-supplied key or null.
     * @return string|null Effective key, or null when the caller's key is invalid.
     */
    private function resolveIdempotencyKey(?string $idempotencyKey): ?string
    {
        if ($idempotencyKey === null) {
            return $this->generateIdempotencyKey();
        }

        return $this->isValidIdempotencyKey($idempotencyKey) ? $idempotencyKey : null;
    }

    /**
     * Validate and encode a JSON API request, send it and interpret the response.
     *
     * URL: base URL + path (+ RFC 3986 query string for GET when $query is non-empty).
     * Headers: `Api-Key` and `Accept: application/json` always; POST additionally sends
     * `Content-Type: application/json` and, when $idempotencyKey is not null,
     * `Idempotency-Key`. The API key never appears in the URL. Encoding failures return
     * resultCode -1 without sending anything. There is no retry loop and no logging.
     * JSON is encoded with JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE |
     * JSON_UNESCAPED_SLASHES so Persian text and slashes stay literal UTF-8 and invalid UTF-8
     * fails the call before any request is sent. Because PHP converts numeric-string array
     * keys to ints, an array whose keys become consecutive would encode as a JSON list;
     * values that must stay a JSON object with numeric keys (pattern attributes) are cast to
     * `(object)` by their caller before reaching this method.
     *
     * @param string $method HTTP method ('GET' or 'POST').
     * @param string $path Endpoint path starting with '/ws/v1/'.
     * @param array<string, scalar> $query Query parameters (GET).
     * @param array<string|int, mixed>|null $payload JSON body (POST).
     * @param string|null $idempotencyKey Validated Idempotency-Key for write operations, or null to omit the header.
     * @return array{status: bool, resultCode: int, resultData: mixed, _json?: array<mixed>, warnings?: array<mixed>} Interpreted response; internal successes additionally carry the decoded JSON under '_json'.
     */
    private function requestJson(
        string $method,
        string $path,
        array $query = [],
        ?array $payload = null,
        ?string $idempotencyKey = null
    ): array {
        $method = strtoupper($method);
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Api-Key: ' . $this->apiKey,
            'Accept: application/json',
        ];

        $body = null;
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            if ($idempotencyKey !== null) {
                $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
            }
            try {
                $body = json_encode(
                    $payload ?? [],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            } catch (JsonException) {
                return self::error(-1, self::ERR_JSON_ENCODE);
            }
        }

        $transport = $this->httpRequest($method, $url, $headers, $body);

        return $this->interpretResponse($transport);
    }

    /**
     * Interpret raw transport facts according to the standard envelope and error table.
     *
     * Order of evaluation: cURL error → -2 (error text sanitised, capped, key redacted);
     * HTTP 3xx → resultCode = HTTP code (redirect stopped, never followed); HTTP ≥ 400 →
     * resultCode = HTTP code, with the mapped Persian message when the body is a valid JSON
     * envelope and the generic HTTP status message otherwise (empty, non-JSON or malformed
     * bodies never become -5/-3/-4 once the status is ≥ 400); empty body → -5; invalid
     * JSON → -3; envelope without a valid `status` string ("success"|"error") → -4; other
     * non-2xx (1xx/0 without cURL error) → -4; HTTP 2xx with `status: "error"` → -1 including
     * the provider message when non-empty; HTTP 2xx with `status: "success"` → internal
     * success carrying the decoded JSON.
     *
     * @param array{errno: int, error: string, httpCode: int, body: string} $transport Transport facts from httpRequest().
     * @return array{status: bool, resultCode: int, resultData: mixed, _json?: array<mixed>} Interpreted response.
     */
    private function interpretResponse(array $transport): array
    {
        $errno = (int) ($transport['errno'] ?? 0);
        if ($errno !== 0) {
            // cURL error text is host/tool-generated and unbounded; make it safe to echo
            // (control characters stripped, API key redacted, truncated to 300 characters).
            $errorText = $this->sanitizeDetail(trim((string) ($transport['error'] ?? '')));
            if ($errorText === '') {
                $errorText = 'cURL error ' . $errno;
            }

            return self::error(-2, self::ERR_TRANSPORT_PREFIX . $errorText);
        }

        $httpCode = (int) ($transport['httpCode'] ?? 0);
        $raw = (string) ($transport['body'] ?? '');

        // Redirects are reported with their own HTTP code before the body is inspected,
        // because redirect responses normally carry an HTML or empty body.
        if ($httpCode >= 300 && $httpCode <= 399) {
            return self::error($httpCode, self::ERR_REDIRECT);
        }

        // Error statuses (HTTP ≥ 400) always report that status code, whatever the body
        // looks like: proxies and gateways often answer 5xx with HTML or an empty body.
        // The JSON envelope is only used to enrich the Persian message when it is valid.
        if ($httpCode >= 400) {
            $json = null;
            if ($raw !== '') {
                try {
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded) && $this->hasValidEnvelopeStatus($decoded)) {
                        $json = $decoded;
                    }
                } catch (JsonException) {
                    $json = null;
                }
            }

            if ($json === null) {
                return self::error($httpCode, $this->httpStatusMessage($httpCode));
            }

            return self::error($httpCode, $this->mapHttpError($httpCode, $json));
        }

        if ($raw === '') {
            return self::error(-5, self::ERR_EMPTY_BODY);
        }

        try {
            $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::error(-3, self::ERR_INVALID_JSON);
        }

        if (!is_array($json) || !$this->hasValidEnvelopeStatus($json)) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            return self::error(-4, self::ERR_INVALID_STRUCTURE);
        }

        if ($json['status'] === 'error') {
            $message = self::ERR_PROVIDER_REJECTED;
            $providerMessage = $json['message'] ?? null;
            if (is_string($providerMessage) && trim($providerMessage) !== '') {
                $message .= ': ' . $this->sanitizeDetail(trim($providerMessage));
            }

            return self::error(-1, $message);
        }

        return [
            'status' => true,
            'resultCode' => 0,
            'resultData' => $json['data'] ?? null,
            '_json' => $json,
        ];
    }

    /**
     * Whether a decoded JSON value carries the vendor envelope `status` string.
     *
     * @param array<mixed> $json Decoded JSON value.
     * @return bool True when `status` exists and is the string "success" or "error".
     */
    private function hasValidEnvelopeStatus(array $json): bool
    {
        return array_key_exists('status', $json)
            && is_string($json['status'])
            && in_array($json['status'], ['success', 'error'], true);
    }

    /**
     * Build the Persian error message for an HTTP ≥ 400 response.
     *
     * Precedence: (1) a known machine-readable `data.reason` value maps directly to a Persian
     * message; (2) otherwise the HTTP status map is used; (3) a detail is appended in
     * parentheses when available: for 422 the first message of each of at most five fields in
     * `data` joined with «؛ » (falling back to the provider `message`), for other statuses the
     * provider `message` when it is a non-empty string. The detail has control characters
     * (C0, DEL, C1) stripped, occurrences of the API key redacted to `***`, and is truncated
     * to 300 characters. Request headers and the API key are never included.
     *
     * @param int $httpCode HTTP status code (≥ 400).
     * @param array<mixed> $json Decoded error envelope.
     * @return string Persian message for the caller.
     */
    private function mapHttpError(int $httpCode, array $json): string
    {
        $data = $json['data'] ?? null;
        if (is_array($data) && isset($data['reason']) && is_string($data['reason']) && isset(self::REASON_MESSAGES[$data['reason']])) {
            return self::REASON_MESSAGES[$data['reason']];
        }

        $message = $this->httpStatusMessage($httpCode);
        $detail = null;

        if ($httpCode === 422) {
            $detail = $this->formatValidationDetail($data);
        }

        if ($detail === null || $detail === '') {
            $providerMessage = $json['message'] ?? null;
            if (is_string($providerMessage) && trim($providerMessage) !== '') {
                $detail = trim($providerMessage);
            } else {
                $detail = null;
            }
        }

        if ($detail !== null && $detail !== '') {
            $message .= ' (' . $this->sanitizeDetail($detail) . ')';
        }

        return $message;
    }

    /**
     * Base Persian message for an HTTP error status (without provider detail).
     *
     * @param int $httpCode HTTP status code (≥ 400).
     * @return string Persian message.
     */
    private function httpStatusMessage(int $httpCode): string
    {
        return match (true) {
            $httpCode === 400 => 'درخواست نامعتبر است.',
            $httpCode === 401 => 'کلید دسترسی (Api-Key) نامعتبر یا غیرفعال است.',
            $httpCode === 403 => 'دسترسی به این عملیات مجاز نیست.',
            $httpCode === 404 => 'منبع مورد نظر یافت نشد.',
            $httpCode === 409 => 'تداخل در پردازش درخواست (کد HTTP 409).',
            $httpCode === 429 => 'تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.',
            $httpCode >= 500 && $httpCode <= 599 => sprintf('سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP %d).', $httpCode),
            $httpCode >= 400 && $httpCode <= 499 => sprintf('درخواست توسط سرویس‌دهنده رد شد (کد HTTP %d).', $httpCode),
            default => sprintf('درخواست توسط سرویس‌دهنده رد شد (کد HTTP %d).', $httpCode),
        };
    }

    /**
     * Join the first message of each field of a 422 validation error body (at most five fields).
     *
     * The machine-readable `reason` key is skipped: a mapped reason is handled earlier by
     * mapHttpError(), and an unmapped one must not be echoed as if it were a field message
     * (the provider `message` is used as the fallback detail instead).
     *
     * @param mixed $data Decoded `data` member of the error envelope (map of field => string[]).
     * @return string|null Joined messages with «؛ », or null when no field message is available.
     */
    private function formatValidationDetail(mixed $data): ?string
    {
        if (!is_array($data)) {
            return null;
        }

        $messages = [];
        foreach ($data as $key => $value) {
            if ($key === 'reason') {
                continue;
            }
            if (count($messages) >= 5) {
                break;
            }
            $first = null;
            if (is_array($value)) {
                foreach ($value as $candidate) {
                    if (is_string($candidate) && trim($candidate) !== '') {
                        $first = trim($candidate);
                        break;
                    }
                }
            } elseif (is_string($value) && trim($value) !== '') {
                $first = trim($value);
            }
            if ($first !== null) {
                $messages[] = $first;
            }
        }

        return $messages === [] ? null : implode('؛ ', $messages);
    }

    /**
     * Make a caller- or provider-supplied detail safe to append to an error message.
     *
     * C0, DEL and C1 control characters are replaced by a space, surrounding whitespace is
     * trimmed, any occurrence of the configured API key (when it is at least 4 characters
     * long) is redacted to `***`, and the result is truncated to $limit characters. Length is
     * measured in UTF-8 characters through PCRE, so ext-mbstring is not required. The text is
     * otherwise kept verbatim: it is not HTML-escaped or otherwise rewritten.
     *
     * @param string $detail Text to sanitise (arbitrary bytes; invalid UTF-8 falls back to byte-wise handling).
     * @param int $limit Maximum number of characters to keep (default MAX_DETAIL_LENGTH = 300).
     * @return string Sanitised, truncated detail.
     */
    private function sanitizeDetail(string $detail, int $limit = self::MAX_DETAIL_LENGTH): string
    {
        if ($detail === '') {
            return '';
        }

        $clean = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]+/u', ' ', $detail);
        if (!is_string($clean)) {
            // Invalid UTF-8 (or PCRE failure): strip C0 controls and DEL byte-wise instead.
            $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail);
        }
        if (!is_string($clean)) {
            $clean = $detail;
        }
        $clean = trim($clean);

        // Defense in depth: a provider or the transport layer echoing the key back must not
        // leak it through an error message. Very short keys are skipped to avoid rewriting
        // unrelated text (a real Api-Key is far longer than 4 characters).
        if (strlen($this->apiKey) >= 4) {
            $clean = str_replace($this->apiKey, '***', $clean);
        }

        return $this->truncateUtf8($clean, $limit);
    }

    /**
     * Truncate text to at most $limit UTF-8 characters without ext-mbstring.
     *
     * Uses PCRE's /u modifier to count whole code points instead of a byte-based cut, because
     * ext-mbstring is not a declared requirement; invalid UTF-8 makes the /u match fail and
     * falls back to a byte-wise substr() of at most $limit bytes.
     *
     * @param string $text Text to truncate.
     * @param int $limit Maximum number of characters to keep.
     * @return string Truncated text.
     */
    private function truncateUtf8(string $text, int $limit): string
    {
        if ($limit < 1 || $text === '') {
            return '';
        }

        // The `s` modifier lets `.` match newlines; `u` makes it match whole code points.
        if (preg_match('/^.{0,' . $limit . '}/us', $text, $matches) === 1) {
            return $matches[0];
        }

        // Invalid UTF-8 (PCRE /u fails): fall back to a plain byte-wise cut.
        return substr($text, 0, $limit);
    }

    /**
     * Normalise and validate recipients for sendSMS().
     *
     * A string is split on commas; each entry is trimmed and passed through the abstract
     * gateway normaliser, then must match 09xxxxxxxxx. Order and duplicates are preserved.
     *
     * @param string|array<int|string, mixed> $to Recipient list.
     * @return array{ok: bool, numbers: array<int, string>, message: string} Validation result; message names the 1-based offending row on failure.
     */
    private function normalizeRecipients(string|array $to): array
    {
        if (is_string($to)) {
            if (trim($to) === '') {
                return ['ok' => false, 'numbers' => [], 'message' => self::ERR_RECIPIENTS_REQUIRED];
            }
            $entries = explode(',', $to);
        } else {
            $entries = array_values($to);
        }

        if ($entries === []) {
            return ['ok' => false, 'numbers' => [], 'message' => self::ERR_RECIPIENTS_REQUIRED];
        }

        $numbers = [];
        foreach ($entries as $index => $entry) {
            if (!is_string($entry)) {
                return ['ok' => false, 'numbers' => [], 'message' => sprintf(self::ERR_RECIPIENT_ROW, $index + 1)];
            }
            $normalized = $this->normalizePhoneNumbers(trim($entry));
            if (!is_string($normalized) || preg_match(self::MOBILE_PATTERN, $normalized) !== 1) {
                return ['ok' => false, 'numbers' => [], 'message' => sprintf(self::ERR_RECIPIENT_ROW, $index + 1)];
            }
            $numbers[] = $normalized;
        }

        return ['ok' => true, 'numbers' => $numbers, 'message' => ''];
    }

    /**
     * Validate and normalise pattern attributes.
     *
     * An empty array yields an empty attribute map (the `attributes` key is then omitted).
     * A non-empty array must be a keyed map and not a list (`array_is_list()`): positional
     * lists such as `[1, 2]`, `['a', 'b']` or `['0' => 'a', '1' => 'b']` are rejected. An array
     * that PHP does not consider a list is treated as a map even when its keys are integers:
     * `['1' => 'a', '2' => 'b']` has keys 1 and 2, so it is accepted with the variable names
     * "1" and "2" and serialised by the caller as the JSON object {"1":"a","2":"b"} (the
     * `(object)` cast also keeps a normalised key such as `[' 0 ' => 'a']` → {"0":"a"} an object).
     * String keys are trimmed; keys must be non-empty and unique after trimming, and values must
     * be scalars. Values are cast to string: bool true → "1", false → "0", int/float → decimal
     * string, strings are kept verbatim.
     *
     * @param array<array-key, mixed> $parameters Raw attributes.
     * @return array<string, string>|null Normalised attributes, or null when invalid.
     */
    private function normalizePatternAttributes(array $parameters): ?array
    {
        if ($parameters === []) {
            return [];
        }

        if (array_is_list($parameters)) {
            return null;
        }

        $attributes = [];
        foreach ($parameters as $key => $value) {
            $name = is_int($key) ? (string) $key : trim($key);
            if ($name === '' || array_key_exists($name, $attributes)) {
                return null;
            }

            if (is_bool($value)) {
                $attributes[$name] = $value ? '1' : '0';
            } elseif (is_int($value) || is_float($value)) {
                $attributes[$name] = (string) $value;
            } elseif (is_string($value)) {
                $attributes[$name] = $value;
            } else {
                return null;
            }
        }

        return $attributes;
    }

    /**
     * Extract a positive integer send request id from a vendor SendResult payload.
     *
     * @param mixed $data Decoded `data` value (expected object with an `id` member).
     * @return int|null The id, or null when missing or not a positive int / positive digit string.
     */
    private function extractSendId(mixed $data): ?int
    {
        if (!is_array($data) || !array_key_exists('id', $data)) {
            return null;
        }

        $id = $data['id'];
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }
        if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1) {
            return $this->toPositiveInt($id);
        }

        return null;
    }

    /**
     * Convert an int or an ASCII digit string to a positive int.
     *
     * @param mixed $value Candidate value.
     * @return int|null Positive int, or null when the value is not representable as a positive int.
     */
    private function toPositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($int) && $int > 0) {
                return $int;
            }
        }

        return null;
    }

    /**
     * Validate the message id accepted by getSMSStatus().
     *
     * Digit strings are checked with FILTER_VALIDATE_INT and must round-trip through
     * (string) $int, so values that overflow PHP_INT_MAX or are otherwise non-canonical are
     * rejected instead of being silently converted.
     *
     * @param mixed $messageId Positive int or digit string matching /^[1-9][0-9]*$/ (no leading zero, no sign, no float, no bool).
     * @return int|null Positive int id, or null when invalid.
     */
    private function normalizeMessageId(mixed $messageId): ?int
    {
        if (is_int($messageId)) {
            return $messageId > 0 ? $messageId : null;
        }
        if (is_string($messageId) && preg_match('/^[1-9][0-9]*$/D', $messageId) === 1) {
            $int = filter_var($messageId, FILTER_VALIDATE_INT);
            if (is_int($int) && $int > 0 && (string) $int === $messageId) {
                return $int;
            }
        }

        return null;
    }

    /**
     * Validate the base URL policy for the constructor.
     *
     * https is accepted for any host without userinfo, query or fragment. http is accepted
     * only for localhost, 127.0.0.1 and [::1]. Whitespace and control characters are rejected.
     *
     * @param string $url Candidate base URL.
     * @return bool True when acceptable.
     */
    private function isValidBaseUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        if (
            array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ($scheme === 'https') {
            return true;
        }
        if ($scheme === 'http') {
            return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        }

        return false;
    }

    /**
     * Whether the URL targets an http loopback address (the only case where plain http is allowed).
     *
     * @param string $url Full request URL.
     * @return bool True for http://localhost, http://127.0.0.1 or http://[::1] URLs.
     */
    private function isLoopbackHttp(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        return strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * Build the public success envelope (three standard keys plus optional warnings).
     *
     * `warnings` is provider-controlled text copied verbatim (not escaped or length-limited);
     * callers must escape and limit it before display or logging.
     *
     * @param mixed $data Endpoint-specific resultData.
     * @param array<mixed> $json Decoded vendor envelope (source of the optional warnings copy).
     * @param bool $includeWarnings Whether a non-empty top-level `warnings` array is copied verbatim (send responses only).
     * @return array{status: bool, resultCode: int, resultData: mixed, warnings?: array<mixed>} Standard response.
     */
    private function successResult(mixed $data, array $json, bool $includeWarnings = true): array
    {
        $result = [
            'status' => true,
            'resultCode' => 0,
            'resultData' => $data,
        ];

        if ($includeWarnings && isset($json['warnings']) && is_array($json['warnings']) && $json['warnings'] !== []) {
            $result['warnings'] = $json['warnings'];
        }

        return $result;
    }

    /**
     * Build the standard three-key error envelope.
     *
     * @param int $code Result code.
     * @param string $message Persian user-facing message.
     * @return array{status: bool, resultCode: int, resultData: string} Standard error response.
     */
    private static function error(int $code, string $message): array
    {
        return [
            'status' => false,
            'resultCode' => $code,
            'resultData' => $message,
        ];
    }
}

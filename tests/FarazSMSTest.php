<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use jamal13647850\smsapi\AbstractGateway;
use jamal13647850\smsapi\FarazSMS;
use jamal13647850\smsapi\IppanelSMS;
use jamal13647850\smsapi\SMS;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test double for FarazSMS: records every built request and replays queued transport facts.
 *
 * No network call is ever made: httpRequest() is overridden to return canned arrays.
 */
class FakeFarazSMS extends FarazSMS
{
    /** @var array<int, array{method: string, url: string, headers: array<int, string>, body: ?string}> */
    public array $requests = [];

    /** @var array<int, array{errno: int, error: string, httpCode: int, body: string}> */
    private array $responses = [];

    public function __construct(
        string $apiKey = 'dummy-key-for-unit-tests',
        string $lineNumber = '3000500600',
        string $baseUrl = FarazSMS::DEFAULT_BASE_URL,
        string $numberFormat = FarazSMS::NUMBER_FORMAT_ENGLISH,
        int $timeoutSeconds = FarazSMS::DEFAULT_TIMEOUT
    ) {
        parent::__construct($apiKey, $lineNumber, $baseUrl, $numberFormat, $timeoutSeconds);
    }

    /**
     * @param array{errno: int, error: string, httpCode: int, body: string} $transport
     */
    public function queue(array $transport): void
    {
        $this->responses[] = $transport;
    }

    protected function httpRequest(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];

        if ($this->responses === []) {
            throw new RuntimeException('FakeFarazSMS: no queued response for ' . $method . ' ' . $url);
        }

        return array_shift($this->responses);
    }

    public function exposeOptions(string $method, string $url, array $headers, ?string $body): array
    {
        return parent::buildCurlOptions($method, $url, $headers, $body);
    }

    public function exposeGenerateIdempotencyKey(): string
    {
        return $this->generateIdempotencyKey();
    }
}

/**
 * Subclass that switches the plain-send mode to the peer-to-peer fallback.
 */
class PeerFarazSMS extends FakeFarazSMS
{
    protected function plainSendMode(): string
    {
        return FarazSMS::PLAIN_SEND_MODE_PEER_TO_PEER;
    }
}

/**
 * Subclass that only adds an unrelated helper method; the plain-send endpoint must stay unchanged.
 */
class HelperOnlyFarazSMS extends FakeFarazSMS
{
    public function helperMarker(): string
    {
        return 'helper-only';
    }
}

/**
 * Subclass whose transport layer throws a PHP Error (not an Exception) to prove getSMSStatus() guards against Throwable.
 */
class ErrorThrowingFarazSMS extends FakeFarazSMS
{
    protected function httpRequest(string $method, string $url, array $headers, ?string $body): array
    {
        throw new \Error('boom');
    }
}

/**
 * Offline unit suite for the official FarazSMS (IranPayamak) driver.
 *
 * Deterministic and isolated: the transport seam is replaced by FakeFarazSMS, so no socket is
 * opened, no environment variable is read and no credential is used beyond obvious placeholders.
 */
final class FarazSMSTest extends TestCase
{
    private const KEY = 'dummy-key-for-unit-tests';
    private const LINE = '3000500600';
    private const BASE = 'https://api.iranpayamak.com';
    private const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private const ERR_EMPTY_MESSAGE = 'متن پیام نمی‌تواند خالی باشد.';
    private const ERR_EMPTY_BODY = 'پاسخ خالی از سرویس‌دهنده پیامک دریافت شد.';
    private const ERR_INVALID_JSON = 'پاسخ سرویس‌دهنده پیامک JSON معتبر نیست.';
    private const ERR_INVALID_STRUCTURE = 'ساختار پاسخ سرویس‌دهنده پیامک نامعتبر است.';
    private const ERR_REDIRECT = 'ریدایرکت غیرمنتظره از سوی سرویس‌دهنده پیامک؛ درخواست متوقف شد.';
    private const ERR_PROVIDER_REJECTED = 'سرویس‌دهنده پیامک درخواست را رد کرد';
    private const ERR_TRANSPORT_PREFIX = 'خطا در ارتباط با سرویس‌دهنده پیامک: ';
    private const ERR_JSON_ENCODE = 'پیام یا داده ارسالی قابل تبدیل به JSON معتبر نیست.';
    private const ERR_RECIPIENT_ROW = 'شماره گیرنده در ردیف %d نامعتبر است.';
    private const ERR_RECIPIENTS_REQUIRED = 'حداقل یک شماره گیرنده الزامی است.';
    private const ERR_INVALID_RECIPIENT = 'شماره گیرنده نامعتبر است.';
    private const ERR_EMPTY_PATTERN_CODE = 'کد الگو نمی‌تواند خالی باشد.';
    private const ERR_PATTERN_ATTRIBUTES = 'ویژگی‌های الگو باید آرایه‌ای کلیددار از نام متغیرها به مقادیر ساده (رشته، عدد یا بولین) باشد.';
    private const ERR_INVALID_IDEMPOTENCY_KEY = 'کلید Idempotency-Key نامعتبر است؛ طول آن باید بین ۸ تا ۱۲۸ کاراکتر و شامل حروف لاتین، ارقام و نویسه‌های . _ : - باشد.';
    private const ERR_MULTI_EMPTY = 'حداقل یک پیام برای ارسال الزامی است.';
    private const ERR_MULTI_TOO_MANY = 'حداکثر ۱۰۰۰ پیام در هر درخواست مجاز است.';
    private const ERR_MULTI_ROW_MESSAGE = 'متن پیام در ردیف %d نمی‌تواند خالی باشد.';
    private const ERR_INVALID_PAGE = 'شماره صفحه باید حداقل ۱ باشد.';
    private const ERR_INVALID_LIMIT = 'تعداد آیتم‌های هر صفحه باید بین ۱ تا ۱۰۰ باشد.';
    private const ERR_INVALID_RECEIVER_COUNT = 'تعداد گیرندگان باید حداقل ۱ باشد.';
    private const ERR_INVALID_LINE = 'شماره خط نامعتبر است؛ شماره خط باید فقط شامل ارقام 0 تا 9 باشد.';
    private const ERR_INVALID_NUMBER_FORMAT = 'قالب شماره گیرندگان نامعتبر است؛ مقادیر مجاز: english یا persian.';
    private const ERR_INVALID_TIMEOUT = 'مهلت زمانی (timeoutSeconds) باید عددی بین 1 تا 120 باشد.';
    private const ERR_INVALID_API_KEY = 'کلید دسترسی (Api-Key) نامعتبر است؛ باید رشته‌ای غیرخالی از کاراکترهای قابل چاپ ASCII بدون فاصله باشد.';
    private const ERR_INVALID_BASE_URL = 'آدرس پایه (baseUrl) نامعتبر است؛ باید نشانی https معتبر بدون اطلاعات ورود، query یا fragment باشد؛ http فقط برای localhost، 127.0.0.1 و [::1] مجاز است.';
    private const ERR_CONTACT_UNKNOWN_KEY = 'کلید ناشناخته «%s» در اطلاعات مخاطب مجاز نیست.';
    private const ERR_CONTACT_PHONE_BOOK_ID = 'فیلد phone_book_id الزامی است و باید عدد صحیح مثبت باشد.';
    private const ERR_CONTACT_MOBILE = 'فیلد mobile الزامی است و باید شماره موبایل معتبر ایرانی باشد.';
    private const ERR_CONTACT_NAME = 'فیلد name باید رشته باشد.';
    private const ERR_CONTACT_PREFIX = 'فیلد prefix نامعتبر است؛ مقادیر مجاز: man، woman، co، org.';
    private const ERR_CONTACT_ATTRIBUTES = 'فیلد attributes باید فهرستی از آیتم‌های دارای attribute_id (عدد صحیح مثبت) و value (رشته، عدد یا عدد اعشاری) باشد.';

    private const HTTP_400 = 'درخواست نامعتبر است.';
    private const HTTP_401 = 'کلید دسترسی (Api-Key) نامعتبر یا غیرفعال است.';
    private const HTTP_403 = 'دسترسی به این عملیات مجاز نیست.';
    private const HTTP_404 = 'منبع مورد نظر یافت نشد.';
    private const HTTP_409 = 'تداخل در پردازش درخواست (کد HTTP 409).';
    private const HTTP_422 = 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422).';
    private const HTTP_429 = 'تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.';
    private const HTTP_500 = 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 500).';
    private const HTTP_502 = 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 502).';
    private const HTTP_503 = 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 503).';

    private const REASON_INSUFFICIENT_BALANCE = 'موجودی کیف پول کافی نیست.';
    private const REASON_DUPLICATE_IN_PROGRESS = 'درخواست با همین شناسه در حال پردازش است؛ همان Idempotency-Key را دوباره ارسال کنید.';
    private const REASON_RATE_LIMITED = 'تعداد درخواست‌ها بیش از حد مجاز است؛ لطفاً کمی بعد دوباره تلاش کنید.';
    private const REASON_PROVIDER_UNAVAILABLE = 'سرویس‌دهنده پیامک موقتاً در دسترس نیست؛ لطفاً دوباره تلاش کنید.';

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array{errno: int, error: string, httpCode: int, body: string} ...$transports
     */
    private function fakeWith(array ...$transports): FakeFarazSMS
    {
        $fake = new FakeFarazSMS();
        foreach ($transports as $transport) {
            $fake->queue($transport);
        }

        return $fake;
    }

    /**
     * @return array{errno: int, error: string, httpCode: int, body: string}
     */
    private static function transport(string $body = '', int $httpCode = 200, int $errno = 0, string $error = ''): array
    {
        return ['errno' => $errno, 'error' => $error, 'httpCode' => $httpCode, 'body' => $body];
    }

    private static function encodeJson(mixed $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{errno: int, error: string, httpCode: int, body: string}
     */
    private static function jsonTransport(mixed $payload, int $httpCode = 200): array
    {
        return self::transport(self::encodeJson($payload), $httpCode);
    }

    /**
     * @param array<mixed>|null $warnings
     * @return array{errno: int, error: string, httpCode: int, body: string}
     */
    private static function success(mixed $data, ?array $warnings = null, int $httpCode = 200): array
    {
        $payload = ['status' => 'success', 'message' => null, 'data' => $data];
        if ($warnings !== null) {
            $payload['warnings'] = $warnings;
        }

        return self::jsonTransport($payload, $httpCode);
    }

    /**
     * @return array{errno: int, error: string, httpCode: int, body: string}
     */
    private static function providerError(int $httpCode, mixed $data = null, mixed $message = null, array $extra = []): array
    {
        return self::jsonTransport(['status' => 'error', 'message' => $message, 'data' => $data] + $extra, $httpCode);
    }

    /**
     * @param array<int, string> $statuses
     * @return array{errno: int, error: string, httpCode: int, body: string}
     */
    private static function statusPageTransport(array $statuses, int|string $lastPage = 1, int $currentPage = 1): array
    {
        $items = [];
        foreach ($statuses as $index => $status) {
            $items[] = ['id' => $index + 1, 'status' => $status];
        }

        return self::success([
            'current_page' => $currentPage,
            'data' => $items,
            'per_page' => 100,
            'total' => count($items),
            'last_page' => $lastPage,
        ]);
    }

    private function assertErrorEnvelope(array $result, int $code, string $message, string $context = ''): void
    {
        $this->assertSame(
            ['status' => false, 'resultCode' => $code, 'resultData' => $message],
            $result,
            'The error envelope must contain exactly the three standard keys.'
                . ($context !== '' ? ' [' . $context . ']' : '')
        );
    }

    /**
     * @param array{method: string, url: string, headers: array<int, string>, body: ?string} $request
     */
    private function assertWriteHeaders(array $request, ?string $expectedIdempotencyKey = null): void
    {
        $headers = $request['headers'];
        $this->assertCount(4, $headers);
        $this->assertSame('Api-Key: ' . self::KEY, $headers[0]);
        $this->assertSame('Accept: application/json', $headers[1]);
        $this->assertSame('Content-Type: application/json', $headers[2]);
        $this->assertStringStartsWith('Idempotency-Key: ', $headers[3]);
        $key = substr($headers[3], strlen('Idempotency-Key: '));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/D', $key);
        if ($expectedIdempotencyKey !== null) {
            $this->assertSame($expectedIdempotencyKey, $key);
        }
    }

    /**
     * @param array{method: string, url: string, headers: array<int, string>, body: ?string} $request
     */
    private function assertGetHeaders(array $request): void
    {
        $this->assertSame(
            ['Api-Key: ' . self::KEY, 'Accept: application/json'],
            $request['headers']
        );
    }

    private function assertRequestDoesNotLeakKey(array $result, string $key = self::KEY): void
    {
        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString($key, $encoded);
        if (isset($result['resultData']) && is_string($result['resultData'])) {
            $this->assertStringNotContainsString($key, $result['resultData']);
        }
    }

    // ------------------------------------------------------------------
    // 1. Constructor and configuration
    // ------------------------------------------------------------------
    // Pins the official base URL/endpoint, source-level guards (no legacy ippanel
    // remnants and no ext-mbstring calls), strict constructor validation and URL policy,
    // the SensitiveParameter attribute, and that the API key is masked in debug output
    // and never leaks through exceptions or serialization.

    public function testDefaultBaseUrlIsOfficialIranPayamakHost(): void
    {
        $this->assertSame('https://api.iranpayamak.com', FarazSMS::DEFAULT_BASE_URL);
        $this->assertSame('/ws/v1/sms/simple', FarazSMS::ENDPOINT_SMS_SIMPLE);
    }

    public function testFarazSmsSourceContainsNoIppanelRemnants(): void
    {
        $path = dirname(__DIR__) . '/src/FarazSMS.php';
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines, 'src/FarazSMS.php must be readable.');
        $this->assertNotEmpty($lines);

        $source = strtolower(implode("\n", $lines));
        foreach (['ippanel.com', 'services.jspd', 'patterns/pattern', 'uname', 'op=credit'] as $needle) {
            $this->assertStringNotContainsString($needle, $source, 'Legacy ippanel remnant found in src/FarazSMS.php: ' . $needle);
        }
    }

    public function testFarazSmsSourceDoesNotCallMbstringFunctions(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/src/FarazSMS.php');
        $this->assertIsString($source);
        $this->assertDoesNotMatchRegularExpression(
            '/\bmb_[a-z0-9_]+\s*\(/i',
            $source,
            'src/FarazSMS.php must not depend on ext-mbstring (composer.json does not require it).'
        );
    }

    public function testComposerRequirementsDoNotIncludeMbstring(): void
    {
        $raw = file_get_contents(dirname(__DIR__) . '/composer.json');
        $this->assertIsString($raw);
        $composer = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($composer);
        $this->assertArrayHasKey('require', $composer);
        $this->assertIsArray($composer['require']);
        $this->assertArrayNotHasKey('ext-mbstring', $composer['require']);
        foreach (array_keys($composer['require']) as $package) {
            $this->assertStringNotContainsString('mbstring', strtolower((string) $package));
        }
    }

    public function testConstructorAcceptsValidConfigurationAndStripsTrailingSlashes(): void
    {
        $fake = new FakeFarazSMS();
        $info = $fake->__debugInfo();
        $this->assertSame(
            [
                'apiKey' => '***',
                'lineNumber' => self::LINE,
                'baseUrl' => self::BASE,
                'numberFormat' => 'english',
                'timeoutSeconds' => 30,
            ],
            $info
        );
        $this->assertSame(array_keys($info), ['apiKey', 'lineNumber', 'baseUrl', 'numberFormat', 'timeoutSeconds']);
    }

    public function testConstructorAcceptsBoundaryTimeoutsAndPersianFormat(): void
    {
        $min = new FakeFarazSMS(self::KEY, self::LINE, self::BASE, FarazSMS::NUMBER_FORMAT_PERSIAN, 1);
        $this->assertSame('persian', $min->__debugInfo()['numberFormat']);
        $this->assertSame(1, $min->__debugInfo()['timeoutSeconds']);

        $max = new FakeFarazSMS(self::KEY, self::LINE, self::BASE, FarazSMS::NUMBER_FORMAT_ENGLISH, 120);
        $this->assertSame(120, $max->__debugInfo()['timeoutSeconds']);
        $this->assertSame('english', $max->__debugInfo()['numberFormat']);
    }

    public function testConstructorSignatureDeclaresSensitiveApiKeyAndDefaults(): void
    {
        $method = new ReflectionMethod(FarazSMS::class, '__construct');
        $params = $method->getParameters();
        $this->assertCount(5, $params);
        $this->assertSame(['apiKey', 'lineNumber', 'baseUrl', 'numberFormat', 'timeoutSeconds'], array_map(
            static fn (ReflectionParameter $p): string => $p->getName(),
            $params
        ));
        $this->assertSame(['string', 'string', 'string', 'string', 'int'], array_map(
            static fn (ReflectionParameter $p): string => (string) $p->getType(),
            $params
        ));

        $attributes = $params[0]->getAttributes(SensitiveParameter::class);
        $this->assertCount(1, $attributes, 'The API key parameter must carry #[SensitiveParameter].');
        $this->assertSame(SensitiveParameter::class, $attributes[0]->getName());

        $this->assertFalse($params[0]->isOptional());
        $this->assertFalse($params[1]->isOptional());
        $this->assertSame('https://api.iranpayamak.com', $params[2]->getDefaultValue());
        $this->assertSame('english', $params[3]->getDefaultValue());
        $this->assertSame(30, $params[4]->getDefaultValue());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidApiKeys(): array
    {
        return [
            'empty' => [''],
            'space' => ['has space'],
            'leading space' => [' leading'],
            'trailing space' => ['trailing '],
            'LF' => ["line\nbreak"],
            'CR' => ["carriage\rreturn"],
            'CRLF' => ["line\r\nbreak"],
            'tab' => ["tab\tkey"],
            'BEL control' => ["bell\x07key"],
            'DEL control' => ["del\x7Fkey"],
            'NUL control' => ["nul\x00key"],
            'non-ASCII Persian' => ['کلید-غیر-اسکی'],
            'non-ASCII accent' => ['key-é'],
        ];
    }

    #[DataProvider('invalidApiKeys')]
    public function testConstructorRejectsInvalidApiKey(string $apiKey): void
    {
        try {
            new FarazSMS($apiKey, self::LINE);
            $this->fail('Expected InvalidArgumentException for an invalid API key.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::ERR_INVALID_API_KEY, $e->getMessage());
            if ($apiKey !== '') {
                $this->assertStringNotContainsString($apiKey, $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidLineNumbers(): array
    {
        return [
            'empty' => [''],
            'space only' => [' '],
            'letters' => ['abc'],
            'dash' => ['3000-500'],
            'inner space' => ['3000 500'],
            'Persian digits' => ['۳۰۰۰۵۰۰۶۰۰'],
            'plus sign' => ['+3000500600'],
            'trailing newline' => ["3000500600\n"],
            'leading space' => [' 3000500600'],
            'trailing space' => ['3000500600 '],
            'decimal' => ['12.34'],
            'hex' => ['0x10'],
        ];
    }

    #[DataProvider('invalidLineNumbers')]
    public function testConstructorRejectsInvalidLineNumber(string $lineNumber): void
    {
        try {
            new FarazSMS(self::KEY, $lineNumber);
            $this->fail('Expected InvalidArgumentException for an invalid line number.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::ERR_INVALID_LINE, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidNumberFormats(): array
    {
        return [
            'french' => ['french'],
            'upper ENGLISH' => ['ENGLISH'],
            'capitalised Persian' => ['Persian'],
            'empty' => [''],
            'leading space' => [' english'],
            'trailing space' => ['persian '],
            'capitalised English' => ['English'],
        ];
    }

    #[DataProvider('invalidNumberFormats')]
    public function testConstructorRejectsInvalidNumberFormat(string $format): void
    {
        try {
            new FarazSMS(self::KEY, self::LINE, self::BASE, $format);
            $this->fail('Expected InvalidArgumentException for an invalid number format.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::ERR_INVALID_NUMBER_FORMAT, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function invalidTimeouts(): array
    {
        return [
            'zero' => [0],
            'negative one' => [-1],
            'negative max' => [-120],
            'one above max' => [121],
            'very large' => [1000],
        ];
    }

    #[DataProvider('invalidTimeouts')]
    public function testConstructorRejectsInvalidTimeout(int $timeout): void
    {
        try {
            new FarazSMS(self::KEY, self::LINE, self::BASE, FarazSMS::NUMBER_FORMAT_ENGLISH, $timeout);
            $this->fail('Expected InvalidArgumentException for an invalid timeout.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::ERR_INVALID_TIMEOUT, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedBaseUrls(): array
    {
        return [
            'official default' => ['https://api.iranpayamak.com', 'https://api.iranpayamak.com'],
            'official single slash' => ['https://api.iranpayamak.com/', 'https://api.iranpayamak.com'],
            'official many slashes' => ['https://api.iranpayamak.com///', 'https://api.iranpayamak.com'],
            'other https host' => ['https://example.com', 'https://example.com'],
            'https host with port and path' => ['https://example.com:8443/panel/', 'https://example.com:8443/panel'],
            'loopback 127.0.0.1 http port' => ['http://127.0.0.1:8080', 'http://127.0.0.1:8080'],
            'loopback 127.0.0.1 trailing slash' => ['http://127.0.0.1:8080/', 'http://127.0.0.1:8080'],
            'localhost http' => ['http://localhost', 'http://localhost'],
            'localhost http port slash' => ['http://localhost:8080/', 'http://localhost:8080'],
            'localhost http upper case' => ['http://LOCALHOST', 'http://LOCALHOST'],
            'ipv6 loopback http' => ['http://[::1]', 'http://[::1]'],
            'ipv6 loopback http port slash' => ['http://[::1]:8080/', 'http://[::1]:8080'],
            'upper case https scheme' => ['HTTPS://api.iranpayamak.com/', 'HTTPS://api.iranpayamak.com'],
        ];
    }

    #[DataProvider('acceptedBaseUrls')]
    public function testConstructorAcceptsBaseUrlPolicy(string $baseUrl, string $expectedStored): void
    {
        $fake = new FakeFarazSMS(self::KEY, self::LINE, $baseUrl);
        $this->assertSame($expectedStored, $fake->__debugInfo()['baseUrl']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedBaseUrls(): array
    {
        return [
            'empty' => [''],
            'space only' => [' '],
            'plain http non-loopback' => ['http://example.com'],
            'plain http official host' => ['http://api.iranpayamak.com'],
            'localhost lookalike' => ['http://localhost.evil.com'],
            'other 127 address' => ['http://127.0.0.2'],
            'any address' => ['http://0.0.0.0'],
            'other ipv6 loopback' => ['http://[::2]'],
            'ftp scheme' => ['ftp://example.com'],
            'ftp localhost' => ['ftp://localhost'],
            'missing scheme' => ['api.iranpayamak.com'],
            'protocol relative' => ['//api.iranpayamak.com'],
            'https without host' => ['https://'],
            'https slash only' => ['https:///'],
            'user and password' => ['https://user:pass@api.iranpayamak.com'],
            'user only' => ['https://user@api.iranpayamak.com'],
            'password only' => ['https://:pass@api.iranpayamak.com'],
            'userinfo disguised loopback' => ['http://127.0.0.1@evil.com'],
            'query' => ['https://api.iranpayamak.com?x=1'],
            'slash then query' => ['https://api.iranpayamak.com/?x=1'],
            'fragment' => ['https://api.iranpayamak.com#frag'],
            'leading space' => [' https://api.iranpayamak.com'],
            'trailing newline' => ["https://api.iranpayamak.com\n"],
            'inner tab' => ["https://api.iranpayamak.com\t"],
            'inner space' => ['https://api.iranpayamak.com/a b'],
            'data scheme' => ['data:text/plain,hello'],
            'file scheme' => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('rejectedBaseUrls')]
    public function testConstructorRejectsBaseUrlPolicy(string $baseUrl): void
    {
        try {
            new FarazSMS(self::KEY, self::LINE, $baseUrl);
            $this->fail('Expected InvalidArgumentException for a disallowed base URL.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::ERR_INVALID_BASE_URL, $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testExceptionMessagesNeverContainApiKey(): void
    {
        $secret = 'dummy-key-for-unit-tests';
        $attempts = [
            static fn () => new FarazSMS($secret, 'bad-line'),
            static fn () => new FarazSMS($secret, self::LINE, 'http://example.com'),
            static fn () => new FarazSMS($secret, self::LINE, self::BASE, 'french'),
            static fn () => new FarazSMS($secret, self::LINE, self::BASE, 'english', 0),
            static fn () => new FarazSMS($secret . ' with space', self::LINE),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail('Attempt ' . $index . ' should have thrown InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString($secret, $e->getMessage());
                $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            }
        }
    }

    public function testDebugInfoMasksApiKeyInDumpOutput(): void
    {
        $fake = new FakeFarazSMS();
        $info = $fake->__debugInfo();
        $this->assertSame('***', $info['apiKey']);

        $printed = print_r($fake, true);
        $this->assertStringNotContainsString(self::KEY, $printed);
        $this->assertStringContainsString('***', $printed);

        ob_start();
        var_dump($fake);
        $dumped = (string) ob_get_clean();
        $this->assertStringNotContainsString(self::KEY, $dumped);
        $this->assertStringContainsString('***', $dumped);
    }

    public function testSerializeThrowsLogicExceptionWithoutLeakingApiKey(): void
    {
        $secret = 'super-secret-key-12345';
        $gateway = new FakeFarazSMS($secret);

        try {
            serialize($gateway);
            $this->fail('serialize() must be refused for FarazSMS instances.');
        } catch (\LogicException $e) {
            $this->assertSame('FarazSMS instances hold an API key and cannot be serialized.', $e->getMessage());
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testUnserializeThrowsLogicExceptionWithoutLeakingApiKey(): void
    {
        $secret = 'super-secret-key-12345';
        $payload = 'O:' . strlen(FarazSMS::class) . ':"' . FarazSMS::class . '":0:{}';

        try {
            unserialize($payload);
            $this->fail('unserialize() must be refused for FarazSMS instances.');
        } catch (\LogicException $e) {
            $this->assertSame('FarazSMS instances hold an API key and cannot be unserialized.', $e->getMessage());
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 2. cURL transport options
    // ------------------------------------------------------------------
    // Pins the transport posture: TLS verification on (peer + host), redirects never
    // followed, response returned as a string, protocol restricted to HTTPS except for
    // http loopback base URLs, and connect timeout capped at 10 seconds.

    public function testCurlOptionsForHttpsBaseUrlPost(): void
    {
        $fake = new FakeFarazSMS();
        $headers = [
            'Api-Key: ' . self::KEY,
            'Accept: application/json',
            'Content-Type: application/json',
            'Idempotency-Key: order-1234-retry-2',
        ];
        $body = '{"text":"سلام"}';
        $options = $fake->exposeOptions('POST', self::BASE . FarazSMS::ENDPOINT_SMS_SIMPLE, $headers, $body);

        $this->assertTrue($options[CURLOPT_RETURNTRANSFER]);
        $this->assertFalse($options[CURLOPT_HEADER]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertNotSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(30, $options[CURLOPT_TIMEOUT]);
        $this->assertSame(10, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame('', $options[CURLOPT_ENCODING]);
        $this->assertSame('sms-api-farazsms/2.0', $options[CURLOPT_USERAGENT]);
        $this->assertSame(FarazSMS::USER_AGENT, $options[CURLOPT_USERAGENT]);
        $this->assertSame($headers, $options[CURLOPT_HTTPHEADER]);
        $this->assertTrue($options[CURLOPT_POST]);
        $this->assertSame($body, $options[CURLOPT_POSTFIELDS]);
    }

    public function testCurlOptionsForHttpsBaseUrlGetOmitsPostFields(): void
    {
        $fake = new FakeFarazSMS();
        $headers = ['Api-Key: ' . self::KEY, 'Accept: application/json'];
        $options = $fake->exposeOptions('GET', self::BASE . FarazSMS::ENDPOINT_BALANCE, $headers, null);

        $this->assertTrue($options[CURLOPT_RETURNTRANSFER]);
        $this->assertFalse($options[CURLOPT_HEADER]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(30, $options[CURLOPT_TIMEOUT]);
        $this->assertSame(10, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame('', $options[CURLOPT_ENCODING]);
        $this->assertSame('sms-api-farazsms/2.0', $options[CURLOPT_USERAGENT]);
        $this->assertSame($headers, $options[CURLOPT_HTTPHEADER]);
        $this->assertArrayNotHasKey(CURLOPT_POST, $options);
        $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options);
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function connectTimeoutCases(): array
    {
        return [
            'timeout 1' => [1, 1],
            'timeout 5' => [5, 5],
            'timeout 10' => [10, 10],
            'timeout 11' => [11, 10],
            'timeout 30' => [30, 10],
            'timeout 60' => [60, 10],
            'timeout 120' => [120, 10],
        ];
    }

    #[DataProvider('connectTimeoutCases')]
    public function testConnectTimeoutIsCappedAtTenSeconds(int $timeout, int $expectedConnect): void
    {
        $fake = new FakeFarazSMS(self::KEY, self::LINE, self::BASE, FarazSMS::NUMBER_FORMAT_ENGLISH, $timeout);
        $options = $fake->exposeOptions('GET', self::BASE . FarazSMS::ENDPOINT_INBOX, ['Api-Key: ' . self::KEY, 'Accept: application/json'], null);
        $this->assertSame($timeout, $options[CURLOPT_TIMEOUT]);
        $this->assertSame($expectedConnect, $options[CURLOPT_CONNECTTIMEOUT]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function loopbackUrls(): array
    {
        return [
            '127.0.0.1 with port' => ['http://127.0.0.1:8080', 'http://127.0.0.1:8080/ws/v1/inbox'],
            'localhost with port' => ['http://localhost:9000', 'http://localhost:9000/ws/v1/inbox'],
            'ipv6 loopback with port' => ['http://[::1]:8080', 'http://[::1]:8080/ws/v1/inbox'],
            'localhost without port' => ['http://localhost', 'http://localhost/ws/v1/inbox'],
        ];
    }

    #[DataProvider('loopbackUrls')]
    public function testLoopbackHttpBaseUrlAllowsHttpAndHttpsProtocols(string $baseUrl, string $requestUrl): void
    {
        $fake = new FakeFarazSMS(self::KEY, self::LINE, $baseUrl);
        $options = $fake->exposeOptions('GET', $requestUrl, ['Api-Key: ' . self::KEY, 'Accept: application/json'], null);

        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
    }

    public function testLoopbackBaseUrlRequestsStillUseHttpScheme(): void
    {
        $fake = new FakeFarazSMS(self::KEY, self::LINE, 'http://127.0.0.1:8080/');
        $fake->queue(self::success(['balanceAmount' => 1]));
        $this->assertSame(1, $fake->getCredit());
        $this->assertSame('http://127.0.0.1:8080/ws/v1/account/balance', $fake->requests[0]['url']);
    }

    // ------------------------------------------------------------------
    // 3/4. Request shape and response envelope
    // ------------------------------------------------------------------
    // Pins the request/envelope contract: GET vs POST headers and empty bodies, error
    // classification order (transport, redirect 3xx, HTTP >= 400 before body inspection,
    // then empty/invalid JSON/envelope), Persian error mapping and reason precedence,
    // 422 validation-detail rules, and sanitisation/redaction/truncation of provider text.

    public function testGetRequestsCarryOnlyApiKeyAndAcceptHeaders(): void
    {
        $fake = $this->fakeWith(self::success(['balanceAmount' => 5000]));
        $fake->getCredit();

        $request = $fake->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/account/balance', $request['url']);
        $this->assertNull($request['body']);
        $this->assertGetHeaders($request);
        $this->assertStringNotContainsString(self::KEY, $request['url']);
        $this->assertStringNotContainsString('Api-Key', $request['url']);
    }

    public function testAllDefaultRequestsStartWithOfficialBaseUrl(): void
    {
        $fake = new FakeFarazSMS();
        $fake->queue(self::success(['id' => 1]));
        $fake->queue(self::success(['id' => 2]));
        $fake->queue(self::success([['id' => 3]]));
        $fake->queue(self::success(['balanceAmount' => 0]));
        $fake->queue(self::success(['current_page' => 1, 'data' => [], 'last_page' => 1, 'total' => 0]));
        $fake->queue(self::statusPageTransport(['delivered']));
        $fake->queue(self::success(null));
        $fake->queue(self::success([]));
        $fake->queue(self::success(['cost' => 1]));

        $fake->sendSMS('09120000000', 'سلام');
        $fake->sendSMSByPattern('09120000000', '', 'CODE', ['v' => 1]);
        $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام']);
        $fake->getCredit();
        $fake->receiveSMS();
        $fake->getSMSStatus(9);
        $fake->addContact(['phone_book_id' => 33, 'mobile' => '09123456781']);
        $fake->getLines();
        $fake->calculateCost('سلام', 1);

        $this->assertCount(9, $fake->requests);
        foreach ($fake->requests as $request) {
            $this->assertStringStartsWith('https://api.iranpayamak.com/ws/v1/', $request['url'], $request['url']);
            $this->assertStringNotContainsString(self::KEY, $request['url']);
        }
    }

    public function testTransportErrorReturnsMinusTwoWithCurlErrorText(): void
    {
        $fake = $this->fakeWith(self::transport('', 0, 6, 'Could not resolve host: api.iranpayamak.com'));
        $result = $fake->getLines();

        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'Could not resolve host: api.iranpayamak.com');
        $this->assertCount(1, $fake->requests);
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testTransportErrorWithoutMessageFallsBackToErrno(): void
    {
        $fake = $this->fakeWith(self::transport('', 0, 28, ''));
        $this->assertErrorEnvelope($fake->getLines(), -2, self::ERR_TRANSPORT_PREFIX . 'cURL error 28');

        $fake = $this->fakeWith(self::transport('{"status":"success","data":[],"message":null}', 200, 7, '  Connection refused  '));
        $this->assertErrorEnvelope($fake->getLines(), -2, self::ERR_TRANSPORT_PREFIX . 'Connection refused');
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}}>
     */
    public static function emptyBodyCases(): array
    {
        return [
            'HTTP 200 empty' => [self::transport('', 200)],
            'HTTP 204 empty' => [self::transport('', 204)],
        ];
    }

    #[DataProvider('emptyBodyCases')]
    public function testEmptyBodyReturnsMinusFive(array $transport): void
    {
        $fake = $this->fakeWith($transport);
        $this->assertErrorEnvelope($fake->getLines(), -5, self::ERR_EMPTY_BODY);
        $this->assertCount(1, $fake->requests);
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}}>
     */
    public static function invalidJsonCases(): array
    {
        return [
            'HTTP 200 plain text' => [self::transport('not-json', 200)],
            'HTTP 200 truncated object' => [self::transport('{"status":"success"', 200)],
            'HTTP 200 whitespace body' => [self::transport("   \n", 200)],
        ];
    }

    #[DataProvider('invalidJsonCases')]
    public function testInvalidJsonReturnsMinusThree(array $transport): void
    {
        $fake = $this->fakeWith($transport);
        $this->assertErrorEnvelope($fake->getLines(), -3, self::ERR_INVALID_JSON);
        $this->assertCount(1, $fake->requests);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function invalidEnvelopeBodies(): array
    {
        return [
            'empty object' => ['{}', 200],
            'missing status' => ['{"message":null,"data":null}', 200],
            'numeric status' => ['{"status":1,"message":null,"data":null}', 200],
            'boolean status' => ['{"status":true,"message":null,"data":null}', 200],
            'null status' => ['{"status":null,"message":null,"data":null}', 200],
            'unknown status string' => ['{"status":"ok","message":null,"data":null}', 200],
            'upper case SUCCESS' => ['{"status":"SUCCESS","message":null,"data":null}', 200],
            'JSON string scalar' => ['"success"', 200],
            'JSON null scalar' => ['null', 200],
            'JSON list' => ['[]', 200],
            'HTTP 100 valid status but non-2xx' => ['{"status":"success","message":null,"data":[]}', 100],
            'HTTP 0 valid status but non-2xx' => ['{"status":"success","message":null,"data":[]}', 0],
        ];
    }

    #[DataProvider('invalidEnvelopeBodies')]
    public function testInvalidEnvelopeReturnsMinusFour(string $body, int $httpCode): void
    {
        $fake = $this->fakeWith(self::transport($body, $httpCode));
        $this->assertErrorEnvelope($fake->getLines(), -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    /**
     * HTTP >= 400 always reports the HTTP status code; -5/-3/-4 never apply there.
     * When the body is not a usable envelope (empty, HTML, plain text, non-object JSON,
     * unknown status) or the provider left no usable message, the generic
     * httpStatusMessage() text is returned. A valid envelope on HTTP >= 400 only enriches it.
     *
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}, 1: int, 2: string}>
     */
    public static function httpErrorWithUnusableBodyCases(): array
    {
        return [
            // Empty bodies never become -5 on HTTP >= 400.
            '400 empty' => [self::transport('', 400), 400, self::HTTP_400],
            '401 empty' => [self::transport('', 401), 401, self::HTTP_401],
            '403 empty' => [self::transport('', 403), 403, self::HTTP_403],
            '404 empty' => [self::transport('', 404), 404, self::HTTP_404],
            '500 empty' => [self::transport('', 500), 500, self::HTTP_500],
            // Non-JSON bodies never become -3 on HTTP >= 400.
            '429 HTML' => [self::transport('<html><body>Too Many Requests</body></html>', 429), 429, self::HTTP_429],
            '500 HTML' => [self::transport('<html>Server error</html>', 500), 500, self::HTTP_500],
            '500 truncated JSON' => [self::transport('{"status":"error","message":"boom"', 500), 500, self::HTTP_500],
            '502 HTML' => [self::transport('<html><body>Bad gateway</body></html>', 502), 502, self::HTTP_502],
            '422 plain text' => [self::transport('Validation failed', 422), 422, self::HTTP_422],
            // Valid JSON that is not an envelope never becomes -4 on HTTP >= 400.
            '503 empty object' => [self::transport('{}', 503), 503, self::HTTP_503],
            '503 JSON list' => [self::transport('[]', 503), 503, self::HTTP_503],
            '503 JSON scalar null' => [self::transport('null', 503), 503, self::HTTP_503],
            '503 JSON string' => [self::transport('"oops"', 503), 503, self::HTTP_503],
            '500 unknown status envelope' => [self::transport('{"status":"weird","message":null,"data":null}', 500), 500, self::HTTP_500],
            '404 status ok envelope' => [self::transport('{"status":"ok","data":null}', 404), 404, self::HTTP_404],
            // A valid envelope without usable detail keeps the generic message only.
            '400 whitespace provider message' => [self::transport('{"status":"error","message":"   ","data":null}', 400), 400, self::HTTP_400],
            // A valid envelope on HTTP >= 400 enriches the status message as before.
            '500 valid error envelope with message' => [self::transport('{"status":"error","message":"boom","data":null}', 500), 500, self::HTTP_500 . ' (boom)'],
            '500 valid success envelope' => [self::transport('{"status":"success","message":null,"data":[]}', 500), 500, self::HTTP_500],
            '500 valid envelope with mapped reason' => [self::jsonTransport(['status' => 'error', 'message' => 'ignored', 'data' => ['reason' => 'insufficient_balance']], 500), 500, self::REASON_INSUFFICIENT_BALANCE],
            '422 valid envelope with field detail' => [self::providerError(422, ['field' => ['The field is required.']], 'ignored'), 422, self::HTTP_422 . ' (The field is required.)'],
        ];
    }

    #[DataProvider('httpErrorWithUnusableBodyCases')]
    public function testHttpErrorStatusesWithUnusableBodyKeepHttpCodeAndGenericMessage(array $transport, int $httpCode, string $expectedMessage): void
    {
        $fake = $this->fakeWith($transport);
        $result = $fake->getLines();

        // assertErrorEnvelope() pins the exact 3-key envelope: status=false, resultCode=HTTP code, exact resultData.
        $this->assertErrorEnvelope($result, $httpCode, $expectedMessage);
        $this->assertCount(1, $fake->requests);
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testRedirectStatusCodesAreReturnedWithoutFollowing(): void
    {
        $bodies = [
            '',
            '<html>Moved</html>',
            '{"status":"success","message":null,"data":[]}',
        ];

        foreach ([301, 302, 303, 307, 308] as $code) {
            foreach ($bodies as $body) {
                $fake = $this->fakeWith(self::transport($body, $code));
                $result = $fake->getLines();

                $this->assertErrorEnvelope($result, $code, self::ERR_REDIRECT);
                $this->assertCount(1, $fake->requests, 'A redirect response must never trigger a second request.');
            }
        }
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function httpStatusCases(): array
    {
        return [
            '400' => [400, self::HTTP_400],
            '401' => [401, self::HTTP_401],
            '403' => [403, self::HTTP_403],
            '404' => [404, self::HTTP_404],
            '409' => [409, self::HTTP_409],
            '429' => [429, self::HTTP_429],
            '418 other 4xx' => [418, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 418).'],
            '450 other 4xx' => [450, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 450).'],
            '500' => [500, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 500).'],
            '502' => [502, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 502).'],
            '503' => [503, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 503).'],
            '599' => [599, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 599).'],
        ];
    }

    #[DataProvider('httpStatusCases')]
    public function testHttpErrorStatusesMapToBasePersianMessages(int $httpCode, string $expectedMessage): void
    {
        $fake = $this->fakeWith(self::providerError($httpCode, null, null));
        $this->assertErrorEnvelope($fake->getLines(), $httpCode, $expectedMessage);
        $this->assertCount(1, $fake->requests);
    }

    public function testHttp401WithProviderMessageAppendsDetailInParentheses(): void
    {
        $fake = $this->fakeWith(self::transport(
            '{"status":"error","data":null,"message":"Unauthorized"}',
            401
        ));
        $result = $fake->getLines();

        $this->assertErrorEnvelope($result, 401, self::HTTP_401 . ' (Unauthorized)');
        $this->assertCount(1, $fake->requests);
    }

    public function testHttpErrorStatusAppendsTrimmedProviderMessageInParentheses(): void
    {
        $fake = $this->fakeWith(self::providerError(403, null, '  Forbidden action  '));
        $this->assertErrorEnvelope($fake->getLines(), 403, self::HTTP_403 . ' (Forbidden action)');

        $fake = $this->fakeWith(self::providerError(500, ['field' => ['ignored for non 422']], 'Database down'));
        $this->assertErrorEnvelope(
            $fake->getLines(),
            500,
            'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 500). (Database down)'
        );
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function errorReasonCases(): array
    {
        return [
            'insufficient_balance on 400' => [400, 'insufficient_balance', self::REASON_INSUFFICIENT_BALANCE],
            'insufficient_balance on 402' => [402, 'insufficient_balance', self::REASON_INSUFFICIENT_BALANCE],
            'duplicate_in_progress on 409' => [409, 'duplicate_in_progress', self::REASON_DUPLICATE_IN_PROGRESS],
            'rate_limited on 429' => [429, 'rate_limited', self::REASON_RATE_LIMITED],
            'provider_unavailable on 503' => [503, 'provider_unavailable', self::REASON_PROVIDER_UNAVAILABLE],
            'queue_unavailable on 503' => [503, 'queue_unavailable', self::REASON_PROVIDER_UNAVAILABLE],
        ];
    }

    #[DataProvider('errorReasonCases')]
    public function testErrorReasonMapReturnsPersianMessages(int $httpCode, string $reason, string $expectedMessage): void
    {
        $fake = $this->fakeWith(self::providerError(
            $httpCode,
            ['reason' => $reason, 'field' => 'value'],
            'Provider English message should not be appended'
        ));
        $result = $fake->getLines();

        $this->assertErrorEnvelope($result, $httpCode, $expectedMessage);
    }

    public function testUnknownOrNonStringReasonFallsBackToHttpMap(): void
    {
        $fake = $this->fakeWith(self::providerError(400, ['reason' => 'teapot'], null));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400);

        $fake = $this->fakeWith(self::providerError(400, ['reason' => 123], null));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400);

        $fake = $this->fakeWith(self::providerError(400, ['reason' => ['insufficient_balance']], 'bad request detail'));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400 . ' (bad request detail)');

        $fake = $this->fakeWith(self::providerError(400, 'insufficient_balance', null));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400);
    }

    public function testValidationError422SingleFieldMatchesSpecExample(): void
    {
        $fake = $this->fakeWith(self::transport(
            '{"status":"error","message":"The bank card id field is required.","data":{"bank_card_id":["The bank card id field is required."]}}',
            422
        ));
        $result = $fake->getLines();

        $this->assertErrorEnvelope(
            $result,
            422,
            'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (The bank card id field is required.)'
        );
    }

    public function testValidationError422JoinsAtMostFiveFieldMessages(): void
    {
        $data = [
            'field1' => ['Message one.'],
            'field2' => ['Message two.'],
            'field3' => ['Message three.'],
            'field4' => ['Message four.'],
            'field5' => ['Message five.'],
            'field6' => ['Message six.'],
            'field7' => ['Message seven.'],
        ];
        $fake = $this->fakeWith(self::providerError(422, $data, 'Top level message.'));
        $result = $fake->getLines();

        $this->assertErrorEnvelope(
            $result,
            422,
            'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (Message one.؛ Message two.؛ Message three.؛ Message four.؛ Message five.)'
        );
        $this->assertStringNotContainsString('Message six', $result['resultData']);
        $this->assertStringNotContainsString('Message seven', $result['resultData']);
        $this->assertStringNotContainsString('Top level message.', $result['resultData']);
    }

    public function testValidationError422FieldMessageExtractionRules(): void
    {
        // Blank/empty candidates are skipped, the first non-empty message per field is used and
        // direct string values are accepted; surrounding whitespace is trimmed.
        $data = [
            'a' => ['   ', ''],
            'b' => ['', '  ', ' First valid message. ', 'Second message ignored.'],
            'c' => ' Direct string message. ',
            'd' => [123, null, ' Fourth message. '],
        ];
        $fake = $this->fakeWith(self::providerError(422, $data, null));
        $result = $fake->getLines();

        $this->assertErrorEnvelope(
            $result,
            422,
            'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (First valid message.؛ Direct string message.؛ Fourth message.)'
        );
    }

    public function testValidationError422FallsBackToProviderMessage(): void
    {
        $fallbacks = [
            'null data' => [null, 'Top level message.'],
            'empty data' => [[], '  Top level message.  '],
            'numeric field data' => [['a' => [1, 2], 'b' => 5], 'Fallback from message'],
            'blank field data' => [['a' => ['   ']], 'Another fallback'],
        ];

        foreach ($fallbacks as $label => [$data, $message]) {
            $fake = $this->fakeWith(self::providerError(422, $data, $message));
            $this->assertErrorEnvelope(
                $fake->getLines(),
                422,
                'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (' . trim((string) $message) . ')',
                $label
            );
        }
    }

    public function testValidationError422WithoutAnyDetailUsesBaseMessageOnly(): void
    {
        $fake = $this->fakeWith(self::providerError(422, null, null));
        $this->assertErrorEnvelope($fake->getLines(), 422, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422).');

        $fake = $this->fakeWith(self::providerError(422, [], '   '));
        $this->assertErrorEnvelope($fake->getLines(), 422, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422).');

        $fake = $this->fakeWith(self::providerError(422, null, 12345));
        $this->assertErrorEnvelope($fake->getLines(), 422, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422).');
    }

    public function testErrorReasonMapTakesPrecedenceOn422(): void
    {
        $fake = $this->fakeWith(self::providerError(422, ['reason' => 'rate_limited', 'field' => ['Ignored']], 'Ignored'));
        $this->assertErrorEnvelope($fake->getLines(), 422, self::REASON_RATE_LIMITED);
    }

    public function testValidationError422SkipsReasonKeyInFieldDetail(): void
    {
        // An unmapped `reason` is never echoed as a field message; the detail falls back to the
        // envelope message, or stays empty when there is no message.
        $fake = $this->fakeWith(self::providerError(422, ['reason' => 'teapot', 'field' => ['Bad field.']], 'Top message.'));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, self::HTTP_422 . ' (Bad field.)', 'unmapped reason with field message');
        $this->assertStringNotContainsString('teapot', $result['resultData']);
        $this->assertStringNotContainsString('Top message.', $result['resultData']);

        $fake = $this->fakeWith(self::providerError(422, ['reason' => 'teapot'], 'Top message.'));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, self::HTTP_422 . ' (Top message.)', 'unmapped reason falls back to message');
        $this->assertStringNotContainsString('teapot', $result['resultData']);

        $fake = $this->fakeWith(self::providerError(422, ['reason' => 'teapot'], null));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, self::HTTP_422, 'unmapped reason without message');
        $this->assertStringNotContainsString('teapot', $result['resultData']);
        $this->assertStringEndsNotWith(')', $result['resultData']);

        $fake = $this->fakeWith(self::providerError(422, ['reason' => ['Not a field message'], 'field' => ['Real error.']], null));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, self::HTTP_422 . ' (Real error.)', 'reason array value is skipped too');
        $this->assertStringNotContainsString('Not a field message', $result['resultData']);
    }

    public function testErrorDetailIsTruncatedTo300CharactersAndControlCharsStripped(): void
    {
        $base422 = 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422).';

        // Control characters collapse into a single space and the text is trimmed.
        $fake = $this->fakeWith(self::providerError(422, ['field' => ["A\r\n\nB\tC\x07D"]], null));
        $this->assertErrorEnvelope($fake->getLines(), 422, $base422 . ' (A B C D)');

        $fake = $this->fakeWith(self::providerError(422, ['field' => ["\x01  padded text \x02"]], null));
        $this->assertErrorEnvelope($fake->getLines(), 422, $base422 . ' (padded text)');

        // Plain provider message (non-422) is sanitised the same way.
        $fake = $this->fakeWith(self::providerError(400, null, "Line1\nLine2\x7FLine3"));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400 . ' (Line1 Line2 Line3)');

        // Truncated to exactly 300 characters (multibyte-safe).
        $long = str_repeat('a', 350);
        $fake = $this->fakeWith(self::providerError(400, null, $long));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 400, self::HTTP_400 . ' (' . str_repeat('a', 300) . ')');

        $longPersian = str_repeat('س', 320);
        $fake = $this->fakeWith(self::providerError(400, null, $longPersian));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 400, self::HTTP_400 . ' (' . str_repeat('س', 300) . ')');

        // 4-byte UTF-8 characters (emoji outside the BMP) are counted as single characters too.
        $longEmoji = str_repeat('😀', 320);
        $fake = $this->fakeWith(self::providerError(400, null, $longEmoji));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 400, self::HTTP_400 . ' (' . str_repeat('😀', 300) . ')');

        // Joined 422 field messages longer than 300 characters are truncated after joining.
        $fields = [];
        for ($i = 1; $i <= 5; $i++) {
            $fields['field' . $i] = [str_repeat((string) $i, 80)];
        }
        $joined = implode('؛ ', array_map(static fn (array $v): string => $v[0], $fields));
        $this->assertSame(1, preg_match('/^.{0,300}/us', $joined, $matches));
        $expectedDetail = $matches[0];
        $fake = $this->fakeWith(self::providerError(422, $fields, null));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, $base422 . ' (' . $expectedDetail . ')');
        // 80 chars of "1", separator, 80 of "2", separator, 80 of "3", separator then 54 chars of "4".
        $this->assertStringEndsWith(str_repeat('4', 54) . ')', $result['resultData']);
    }

    public function testC1ControlCharactersAreStrippedFromDetail(): void
    {
        // C1 controls (U+0085 NEL, U+009B CSI, U+009D OSC) collapse into spaces like C0/DEL.
        $message = "A\u{0085}B\u{009B}C\u{009D}D";

        $fake = $this->fakeWith(self::providerError(400, null, $message));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400 . ' (A B C D)');

        $fake = $this->fakeWith(self::jsonTransport(['status' => 'error', 'message' => $message, 'data' => null], 200));
        $this->assertErrorEnvelope($fake->getLines(), -1, self::ERR_PROVIDER_REJECTED . ': A B C D');

        $fake = $this->fakeWith(self::providerError(422, ['field' => ["A\u{0085}B\u{009B}C\u{009D}D"]], null));
        $this->assertErrorEnvelope($fake->getLines(), 422, self::HTTP_422 . ' (A B C D)');

        // Transport error text is sanitised the same way.
        $fake = $this->fakeWith(self::transport('', 0, 6, "TLS\u{0085}failed\u{009B}now"));
        $this->assertErrorEnvelope($fake->getLines(), -2, self::ERR_TRANSPORT_PREFIX . 'TLS failed now');
    }

    public function testTransportErrorTextIsSanitisedCappedAndRedacted(): void
    {
        $secret = 'super-secret-key-12345';

        // Every occurrence of the configured API key is redacted.
        $fake = new FakeFarazSMS($secret);
        $fake->queue(self::transport('', 0, 6, 'TLS failed for key ' . $secret . ' (' . $secret . ')'));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'TLS failed for key *** (***)');
        $this->assertCount(1, $fake->requests);
        $this->assertRequestDoesNotLeakKey($result, $secret);

        // The default placeholder key is redacted too.
        $fake = new FakeFarazSMS();
        $fake->queue(self::transport('', 0, 6, 'bad key ' . self::KEY));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'bad key ***');
        $this->assertRequestDoesNotLeakKey($result);

        // Transport error text longer than 300 characters is truncated to 300.
        $fake = new FakeFarazSMS();
        $fake->queue(self::transport('', 0, 28, str_repeat('e', 400)));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . str_repeat('e', 300));

        // Control characters (C0, DEL, ESC) are replaced by spaces and the result is trimmed.
        $fake = new FakeFarazSMS();
        $fake->queue(self::transport('', 0, 35, "bad\x07text\x1B[31m"));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'bad text [31m');
    }

    public function testTransportErrorTextWithOnlyControlCharactersFallsBackToErrno(): void
    {
        $fake = new FakeFarazSMS();
        $fake->queue(self::transport('', 0, 7, "\x01 \x02"));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'cURL error 7');

        $fake = new FakeFarazSMS();
        $fake->queue(self::transport('', 0, 28, " \n\t\x7F "));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -2, self::ERR_TRANSPORT_PREFIX . 'cURL error 28');
    }

    public function testProviderDetailRedactsConfiguredApiKeyEverywhere(): void
    {
        $secret = 'super-secret-key-12345';

        // HTTP >= 400 valid error envelope with the key echoed back in the message.
        $fake = new FakeFarazSMS($secret);
        $fake->queue(self::providerError(400, null, 'rejected key ' . $secret . ' here and ' . $secret));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 400, self::HTTP_400 . ' (rejected key *** here and ***)');
        $this->assertCount(1, $fake->requests);
        $this->assertRequestDoesNotLeakKey($result, $secret);

        // HTTP 200 status:error provider message.
        $fake = new FakeFarazSMS($secret);
        $fake->queue(self::jsonTransport(['status' => 'error', 'message' => 'rejected key ' . $secret . ' here', 'data' => null], 200));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, -1, self::ERR_PROVIDER_REJECTED . ': rejected key *** here');
        $this->assertCount(1, $fake->requests);
        $this->assertRequestDoesNotLeakKey($result, $secret);

        // 422 validation detail.
        $fake = new FakeFarazSMS($secret);
        $fake->queue(self::providerError(422, ['field' => ['bad key ' . $secret]], null));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 422, self::HTTP_422 . ' (bad key ***)');
        $this->assertRequestDoesNotLeakKey($result, $secret);

        // The default placeholder key is redacted when it appears in a provider message.
        $fake = new FakeFarazSMS();
        $fake->queue(self::providerError(400, null, 'echo ' . self::KEY . ' back'));
        $result = $fake->getLines();
        $this->assertErrorEnvelope($result, 400, self::HTTP_400 . ' (echo *** back)');
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testProviderMessageIsNeverHtmlEscapedOrRewritten(): void
    {
        $raw = '<b>Bad</b> & "quoted" \'single\' /slash/';
        $fake = $this->fakeWith(self::providerError(400, null, $raw));
        $this->assertErrorEnvelope($fake->getLines(), 400, self::HTTP_400 . ' (' . $raw . ')');

        $fake = $this->fakeWith(self::jsonTransport(['status' => 'error', 'message' => $raw, 'data' => null], 200));
        $this->assertErrorEnvelope($fake->getLines(), -1, self::ERR_PROVIDER_REJECTED . ': ' . $raw);
    }

    public function testHttp200WithErrorStatusReturnsMinusOneWithProviderMessage(): void
    {
        $fake = $this->fakeWith(self::jsonTransport([
            'status' => 'error',
            'message' => 'اعتبار کافی نیست',
            'data' => null,
        ]));
        $result = $fake->getLines();

        $this->assertErrorEnvelope($result, -1, self::ERR_PROVIDER_REJECTED . ': اعتبار کافی نیست');
        $this->assertStringStartsWith('سرویس‌دهنده پیامک درخواست را رد کرد', $result['resultData']);
    }

    public function testHttp200WithErrorStatusTrimsAndSanitisesProviderMessage(): void
    {
        $fake = $this->fakeWith(self::jsonTransport(['status' => 'error', 'message' => "  bad\nmessage  ", 'data' => null]));
        $this->assertErrorEnvelope($fake->getLines(), -1, self::ERR_PROVIDER_REJECTED . ': bad message');

        $long = str_repeat('x', 400);
        $fake = $this->fakeWith(self::jsonTransport(['status' => 'error', 'message' => $long, 'data' => null]));
        $this->assertErrorEnvelope($fake->getLines(), -1, self::ERR_PROVIDER_REJECTED . ': ' . str_repeat('x', 300));
    }

    public function testHttp200WithErrorStatusWithoutUsableMessageUsesBaseText(): void
    {
        $payloads = [
            'null message' => ['status' => 'error', 'message' => null, 'data' => null],
            'missing message' => ['status' => 'error', 'data' => null],
            'empty message' => ['status' => 'error', 'message' => '', 'data' => null],
            'whitespace message' => ['status' => 'error', 'message' => "  \n\t ", 'data' => null],
            'numeric message' => ['status' => 'error', 'message' => 123, 'data' => null],
            'array message' => ['status' => 'error', 'message' => ['bad'], 'data' => null],
        ];

        foreach ($payloads as $label => $payload) {
            $fake = $this->fakeWith(self::jsonTransport($payload));
            $this->assertErrorEnvelope($fake->getLines(), -1, self::ERR_PROVIDER_REJECTED, $label);
        }
    }

    public function testHttp201SuccessIsAcceptedWithStandardEnvelope(): void
    {
        $fake = $this->fakeWith(self::success(['ok' => true], null, 201));
        $result = $fake->getLines();

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['ok' => true]], $result);
    }

    // ------------------------------------------------------------------
    // 5. sendSMS / sendOneSMSToMultiNumber
    // ------------------------------------------------------------------
    // Pins exact simple-send JSON shape, recipient normalisation with order and duplicate
    // preservation, verbatim message text, local validation before any request, id/type
    // validation of provider responses, warnings passthrough, and the peer-to-peer fallback.

    public function testSendSmsSingleRecipientPostsExactJsonToSimpleEndpoint(): void
    {
        $fake = $this->fakeWith(self::transport(
            '{"status":"success","data":{"id":12345,"type":"simple","status":"sent","metadata":null,"schedule":null},"message":null}',
            200
        ));
        $result = $fake->sendSMS('09123456789', 'سلام');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 12345], $result);
        $this->assertSame(['status', 'resultCode', 'resultData'], array_keys($result));
        $this->assertCount(1, $fake->requests);

        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/simple', $request['url']);
        $this->assertSame(
            '{"text":"سلام","recipients":["09123456789"],"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertStringNotContainsString('schedule', (string) $request['body']);
        $this->assertWriteHeaders($request);
        $this->assertMatchesRegularExpression(self::UUID_V4_PATTERN, substr($request['headers'][3], strlen('Idempotency-Key: ')));
        $this->assertRequestDoesNotLeakKey($result);
    }

    /**
     * @return array<string, array{0: string|array<int|string, mixed>, 1: array<int, string>}>
     */
    public static function recipientNormalisationCases(): array
    {
        return [
            'mixed +98 and spaced array' => [['+989123456789', '0912 345 6789'], ['09123456789', '09123456789']],
            '98 prefix, bare 9 prefix and dashes' => [['989123456789', '9123456789', '0912-345-6789'], ['09123456789', '09123456789', '09123456789']],
            'comma separated string' => ['+989123456789,0912 345 6789', ['09123456789', '09123456789']],
            'duplicates and order preserved in string' => ['09120000001, 09120000000, 09120000001', ['09120000001', '09120000000', '09120000001']],
            'associative array reindexed in input order' => [['second' => '09120000002', 'first' => '09120000000'], ['09120000002', '09120000000']],
            'surrounding spaces trimmed' => [[' 09120000000 ', '+98 (912) 000-0001'], ['09120000000', '09120000001']],
            'local 0912 dashes' => [['0912-000-0000'], ['09120000000']],
        ];
    }

    /**
     * @param string|array<int|string, mixed> $to
     * @param array<int, string> $expectedRecipients
     */
    #[DataProvider('recipientNormalisationCases')]
    public function testSendSmsMultipleRecipientsAndNormalisation(string|array $to, array $expectedRecipients): void
    {
        $fake = $this->fakeWith(self::success(['id' => 5]));
        $result = $fake->sendSMS($to, 'متن');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 5], $result);
        $this->assertCount(1, $fake->requests);
        $decoded = json_decode((string) $fake->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            [
                'text' => 'متن',
                'recipients' => $expectedRecipients,
                'line_number' => self::LINE,
                'number_format' => 'english',
            ],
            $decoded
        );
        $this->assertSame(['text', 'recipients', 'line_number', 'number_format'], array_keys($decoded));
    }

    public function testSendSmsMessageIsSentVerbatimAndScheduleIsNeverSent(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 6]));
        $fake->sendSMS('09120000000', '  سلام  ');

        $this->assertSame(
            '{"text":"  سلام  ","recipients":["09120000000"],"line_number":"3000500600","number_format":"english"}',
            $fake->requests[0]['body']
        );
        $decoded = json_decode((string) $fake->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('schedule', $decoded);
    }

    public function testSendSmsRespectsPersianNumberFormatAndCustomLine(): void
    {
        $fake = new FakeFarazSMS(self::KEY, '3000999999', self::BASE, FarazSMS::NUMBER_FORMAT_PERSIAN);
        $fake->queue(self::success(['id' => 7]));
        $fake->sendSMS('09120000000', 'سلام');

        $this->assertSame(
            '{"text":"سلام","recipients":["09120000000"],"line_number":"3000999999","number_format":"persian"}',
            $fake->requests[0]['body']
        );
    }

    /**
     * @return array<string, array{0: string|array<int|string, mixed>, 1: int}>
     */
    public static function invalidRecipientCases(): array
    {
        return [
            'second row invalid in array' => [['09120000000', 'abc'], 2],
            'first row invalid in array' => [['abc'], 1],
            'third row too short' => [['09120000000', '09120000001', '12345'], 3],
            'second row invalid in comma string' => ['09120000000,abc', 2],
            'first row invalid in comma string' => ['abc, 09120000000', 1],
            'second row empty string' => [['09120000000', ''], 2],
            'second row whitespace' => [['09120000000', '   '], 2],
            'first row non-string integer' => [[12345], 1],
            'second row null' => [['09120000000', null], 2],
            '11 digit 98 prefix not converted' => [['98912345678'], 1],
            'ten digit number too short' => [['0912000000'], 1],
            'twelve digit 09 number' => [['091200000000'], 1],
            'trailing comma produces empty second row' => ['09120000000,', 2],
        ];
    }

    /**
     * @param string|array<int|string, mixed> $to
     */
    #[DataProvider('invalidRecipientCases')]
    public function testSendSmsInvalidRecipientNamesRow(string|array $to, int $row): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS($to, 'سلام');

        $this->assertErrorEnvelope($result, -1, sprintf(self::ERR_RECIPIENT_ROW, $row));
        $this->assertCount(0, $fake->requests, 'Local validation failures must not send a request.');
    }

    /**
     * @return array<string, array{0: string|array<int|string, mixed>}>
     */
    public static function emptyRecipientCases(): array
    {
        return [
            'empty array' => [[]],
            'empty string' => [''],
            'spaces only' => ['   '],
            'whitespace string' => ["\t\n "],
        ];
    }

    /**
     * @param string|array<int|string, mixed> $to
     */
    #[DataProvider('emptyRecipientCases')]
    public function testSendSmsEmptyRecipientListRejected(string|array $to): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS($to, 'سلام');

        $this->assertErrorEnvelope($result, -1, self::ERR_RECIPIENTS_REQUIRED);
        $this->assertCount(0, $fake->requests);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function emptyMessageCases(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['   '],
            'newlines and tabs' => ["\n\t "],
        ];
    }

    #[DataProvider('emptyMessageCases')]
    public function testSendSmsEmptyOrWhitespaceMessageRejected(string $message): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS('09120000000', $message);

        $this->assertErrorEnvelope($result, -1, self::ERR_EMPTY_MESSAGE);
        $this->assertCount(0, $fake->requests);

        // Empty message is checked before recipients.
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS('not-a-number', $message);
        $this->assertErrorEnvelope($result, -1, self::ERR_EMPTY_MESSAGE);
        $this->assertCount(0, $fake->requests);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function acceptedSendIds(): array
    {
        return [
            'int id' => [12345, 12345],
            'numeric string id' => ['12345', 12345],
            'single digit int' => [1, 1],
            'single digit string' => ['1', 1],
            'large digit string' => ['987654321', 987654321],
        ];
    }

    #[DataProvider('acceptedSendIds')]
    public function testSendSmsAcceptsIntegerAndNumericStringIdsFromProvider(mixed $providerId, int $expectedId): void
    {
        $fake = $this->fakeWith(self::success([
            'id' => $providerId,
            'type' => 'simple',
            'status' => 'sent',
            'metadata' => null,
            'schedule' => null,
        ]));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $expectedId], $result);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidSendDataCases(): array
    {
        return [
            'null data' => [null],
            'empty array' => [[]],
            'zero id' => [['id' => 0]],
            'negative id' => [['id' => -5]],
            'zero string id' => [['id' => '0']],
            'leading zero string id' => [['id' => '0123']],
            'non numeric string id' => [['id' => 'abc']],
            'non integral float id' => [['id' => 123.5]],
            'boolean id' => [['id' => true]],
            'null id' => [['id' => null]],
            'missing id key' => [['type' => 'simple']],
            'string data' => ['oops'],
            'list instead of object' => [[['id' => 5]]],
        ];
    }

    #[DataProvider('invalidSendDataCases')]
    public function testSendSmsInvalidProviderIdReturnsMinusFour(mixed $data): void
    {
        $fake = $this->fakeWith(self::success($data));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    public function testSendSmsFloatProviderIdReturnsMinusFour(): void
    {
        // Raw JSON keeps the decimal point so the decoded id is a float (123.0), not an int.
        $fake = $this->fakeWith(self::transport(
            '{"status":"success","message":null,"data":{"id":123.0,"type":"simple","status":"sent","metadata":null,"schedule":null}}'
        ));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function warningPayloads(): array
    {
        return [
            'pattern warning' => [[[
                'code' => 'service_pattern_on_non_service_line',
                'message' => 'پیام آزمایشی',
                'remedy' => 'از خط سرویس استفاده کنید',
                'suggested_lines' => ['3000505'],
            ]]],
            'multiple warnings' => [[
                ['code' => 'first', 'message' => 'one'],
                ['code' => 'second', 'message' => 'two'],
            ]],
        ];
    }

    #[DataProvider('warningPayloads')]
    public function testSendSmsWarningsPassthrough(array $warnings): void
    {
        $fake = $this->fakeWith(self::success(['id' => 9001, 'type' => 'simple', 'status' => 'sent', 'metadata' => null, 'schedule' => null], $warnings));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertSame(
            ['status' => true, 'resultCode' => 0, 'resultData' => 9001, 'warnings' => $warnings],
            $result
        );
    }

    public function testSendSmsOmitsWarningsKeyWhenAbsentOrEmpty(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 9002]));
        $result = $fake->sendSMS('09120000000', 'سلام');
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 9002], $result);

        $fake = $this->fakeWith(self::success(['id' => 9002], []));
        $result = $fake->sendSMS('09120000000', 'سلام');
        $this->assertSame(['status', 'resultCode', 'resultData'], array_keys($result));

        $fake = $this->fakeWith(self::jsonTransport([
            'status' => 'success',
            'message' => null,
            'data' => ['id' => 9002],
            'warnings' => 'not-an-array',
        ]));
        $result = $fake->sendSMS('09120000000', 'سلام');
        $this->assertSame(['status', 'resultCode', 'resultData'], array_keys($result));

        $fake = $this->fakeWith(self::jsonTransport([
            'status' => 'success',
            'message' => null,
            'data' => ['id' => 9002],
            'warnings' => null,
        ]));
        $result = $fake->sendSMS('09120000000', 'سلام');
        $this->assertSame(['status', 'resultCode', 'resultData'], array_keys($result));
    }

    public function testSendSmsPeerToPeerFallbackModeShape(): void
    {
        $fake = new PeerFarazSMS();
        $fake->queue(self::success([['id' => 501, 'type' => 'peer-to-peer', 'status' => 'sent', 'metadata' => null, 'schedule' => null]]));
        $result = $fake->sendSMS(['+989120000000', '09120000001'], 'سلام', 'peer-key-0001');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 501], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/peer-to-peer', $request['url']);
        $this->assertSame(
            '{"peers":[{"text":"سلام","recipients":["09120000000","09120000001"]}],"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertWriteHeaders($request, 'peer-key-0001');
    }

    public function testSendSmsPeerToPeerModeAcceptsNumericStringIdAndWarnings(): void
    {
        $warnings = [['code' => 'w', 'message' => 'notice']];
        $fake = new PeerFarazSMS();
        $fake->queue(self::success([['id' => '502', 'type' => 'peer-to-peer']], $warnings));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertSame(
            ['status' => true, 'resultCode' => 0, 'resultData' => 502, 'warnings' => $warnings],
            $result
        );
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPeerSendDataCases(): array
    {
        return [
            'associative single object instead of list' => [['id' => 501]],
            'two elements for one peer' => [[['id' => 501], ['id' => 502]]],
            'empty list' => [[]],
            'element without id' => [[['type' => 'peer-to-peer']]],
            'zero id' => [[['id' => 0]]],
            'string data' => ['oops'],
            'null data' => [null],
        ];
    }

    #[DataProvider('invalidPeerSendDataCases')]
    public function testSendSmsPeerToPeerModeRejectsMalformedData(mixed $data): void
    {
        $fake = new PeerFarazSMS();
        $fake->queue(self::success($data));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/peer-to-peer', $fake->requests[0]['url']);
    }

    public function testSendOneSmsToMultiNumberDelegatesToSimpleSend(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 202, 'type' => 'simple', 'status' => 'sent', 'metadata' => null, 'schedule' => null]));
        $result = $fake->sendOneSMSToMultiNumber(['+989120000000', '9120000001'], 'سلام', 'sms-one-key-0001');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 202], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/simple', $request['url']);
        $this->assertSame(
            '{"text":"سلام","recipients":["09120000000","09120000001"],"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertWriteHeaders($request, 'sms-one-key-0001');
    }

    public function testSendOneSmsToMultiNumberValidatesLikeSendSms(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendOneSMSToMultiNumber(['09120000000', 'bad'], 'سلام');
        $this->assertErrorEnvelope($result, -1, sprintf(self::ERR_RECIPIENT_ROW, 2));
        $this->assertCount(0, $fake->requests);

        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendOneSMSToMultiNumber([], 'سلام');
        $this->assertErrorEnvelope($result, -1, self::ERR_RECIPIENTS_REQUIRED);
        $this->assertCount(0, $fake->requests);

        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendOneSMSToMultiNumber(['09120000000'], '   ');
        $this->assertErrorEnvelope($result, -1, self::ERR_EMPTY_MESSAGE);
        $this->assertCount(0, $fake->requests);
    }

    public function testSendSmsHelperOnlySubclassStillUsesSimpleEndpoint(): void
    {
        $fake = new HelperOnlyFarazSMS();
        $this->assertSame('helper-only', $fake->helperMarker());
        $fake->queue(self::success(['id' => 303]));
        $result = $fake->sendSMS('09120000000', 'سلام');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 303], $result);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/simple', $fake->requests[0]['url']);
        $this->assertStringContainsString('"recipients":["09120000000"]', (string) $fake->requests[0]['body']);
        $this->assertStringNotContainsString('"peers"', (string) $fake->requests[0]['body']);
    }

    #[DataProvider('invalidIdempotencyKeys')]
    public function testSendSmsRejectsInvalidCallerIdempotencyKeyWithoutRequest(string $key): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS('09120000000', 'سلام', $key);

        $this->assertErrorEnvelope($result, -1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        $this->assertCount(0, $fake->requests);
    }

    public function testSendSmsJsonEncodeFailureReturnsMinusOneWithoutRequest(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMS('09120000000', "bad-\xB1\x31-utf8");

        $this->assertErrorEnvelope($result, -1, self::ERR_JSON_ENCODE);
        $this->assertCount(0, $fake->requests);
    }

    public function testSendMethodsPropagateStandardErrorsWithoutInternalKeys(): void
    {
        $peer = new PeerFarazSMS();
        $peer->queue(self::providerError(401, null, null));
        $result = $peer->sendSMS('09120000000', 'سلام');
        $this->assertErrorEnvelope($result, 401, self::HTTP_401);

        $fake = $this->fakeWith(self::jsonTransport(['status' => 'error', 'message' => 'rejected', 'data' => null], 200));
        $result = $fake->sendSMS('09120000000', 'سلام');
        $this->assertErrorEnvelope($result, -1, self::ERR_PROVIDER_REJECTED . ': rejected');
        $this->assertArrayNotHasKey('_json', $result);
    }

    // ------------------------------------------------------------------
    // Shared providers: idempotency keys and the standard error table
    // ------------------------------------------------------------------
    // Shared fixtures keep every write method on the same key-format rules and pin the
    // standard three-key error envelope and its classification table.

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidIdempotencyKeys(): array
    {
        return [
            'empty' => [''],
            'too short' => ['short'],
            'seven chars' => ['1234567'],
            'too long 129' => [str_repeat('a', 129)],
            'contains space' => ['has space here'],
            'leading space' => [' valid-key-123'],
            'trailing newline' => ["valid-key-123\n"],
            'contains newline' => ["line\nbreak-key"],
            'contains tab' => ["tab\tkey1234"],
            'contains slash' => ['has/slash/key'],
            'contains dollar' => ['abc$defgh'],
            'contains hash' => ['key#12345'],
            'contains percent' => ['key%12345'],
            'contains plus' => ['key+12345'],
            'non ascii' => ['unicode-key-é'],
        ];
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}, 1: int, 2: string}>
     */
    public static function standardErrorCases(): array
    {
        return [
            'transport errno with text' => [self::transport('', 0, 6, 'Could not resolve host: api.iranpayamak.com'), -2, self::ERR_TRANSPORT_PREFIX . 'Could not resolve host: api.iranpayamak.com'],
            'transport errno without text' => [self::transport('', 0, 28, ''), -2, self::ERR_TRANSPORT_PREFIX . 'cURL error 28'],
            'empty body on 200' => [self::transport('', 200), -5, self::ERR_EMPTY_BODY],
            'empty body on 500' => [self::transport('', 500), 500, self::HTTP_500],
            'empty body on 503' => [self::transport('', 503), 503, self::HTTP_503],
            'invalid json on 200' => [self::transport('not-json', 200), -3, self::ERR_INVALID_JSON],
            'invalid json on 502 html' => [self::transport('<html>Bad Gateway</html>', 502), 502, self::HTTP_502],
            'plain text on 422' => [self::transport('Validation failed', 422), 422, self::HTTP_422],
            'empty object' => [self::transport('{}', 200), -4, self::ERR_INVALID_STRUCTURE],
            'unknown status value' => [self::transport('{"status":"ok"}', 200), -4, self::ERR_INVALID_STRUCTURE],
            'non string status' => [self::transport('{"status":1}', 200), -4, self::ERR_INVALID_STRUCTURE],
            'redirect 301 empty' => [self::transport('', 301), 301, self::ERR_REDIRECT],
            'redirect 302 html' => [self::transport('<html>Found</html>', 302), 302, self::ERR_REDIRECT],
            'redirect 303 json success' => [self::jsonTransport(['status' => 'success', 'data' => ['x' => 1], 'message' => null], 303), 303, self::ERR_REDIRECT],
            'redirect 307' => [self::transport('', 307), 307, self::ERR_REDIRECT],
            'redirect 308' => [self::transport('', 308), 308, self::ERR_REDIRECT],
            'http 400' => [self::providerError(400, null, null), 400, self::HTTP_400],
            'http 401' => [self::providerError(401, null, null), 401, self::HTTP_401],
            'http 403' => [self::providerError(403, null, null), 403, self::HTTP_403],
            'http 404' => [self::providerError(404, null, null), 404, self::HTTP_404],
            'http 409' => [self::providerError(409, null, null), 409, self::HTTP_409],
            'http 429' => [self::providerError(429, null, null), 429, self::HTTP_429],
            'http 500' => [self::providerError(500, null, null), 500, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 500).'],
            'http 503' => [self::providerError(503, null, null), 503, 'سرویس‌دهنده پیامک موقتاً در دسترس نیست (کد HTTP 503).'],
            'http 418 other status' => [self::providerError(418, null, null), 418, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 418).'],
            'reason insufficient balance' => [self::jsonTransport(['status' => 'error', 'message' => 'ignored', 'data' => ['reason' => 'insufficient_balance']], 400), 400, self::REASON_INSUFFICIENT_BALANCE],
            'status error with message' => [self::jsonTransport(['status' => 'error', 'message' => 'Provider says no', 'data' => null], 200), -1, self::ERR_PROVIDER_REJECTED . ': Provider says no'],
            'status error without message' => [self::jsonTransport(['status' => 'error', 'message' => null, 'data' => null], 200), -1, self::ERR_PROVIDER_REJECTED],
            '422 with field detail' => [self::jsonTransport(['status' => 'error', 'message' => 'ignored', 'data' => ['bank_card_id' => ['The bank card id field is required.']]], 422), 422, 'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (The bank card id field is required.)'],
        ];
    }

    // ------------------------------------------------------------------
    // sendSMSByPattern (pattern endpoint)
    // ------------------------------------------------------------------
    // Pins the pattern contract: attributes stay a JSON object even for numeric variable
    // names, scalar values are stringified (true -> "1", false -> "0"), keys are trimmed
    // and must stay unique, empty attributes are omitted, and declared lists are rejected.

    public function testSendSmsByPatternPostsExactJsonBody(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 777, 'type' => 'pattern', 'status' => 'sent', 'metadata' => null, 'schedule' => null]));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['var1' => 1, 'var2' => 'علی'], 'pattern-key-0001');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 777], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/pattern', $request['url']);
        $this->assertSame(
            '{"code":"SJ3FgPrE0C","recipient":"09120000000","attributes":{"var1":"1","var2":"علی"},"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertWriteHeaders($request, 'pattern-key-0001');
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testSendSmsByPatternAttributesStayJsonObjectForNumericKeys(): void
    {
        $cases = [
            'numeric string keys' => [['1' => 'a', '2' => 'b'], '"attributes":{"1":"a","2":"b"}'],
            'mixed string and numeric keys' => [['var1' => 'a', '1' => 'b'], '"attributes":{"var1":"a","1":"b"}'],
            'zero and string key' => [['0' => 'zero', 'x' => 'y'], '"attributes":{"0":"zero","x":"y"}'],
            // ' 0 ' is a string key (leading/trailing spaces prevent PHP's numeric key cast); after
            // trimming it normalises to the integer key 0, and the (object) cast keeps the JSON an
            // object instead of json_encode() emitting the JSON array ["a"].
            'trimmed numeric string zero key' => [[' 0 ' => 'a'], '"attributes":{"0":"a"}'],
        ];

        foreach ($cases as $label => [$parameters, $expectedFragment]) {
            $fake = $this->fakeWith(self::success(['id' => 10, 'type' => 'pattern']));
            $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', $parameters, 'pattern-key-0002');

            $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 10], $result, $label);
            $this->assertCount(1, $fake->requests, $label);
            $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/pattern', $fake->requests[0]['url'], $label);
            $body = (string) $fake->requests[0]['body'];
            $this->assertStringContainsString($expectedFragment, $body, $label);
            $this->assertStringNotContainsString('"attributes":["', $body, $label . ' must never serialise attributes as a JSON array');
        }
    }

    public function testSendSmsByPatternCastsScalarAttributeValues(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 11, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern(
            '09120000000',
            '',
            'SJ3FgPrE0C',
            ['a' => true, 'b' => false, 'n' => 42, 'neg' => -7, 'zero' => 0, 'f' => 1.5, 'whole' => 2.0, 's' => '  kept  '],
            'pattern-key-0003'
        );

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 11], $result);
        $this->assertStringContainsString(
            '"attributes":{"a":"1","b":"0","n":"42","neg":"-7","zero":"0","f":"1.5","whole":"2","s":"  kept  "}',
            (string) $fake->requests[0]['body']
        );
    }

    public function testSendSmsByPatternOmitsEmptyAttributesAndIgnoresMessage(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 12, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern('09120000000', 'IGNORED MESSAGE', 'CODE-1', []);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 12], $result);
        $body = (string) $fake->requests[0]['body'];
        $this->assertSame(
            '{"code":"CODE-1","recipient":"09120000000","line_number":"3000500600","number_format":"english"}',
            $body
        );
        $this->assertStringNotContainsString('attributes', $body);
        $this->assertStringNotContainsString('IGNORED', $body);

        $fake = $this->fakeWith(self::success(['id' => 13, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern('09120000000', '', 12345, ['v' => 'x']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 13], $result);
        $this->assertStringContainsString('"code":"12345"', (string) $fake->requests[0]['body']);

        $fake = $this->fakeWith(self::success(['id' => 14, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern('09120000000', '', '  CODE-9  ', []);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 14], $result);
        $this->assertStringContainsString('"code":"CODE-9"', (string) $fake->requests[0]['body']);
    }

    public function testSendSmsByPatternNormalisesRecipientAndTrimsCode(): void
    {
        foreach (['+989120000000', '9120000000', '989120000000', '0912 000 0000'] as $input) {
            $fake = $this->fakeWith(self::success(['id' => 15, 'type' => 'pattern']));
            $result = $fake->sendSMSByPattern($input, '', '  SJ3FgPrE0C  ', ['v' => 'x']);

            $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 15], $result, $input);
            $body = (string) $fake->requests[0]['body'];
            $this->assertStringContainsString('"code":"SJ3FgPrE0C"', $body, $input);
            $this->assertStringContainsString('"recipient":"09120000000"', $body, $input);
        }
    }

    public function testSendSmsByPatternTrimsKeysAndRejectsDuplicateAfterTrim(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 16, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern('09120000000', '', 'CODE', ['  var1  ' => 'a']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 16], $result);
        $this->assertStringContainsString('"attributes":{"var1":"a"}', (string) $fake->requests[0]['body']);

        $invalid = [
            'duplicate after trim' => ['var1' => 'a', ' var1 ' => 'b'],
            'whitespace only key' => ['   ' => 'a'],
            'empty key' => ['' => 'a'],
        ];
        foreach ($invalid as $label => $parameters) {
            $fake = $this->fakeWith(self::success(['id' => 17]));
            $result = $fake->sendSMSByPattern('09120000000', '', 'CODE', $parameters);
            $this->assertErrorEnvelope($result, -1, self::ERR_PATTERN_ATTRIBUTES, $label);
            $this->assertCount(0, $fake->requests, $label);
        }
    }

    /**
     * @return array<string, array{0: string, 1: int|string, 2: array<array-key, mixed>, 3: string}>
     */
    public static function invalidPatternArguments(): array
    {
        return [
            'empty code' => ['09120000000', '', ['a' => 'b'], self::ERR_EMPTY_PATTERN_CODE],
            'whitespace code' => ['09120000000', '   ', ['a' => 'b'], self::ERR_EMPTY_PATTERN_CODE],
            'code checked before recipient' => ['abc', '', ['a' => 'b'], self::ERR_EMPTY_PATTERN_CODE],
            'recipient letters' => ['abc', 'CODE', ['a' => 'b'], self::ERR_INVALID_RECIPIENT],
            'recipient empty' => ['', 'CODE', ['a' => 'b'], self::ERR_INVALID_RECIPIENT],
            'recipient too short' => ['12345', 'CODE', ['a' => 'b'], self::ERR_INVALID_RECIPIENT],
            'recipient eleven digit without zero' => ['98912345678', 'CODE', ['a' => 'b'], self::ERR_INVALID_RECIPIENT],
            'recipient too long' => ['091200000000', 'CODE', ['a' => 'b'], self::ERR_INVALID_RECIPIENT],
            'integer list attributes' => ['09120000000', 'CODE', [1, 2], self::ERR_PATTERN_ATTRIBUTES],
            'string list attributes' => ['09120000000', 'CODE', ['a', 'b'], self::ERR_PATTERN_ATTRIBUTES],
            'numeric string list attributes' => ['09120000000', 'CODE', ['0' => 'a', '1' => 'b'], self::ERR_PATTERN_ATTRIBUTES],
            'nested array value' => ['09120000000', 'CODE', ['a' => ['nested']], self::ERR_PATTERN_ATTRIBUTES],
            'object value' => ['09120000000', 'CODE', ['a' => new stdClass()], self::ERR_PATTERN_ATTRIBUTES],
            'null value' => ['09120000000', 'CODE', ['a' => null], self::ERR_PATTERN_ATTRIBUTES],
        ];
    }

    #[DataProvider('invalidPatternArguments')]
    public function testSendSmsByPatternRejectsInvalidArgumentsWithoutRequest(string $to, int|string $code, array $parameters, string $expectedMessage): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->sendSMSByPattern($to, '', $code, $parameters);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests);
    }

    public function testSendSmsByPatternRejectsInvalidIdempotencyKeyWithoutRequest(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['a' => 'b'], 'short');

        $this->assertErrorEnvelope($result, -1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        $this->assertCount(0, $fake->requests);
    }

    /**
     * Spec scenario "Numeric keys stay a JSON object" (design.md section 5): a list means
     * exactly array_is_list() on the raw $parameters. PHP stores ['1' => 'a', '2' => 'b'] with
     * integer keys 1 and 2, which is not a list, so it is treated as a keyed map of variable
     * names ("1", "2") and sent as a JSON object, never rejected and never as a JSON array.
     *
     * @see openspec/changes/update-farazsms-gateway/specs/farazsms-gateway/spec.md
     */
    public function testSendSmsByPatternTreatsNonListNumericKeyedArrayAsObject(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 900, 'type' => 'pattern']));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['1' => 'a', '2' => 'b'], 'pattern-key-0002');

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 900], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/pattern', $request['url']);
        $this->assertSame(
            '{"code":"SJ3FgPrE0C","recipient":"09120000000","attributes":{"1":"a","2":"b"},"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertWriteHeaders($request, 'pattern-key-0002');
        $this->assertRequestDoesNotLeakKey($result);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPatternIdData(): array
    {
        return [
            'null' => [null],
            'empty array' => [[]],
            'zero id' => [['id' => 0]],
            'non numeric id' => [['id' => 'abc']],
            'missing id' => [['type' => 'pattern']],
            'string data' => ['oops'],
        ];
    }

    #[DataProvider('invalidPatternIdData')]
    public function testSendSmsByPatternMissingIdReturnsMinusFour(mixed $data): void
    {
        $fake = $this->fakeWith(self::success($data));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['v' => '1']);

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    public function testSendSmsByPatternWarningsPassthrough(): void
    {
        $warnings = [[
            'code' => 'service_pattern_on_non_service_line',
            'message' => 'پیام آزمایشی',
            'remedy' => 'از خط سرویس استفاده کنید',
            'suggested_lines' => ['3000505'],
        ]];
        $fake = $this->fakeWith(self::success(['id' => 778, 'type' => 'pattern', 'status' => 'sent'], $warnings));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['v' => '1']);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 778, 'warnings' => $warnings], $result);

        $fake = $this->fakeWith(self::success(['id' => 779], []));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['v' => '1']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 779], $result);
    }

    public function testSendSmsByPatternJsonEncodeFailureWithoutRequest(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]));
        $result = $fake->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', ['v' => "bad-\xB1\x31-utf8"]);

        $this->assertErrorEnvelope($result, -1, self::ERR_JSON_ENCODE);
        $this->assertCount(0, $fake->requests);
    }

    // ------------------------------------------------------------------
    // sendMultiSMSToMultiNumber (peer-to-peer endpoint)
    // ------------------------------------------------------------------
    // Pins the peer-to-peer contract: each input entry becomes one peer in order, at most
    // 1000 entries, local validation before sending, exact response-list length and element
    // shape checks, and partial rejection as status false / resultCode -1 with every
    // per-peer entry preserved.

    public function testSendMultiSmsMapsEachEntryToPeerInOneRequest(): void
    {
        $fake = $this->fakeWith(self::success([
            ['id' => 11, 'type' => 'peer-to-peer', 'status' => 'sent', 'metadata' => null, 'schedule' => null],
            ['id' => 12, 'type' => 'peer-to-peer', 'status' => 'sent', 'metadata' => null, 'schedule' => null],
        ]));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام علی', '09120000002' => 'سلام رضا'], 'multi-key-0001');

        $this->assertSame(
            [
                'status' => true,
                'resultCode' => 0,
                'resultData' => [
                    ['status' => true, 'id' => 11, 'message' => null],
                    ['status' => true, 'id' => 12, 'message' => null],
                ],
            ],
            $result
        );
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/peer-to-peer', $request['url']);
        $this->assertSame(
            '{"peers":[{"text":"سلام علی","recipients":["09120000000"]},{"text":"سلام رضا","recipients":["09120000002"]}],"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertWriteHeaders($request, 'multi-key-0001');
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testSendMultiSmsNormalisesNumbersAndPreservesOrder(): void
    {
        $fake = $this->fakeWith(self::success([
            ['id' => 31],
            ['id' => 32],
            ['id' => 33],
        ]));
        $result = $fake->sendMultiSMSToMultiNumber([
            '+989120000000' => 'الف',
            '9120000001' => 'ب',
            '0912 000 0002' => 'ج',
        ], 'multi-key-0002');

        $this->assertSame(
            [
                'status' => true,
                'resultCode' => 0,
                'resultData' => [
                    ['status' => true, 'id' => 31, 'message' => null],
                    ['status' => true, 'id' => 32, 'message' => null],
                    ['status' => true, 'id' => 33, 'message' => null],
                ],
            ],
            $result
        );
        $this->assertCount(1, $fake->requests);
        $this->assertSame(
            '{"peers":[{"text":"الف","recipients":["09120000000"]},{"text":"ب","recipients":["09120000001"]},{"text":"ج","recipients":["09120000002"]}],"line_number":"3000500600","number_format":"english"}',
            $fake->requests[0]['body']
        );
    }

    public function testSendMultiSmsAllPeersAcceptedWithNumericStringIds(): void
    {
        $fake = $this->fakeWith(self::success([
            ['id' => '21', 'type' => 'peer-to-peer'],
            ['id' => 22, 'type' => 'peer-to-peer'],
        ]));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'یک', '09120000001' => 'دو'], 'multi-key-0003');

        $this->assertSame(
            [
                'status' => true,
                'resultCode' => 0,
                'resultData' => [
                    ['status' => true, 'id' => 21, 'message' => null],
                    ['status' => true, 'id' => 22, 'message' => null],
                ],
            ],
            $result
        );
    }

    public function testSendMultiSmsPartialRejectionKeepsEntries(): void
    {
        $fake = $this->fakeWith(self::success([
            ['id' => 11, 'type' => 'peer-to-peer', 'status' => 'sent', 'metadata' => null, 'schedule' => null],
            'شماره نامعتبر است',
        ]));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام', '09120000001' => 'درود'], 'multi-key-0004');

        $this->assertSame(
            [
                'status' => false,
                'resultCode' => -1,
                'resultData' => [
                    ['status' => true, 'id' => 11, 'message' => null],
                    ['status' => false, 'id' => null, 'message' => 'شماره نامعتبر است'],
                ],
            ],
            $result
        );
        $this->assertCount(1, $fake->requests);
        $this->assertWriteHeaders($fake->requests[0], 'multi-key-0004');
    }

    public function testSendMultiSmsRejectsEmptyAndOversizedInput(): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->sendMultiSMSToMultiNumber([]);
        $this->assertErrorEnvelope($result, -1, self::ERR_MULTI_EMPTY);
        $this->assertCount(0, $fake->requests);

        $oversized = [];
        for ($i = 0; $i < 1001; $i++) {
            $oversized['0912' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)] = 'متن';
        }
        $fake = $this->fakeWith(self::success([]));
        $result = $fake->sendMultiSMSToMultiNumber($oversized);
        $this->assertErrorEnvelope($result, -1, self::ERR_MULTI_TOO_MANY);
        $this->assertCount(0, $fake->requests);
    }

    public function testSendMultiSmsAcceptsExactlyOneThousandEntries(): void
    {
        $map = [];
        $data = [];
        for ($i = 0; $i < 1000; $i++) {
            $map['0912' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)] = 'متن ' . $i;
            $data[] = ['id' => $i + 1, 'type' => 'peer-to-peer'];
        }
        $fake = $this->fakeWith(self::success($data));
        $result = $fake->sendMultiSMSToMultiNumber($map, 'multi-key-1000');

        $this->assertTrue($result['status']);
        $this->assertSame(0, $result['resultCode']);
        $this->assertIsArray($result['resultData']);
        $this->assertCount(1000, $result['resultData']);
        $this->assertSame(['status' => true, 'id' => 1, 'message' => null], $result['resultData'][0]);
        $this->assertSame(['status' => true, 'id' => 1000, 'message' => null], $result['resultData'][999]);
        $this->assertCount(1, $fake->requests);
        $body = json_decode((string) $fake->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1000, $body['peers']);
        $this->assertSame(['text' => 'متن 0', 'recipients' => ['09120000000']], $body['peers'][0]);
        $this->assertSame(['text' => 'متن 999', 'recipients' => ['09120000999']], $body['peers'][999]);
    }

    /**
     * @return array<string, array{0: array<int|string, mixed>, 1: string}>
     */
    public static function invalidMultiRows(): array
    {
        return [
            'invalid number in row 1' => [['12345' => 'سلام'], sprintf(self::ERR_RECIPIENT_ROW, 1)],
            'invalid number in row 2' => [['09120000000' => 'سلام', 'abc' => 'x'], sprintf(self::ERR_RECIPIENT_ROW, 2)],
            'eleven digit number without zero' => [['98912345678' => 'x'], sprintf(self::ERR_RECIPIENT_ROW, 1)],
            'number validated before message' => [['bad' => '   '], sprintf(self::ERR_RECIPIENT_ROW, 1)],
            'whitespace message row 1' => [['09120000000' => '   '], sprintf(self::ERR_MULTI_ROW_MESSAGE, 1)],
            'empty message row 1' => [['09120000000' => ''], sprintf(self::ERR_MULTI_ROW_MESSAGE, 1)],
            'integer message row 2' => [['09120000000' => 'ok', '09120000001' => 123], sprintf(self::ERR_MULTI_ROW_MESSAGE, 2)],
            'null message row 2' => [['09120000000' => 'ok', '09120000001' => null], sprintf(self::ERR_MULTI_ROW_MESSAGE, 2)],
        ];
    }

    #[DataProvider('invalidMultiRows')]
    public function testSendMultiSmsRejectsInvalidRowsWithoutRequest(array $msNum, string $expectedMessage): void
    {
        $fake = $this->fakeWith(self::success([]));
        $result = $fake->sendMultiSMSToMultiNumber($msNum);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests);
    }

    #[DataProvider('invalidIdempotencyKeys')]
    public function testSendMultiSmsRejectsInvalidCallerIdempotencyKeyWithoutRequest(string $key): void
    {
        $fake = $this->fakeWith(self::success([]));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام'], $key);

        $this->assertErrorEnvelope($result, -1, self::ERR_INVALID_IDEMPOTENCY_KEY);
        $this->assertCount(0, $fake->requests);
    }

    /**
     * @return array<string, array{0: mixed, 1: array<string, string>}>
     */
    public static function mismatchedMultiResponses(): array
    {
        $one = ['09120000000' => 'سلام'];
        $two = ['09120000000' => 'سلام', '09120000001' => 'سلام'];

        return [
            'null data' => [null, $one],
            'empty list' => [[], $one],
            'associative object' => [['id' => 11], $one],
            'string data' => ['oops', $one],
            'too many elements' => [[['id' => 11], ['id' => 12]], $one],
            'too few elements' => [[['id' => 11]], $two],
            'zero id' => [[['id' => 0]], $one],
            'non numeric id' => [[['id' => 'abc']], $one],
            'missing id' => [[['type' => 'sent']], $one],
            'boolean element' => [[true], $one],
            'null element' => [[null], $one],
            'empty array element' => [[[]], $one],
            'integer element' => [[11], $one],
            'float id' => [[['id' => 11.5]], $one],
        ];
    }

    #[DataProvider('mismatchedMultiResponses')]
    public function testSendMultiSmsMismatchedResponseLengthOrBadElementsReturnMinusFour(mixed $data, array $msNum): void
    {
        $fake = $this->fakeWith(self::success($data));
        $result = $fake->sendMultiSMSToMultiNumber($msNum);

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    public function testSendMultiSmsCarriesSingleIdempotencyHeaderAndWarnings(): void
    {
        $warnings = [['code' => 'peer_limit_reached', 'message' => 'پیام هشدار']];
        $fake = $this->fakeWith(self::success([['id' => 41], ['id' => 42]], $warnings));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'الف', '09120000001' => 'ب'], 'multi-key-0005');

        $this->assertSame(
            [
                'status' => true,
                'resultCode' => 0,
                'resultData' => [
                    ['status' => true, 'id' => 41, 'message' => null],
                    ['status' => true, 'id' => 42, 'message' => null],
                ],
                'warnings' => $warnings,
            ],
            $result
        );
        $this->assertCount(1, $fake->requests);
        $headers = $fake->requests[0]['headers'];
        $this->assertCount(4, $headers);
        $idempotencyHeaders = array_values(array_filter(
            $headers,
            static fn (string $header): bool => stripos($header, 'Idempotency-Key:') === 0
        ));
        $this->assertCount(1, $idempotencyHeaders);
        $this->assertSame('Idempotency-Key: multi-key-0005', $idempotencyHeaders[0]);

        $fake = $this->fakeWith(self::success([['id' => 43]], []));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => 'الف']);
        $this->assertSame(
            ['status' => true, 'resultCode' => 0, 'resultData' => [['status' => true, 'id' => 43, 'message' => null]]],
            $result
        );
        $this->assertWriteHeaders($fake->requests[0]);
        $generated = substr($fake->requests[0]['headers'][3], strlen('Idempotency-Key: '));
        $this->assertMatchesRegularExpression(self::UUID_V4_PATTERN, $generated);
    }

    public function testSendMultiSmsJsonEncodeFailureReturnsMinusOneWithoutRequest(): void
    {
        $fake = $this->fakeWith(self::success([]));
        $result = $fake->sendMultiSMSToMultiNumber(['09120000000' => "bad-\xB1\x31-utf8"]);

        $this->assertErrorEnvelope($result, -1, self::ERR_JSON_ENCODE);
        $this->assertCount(0, $fake->requests);
    }

    // ------------------------------------------------------------------
    // getCredit (balance endpoint)
    // ------------------------------------------------------------------
    // Pins that the balance is read from data.balanceAmount (Toman), not balanceCount;
    // int/float/numeric-string values are accepted and any failure returns 0 without throwing.

    public function testGetCreditReturnsBalanceAmountInToman(): void
    {
        $body = '{"status":"success","message":null,"data":{"balanceAmount":5000,"balanceCount":25,"details":[{"count":25,"rate":200,"amount":5000}]}}';
        $fake = $this->fakeWith(self::transport($body, 200));
        $credit = $fake->getCredit();

        $this->assertSame(5000, $credit);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/account/balance', $request['url']);
        $this->assertNull($request['body']);
        $this->assertGetHeaders($request);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function creditBalanceCases(): array
    {
        return [
            'integer balance' => [['balanceAmount' => 5000, 'balanceCount' => 25], 5000],
            'float balance truncated' => [['balanceAmount' => 5000.9], 5000],
            'numeric string balance' => [['balanceAmount' => '5000'], 5000],
            'zero int' => [['balanceAmount' => 0], 0],
            'zero string' => [['balanceAmount' => '0'], 0],
            'decimal string truncated' => [['balanceAmount' => '12.9'], 12],
            'non numeric string' => [['balanceAmount' => 'abc'], 0],
            'null balance' => [['balanceAmount' => null], 0],
            'boolean balance' => [['balanceAmount' => true], 0],
            'array balance' => [['balanceAmount' => []], 0],
            'only balance count' => [['balanceCount' => 25], 0],
            'empty data array' => [[], 0],
            'null data' => [null, 0],
            'string data' => ['data string', 0],
        ];
    }

    #[DataProvider('creditBalanceCases')]
    public function testGetCreditAcceptsIntFloatAndNumericStringBalance(mixed $data, int $expected): void
    {
        $fake = $this->fakeWith(self::success($data));
        $this->assertSame($expected, $fake->getCredit());
        $this->assertCount(1, $fake->requests);
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}}>
     */
    public static function creditFailureTransports(): array
    {
        return [
            'transport error' => [self::transport('', 0, 6, 'Could not resolve host')],
            'http 401' => [self::providerError(401, null, null)],
            'http 403' => [self::providerError(403, null, null)],
            'http 500' => [self::providerError(500, null, null)],
            'html body' => [self::transport('<html>oops</html>', 200)],
            'empty body' => [self::transport('', 200)],
            'status error on 200' => [self::jsonTransport(['status' => 'error', 'message' => 'fail', 'data' => ['balanceAmount' => 999]], 200)],
            'empty object' => [self::transport('{}', 200)],
            'redirect' => [self::transport('', 302)],
        ];
    }

    #[DataProvider('creditFailureTransports')]
    public function testGetCreditReturnsZeroOnFailuresWithoutThrowing(array $transport): void
    {
        $fake = $this->fakeWith($transport);
        $this->assertSame(0, $fake->getCredit());
        $this->assertCount(1, $fake->requests);
        $this->assertSame('GET', $fake->requests[0]['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/account/balance', $fake->requests[0]['url']);
        $this->assertGetHeaders($fake->requests[0]);
    }

    // ------------------------------------------------------------------
    // receiveSMS (inbox endpoint)
    // ------------------------------------------------------------------
    // Pins default and custom paging query parameters, local page/limit validation before
    // any request, structural validation of the paged payload, and verbatim resultData
    // (including the vendor spelling `recievedAt`).

    /**
     * @return array<string, mixed>
     */
    private static function inboxFixture(): array
    {
        return [
            'current_page' => 1,
            'data' => [
                ['from' => '09120000000', 'to' => '90008361', 'text' => 'سلام', 'recievedAt' => '2026-12-20T10:00:00+03:30'],
            ],
            'per_page' => 10,
            'total' => 1,
            'last_page' => 1,
            'from' => 1,
            'to' => 1,
        ];
    }

    public function testReceiveSmsDefaultPagingReturnsDataVerbatim(): void
    {
        $fixture = self::inboxFixture();
        $fake = $this->fakeWith(self::success($fixture, [['code' => 'warn', 'message' => 'notice']]));
        $result = $fake->receiveSMS();

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $fixture], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/inbox?page=1&limit=10', $request['url']);
        $this->assertNull($request['body']);
        $this->assertGetHeaders($request);
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: string}>
     */
    public static function inboxPagingCases(): array
    {
        return [
            'page 3 limit 25' => [3, 25, '?page=3&limit=25'],
            'page 1 limit 1' => [1, 1, '?page=1&limit=1'],
            'page 2 limit 100' => [2, 100, '?page=2&limit=100'],
            'page 100 limit 100' => [100, 100, '?page=100&limit=100'],
            'page 7 limit 10' => [7, 10, '?page=7&limit=10'],
        ];
    }

    #[DataProvider('inboxPagingCases')]
    public function testReceiveSmsQueryParameters(int $page, int $limit, string $expectedQuery): void
    {
        $fixture = self::inboxFixture();
        $fake = $this->fakeWith(self::success($fixture));
        $result = $fake->receiveSMS($page, $limit);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $fixture], $result);
        $this->assertCount(1, $fake->requests);
        $this->assertSame('GET', $fake->requests[0]['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/inbox' . $expectedQuery, $fake->requests[0]['url']);
        $this->assertGetHeaders($fake->requests[0]);
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: string}>
     */
    public static function invalidInboxPaging(): array
    {
        return [
            'page zero' => [0, 10, self::ERR_INVALID_PAGE],
            'page negative' => [-1, 10, self::ERR_INVALID_PAGE],
            'page checked before limit' => [0, 0, self::ERR_INVALID_PAGE],
            'limit zero' => [1, 0, self::ERR_INVALID_LIMIT],
            'limit negative' => [1, -1, self::ERR_INVALID_LIMIT],
            'limit 101' => [1, 101, self::ERR_INVALID_LIMIT],
            'limit 1000' => [1, 1000, self::ERR_INVALID_LIMIT],
        ];
    }

    #[DataProvider('invalidInboxPaging')]
    public function testReceiveSmsRejectsInvalidPagingArgumentsWithoutRequest(int $page, int $limit, string $expectedMessage): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->receiveSMS($page, $limit);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedInboxPayloads(): array
    {
        return [
            'null data' => [null],
            'empty array' => [[]],
            'missing current_page' => [['data' => [], 'last_page' => 1, 'total' => 0]],
            'missing data' => [['current_page' => 1, 'last_page' => 1, 'total' => 0]],
            'missing last_page' => [['current_page' => 1, 'data' => [], 'total' => 0]],
            'missing total' => [['current_page' => 1, 'data' => [], 'last_page' => 1]],
            'associative message map' => [['current_page' => 1, 'data' => ['a' => 1], 'last_page' => 1, 'total' => 1]],
            'null message list' => [['current_page' => 1, 'data' => null, 'last_page' => 1, 'total' => 0]],
            'string data' => ['string'],
        ];
    }

    #[DataProvider('malformedInboxPayloads')]
    public function testReceiveSmsMalformedPayloadReturnsMinusFour(mixed $raw): void
    {
        $fake = $this->fakeWith(self::success($raw));
        $result = $fake->receiveSMS();

        $this->assertErrorEnvelope($result, -4, self::ERR_INVALID_STRUCTURE);
        $this->assertCount(1, $fake->requests);
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}, 1: int, 2: string}>
     */
    public static function inboxErrorTransports(): array
    {
        return [
            'http 401 without message' => [self::providerError(401, null, null), 401, self::HTTP_401],
            'status error on 200' => [self::transport('{"status":"error","message":"bad","data":null}', 200), -1, self::ERR_PROVIDER_REJECTED . ': bad'],
            'transport refused' => [self::transport('', 0, 7, 'refused'), -2, self::ERR_TRANSPORT_PREFIX . 'refused'],
        ];
    }

    #[DataProvider('inboxErrorTransports')]
    public function testReceiveSmsPropagatesApiErrors(array $transport, int $expectedCode, string $expectedMessage): void
    {
        $fake = $this->fakeWith($transport);
        $result = $fake->receiveSMS();

        $this->assertErrorEnvelope($result, $expectedCode, $expectedMessage);
        $this->assertCount(1, $fake->requests);
    }

    // ------------------------------------------------------------------
    // getSMSStatus (send request items endpoint)
    // ------------------------------------------------------------------
    // Pins the status aggregation rules (any pending -> pending; all delivered -> delivered;
    // else any sent/delivered -> sent; all in the failure set -> failed; else unknown), plus
    // canonical id validation before any request, pages read/validated up to 20, malformed
    // pages or API failures collapsing to 'unknown', and the Throwable guard for PHP Errors.

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidMessageIds(): array
    {
        return [
            'letters' => ['abc'],
            'zero string' => ['0'],
            'negative string' => ['-5'],
            'leading zero' => ['01'],
            'empty string' => [''],
            'float' => [1.5],
            'true' => [true],
            'false' => [false],
            'null' => [null],
            'zero int' => [0],
            'negative int' => [-1],
            'leading space' => [' 123'],
            'trailing space' => ['123 '],
            'plus sign' => ['+123'],
            'scientific notation' => ['1e3'],
            'decimal string' => ['123.0'],
            'double zero' => ['00'],
            'zero decimal' => ['0.0'],
            'whitespace only' => ['  '],
            'overflow string' => ['99999999999999999999999'],
            'empty array' => [[]],
            'array with id' => [[123]],
            'object' => [new stdClass()],
        ];
    }

    #[DataProvider('invalidMessageIds')]
    public function testGetSmsStatusRejectsInvalidMessageIdsWithoutRequest(mixed $messageId): void
    {
        $fake = new FakeFarazSMS();
        $this->assertSame('unknown', $fake->getSMSStatus($messageId));
        $this->assertCount(0, $fake->requests);
    }

    public function testGetSmsStatusAcceptsIntAndDigitStringIds(): void
    {
        foreach ([123, '123'] as $messageId) {
            $fake = $this->fakeWith(self::statusPageTransport(['delivered']));
            $this->assertSame('delivered', $fake->getSMSStatus($messageId));
            $this->assertCount(1, $fake->requests);
            $request = $fake->requests[0];
            $this->assertSame('GET', $request['method']);
            $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/123/items?limit=100&page=1', $request['url']);
            $this->assertNull($request['body']);
            $this->assertGetHeaders($request);
        }
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: string}>
     */
    public static function statusAggregationCases(): array
    {
        return [
            'pending: single not-started' => [['not-started'], 'pending'],
            'pending: single in-queue' => [['in-queue'], 'pending'],
            'pending: delivered then in-queue' => [['delivered', 'in-queue'], 'pending'],
            'pending: sent then not-started' => [['sent', 'not-started'], 'pending'],
            'pending: dominates other statuses' => [['send-failure', 'delivery-undetermined', 'in-queue'], 'pending'],
            'delivered: single delivered' => [['delivered'], 'delivered'],
            'delivered: all delivered' => [['delivered', 'delivered', 'delivered'], 'delivered'],
            'sent: single sent' => [['sent'], 'sent'],
            'sent: delivered then sent' => [['delivered', 'sent'], 'sent'],
            'sent: two sent' => [['sent', 'sent'], 'sent'],
            'sent: send-failure then delivered' => [['send-failure', 'delivered'], 'sent'],
            'sent: sent then send-failure' => [['sent', 'send-failure'], 'sent'],
            'sent: delivery-failure then delivered' => [['delivery-failure', 'delivered'], 'sent'],
            'sent: blacklist then sent' => [['blacklist', 'sent'], 'sent'],
            'sent: delivered then system-error' => [['delivered', 'system-error'], 'sent'],
            'sent: delivered then unknown vendor status' => [['delivered', 'weird-status'], 'sent'],
            'failed: send-failure' => [['send-failure'], 'failed'],
            'failed: delivery-failure' => [['delivery-failure'], 'failed'],
            'failed: system-error' => [['system-error'], 'failed'],
            'failed: single blacklist' => [['blacklist'], 'failed'],
            'failed: all failure statuses' => [['send-failure', 'blacklist', 'system-error', 'delivery-failure'], 'failed'],
            'unknown: delivery-undetermined' => [['delivery-undetermined'], 'unknown'],
            'unknown: two undetermined' => [['delivery-undetermined', 'delivery-undetermined'], 'unknown'],
            'unknown: unknown vendor status alone' => [['weird-status'], 'unknown'],
            'unknown: failure then undetermined' => [['send-failure', 'delivery-undetermined'], 'unknown'],
            'unknown: undetermined then blacklist' => [['delivery-undetermined', 'blacklist'], 'unknown'],
        ];
    }

    #[DataProvider('statusAggregationCases')]
    public function testGetSmsStatusAggregatesItemStatuses(array $statuses, string $expected): void
    {
        $fake = $this->fakeWith(self::statusPageTransport($statuses));
        $this->assertSame($expected, $fake->getSMSStatus(55));
        $this->assertCount(1, $fake->requests);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/55/items?limit=100&page=1', $fake->requests[0]['url']);
    }

    public function testGetSmsStatusEmptyItemsReturnsUnknown(): void
    {
        $fake = $this->fakeWith(self::success(['current_page' => 1, 'data' => [], 'last_page' => 1, 'total' => 0]));
        $this->assertSame('unknown', $fake->getSMSStatus(56));
        $this->assertCount(1, $fake->requests);
    }

    public function testGetSmsStatusAggregatesAcrossPages(): void
    {
        $fake = $this->fakeWith(
            self::statusPageTransport(['sent'], 3, 1),
            self::statusPageTransport(['delivered'], 3, 2),
            self::statusPageTransport(['in-queue'], 3, 3)
        );
        $this->assertSame('pending', $fake->getSMSStatus(777));
        $this->assertCount(3, $fake->requests);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/777/items?limit=100&page=1', $fake->requests[0]['url']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/777/items?limit=100&page=2', $fake->requests[1]['url']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/777/items?limit=100&page=3', $fake->requests[2]['url']);

        $cases = [
            'delivered on both pages' => [['delivered'], ['delivered'], 'delivered'],
            'delivered then sent' => [['delivered'], ['sent'], 'sent'],
            'failures on both pages' => [['send-failure'], ['delivery-failure'], 'failed'],
            'undetermined on second page' => [['send-failure'], ['delivery-undetermined'], 'unknown'],
        ];
        foreach ($cases as $label => [$first, $second, $expected]) {
            $fake = $this->fakeWith(
                self::statusPageTransport($first, 2, 1),
                self::statusPageTransport($second, 2, 2)
            );
            $this->assertSame($expected, $fake->getSMSStatus(778), $label);
            $this->assertCount(2, $fake->requests, $label);
        }
    }

    public function testGetSmsStatusStopsAtPageLimit(): void
    {
        foreach ([21, '21'] as $lastPage) {
            $fake = $this->fakeWith(self::statusPageTransport(['delivered'], $lastPage, 1));
            $this->assertSame('unknown', $fake->getSMSStatus(900));
            $this->assertCount(1, $fake->requests);
        }

        $fake = new FakeFarazSMS();
        for ($page = 1; $page <= 20; $page++) {
            $fake->queue(self::statusPageTransport([$page === 20 ? 'in-queue' : 'delivered'], 20, $page));
        }
        $this->assertSame('pending', $fake->getSMSStatus(901));
        $this->assertCount(20, $fake->requests);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/send_request/901/items?limit=100&page=20', $fake->requests[19]['url']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedStatusPayloads(): array
    {
        return [
            'null data' => [null],
            'empty array' => [[]],
            'missing data key' => [['last_page' => 1]],
            'associative items' => [['data' => ['a' => 1], 'last_page' => 1]],
            'missing last_page' => [['data' => []]],
            'zero last_page' => [['last_page' => 0, 'data' => []]],
            'negative last_page' => [['last_page' => -1, 'data' => []]],
            'non numeric last_page' => [['last_page' => 'abc', 'data' => []]],
            'float last_page' => [['last_page' => 1.5, 'data' => []]],
            'boolean last_page' => [['last_page' => true, 'data' => []]],
            'null last_page' => [['last_page' => null, 'data' => []]],
            'zero string last_page' => [['last_page' => '0', 'data' => []]],
            'string item' => [['last_page' => 1, 'data' => ['oops']]],
            'item without status' => [['last_page' => 1, 'data' => [['id' => 1]]]],
            'item with integer status' => [['last_page' => 1, 'data' => [['status' => 5]]]],
            'item with null status' => [['last_page' => 1, 'data' => [['status' => null]]]],
        ];
    }

    #[DataProvider('malformedStatusPayloads')]
    public function testGetSmsStatusMalformedPageReturnsUnknown(mixed $raw): void
    {
        $fake = $this->fakeWith(self::success($raw));
        $this->assertSame('unknown', $fake->getSMSStatus(57));
        $this->assertCount(1, $fake->requests);
    }

    public function testGetSmsStatusMalformedSecondPageReturnsUnknown(): void
    {
        $fake = $this->fakeWith(
            self::statusPageTransport(['in-queue'], 2, 1),
            self::transport('not-json', 200)
        );
        $this->assertSame('unknown', $fake->getSMSStatus(58));
        $this->assertCount(2, $fake->requests);
    }

    /**
     * @return array<string, array{0: array{errno: int, error: string, httpCode: int, body: string}}>
     */
    public static function statusFailureTransports(): array
    {
        return [
            'transport refused' => [self::transport('', 0, 7, 'refused')],
            'http 401' => [self::providerError(401, null, null)],
            'status error on 200' => [self::jsonTransport(['status' => 'error', 'message' => 'bad', 'data' => null], 200)],
            'invalid json' => [self::transport('x', 200)],
            'empty body' => [self::transport('', 200)],
            'redirect' => [self::transport('', 302)],
            'empty object' => [self::transport('{}', 200)],
        ];
    }

    #[DataProvider('statusFailureTransports')]
    public function testGetSmsStatusApiFailuresReturnUnknown(array $transport): void
    {
        $fake = $this->fakeWith($transport);
        $this->assertSame('unknown', $fake->getSMSStatus(59));
        $this->assertCount(1, $fake->requests);
        $this->assertSame('GET', $fake->requests[0]['method']);
        $this->assertGetHeaders($fake->requests[0]);
    }

    public function testGetSmsStatusReturnsUnknownWhenTransportThrowsException(): void
    {
        // FakeFarazSMS::httpRequest() throws RuntimeException when no response is queued.
        $fake = new FakeFarazSMS();

        $this->assertSame('unknown', $fake->getSMSStatus(123));
        $this->assertCount(1, $fake->requests);
        $this->assertSame('GET', $fake->requests[0]['method']);
        $this->assertGetHeaders($fake->requests[0]);
    }

    public function testGetSmsStatusReturnsUnknownWhenTransportThrowsPhpError(): void
    {
        $fake = new ErrorThrowingFarazSMS();

        $this->assertSame('unknown', $fake->getSMSStatus(123));
        $this->assertCount(0, $fake->requests);
    }

    // ---------------------------------------------------------------------
    // addContact()
    // ---------------------------------------------------------------------
    // Pins the strict contact key whitelist and nested attribute validation, no
    // Idempotency-Key header, 2xx success with data verbatim (even null), and sanitised/
    // redacted/truncated echoing of unknown keys in validation errors.

    public function testAddContactHappyPathPostsExactJsonWithoutIdempotencyKey(): void
    {
        $fake = $this->fakeWith(self::success(
            ['id' => 501, 'phone_book_id' => 33, 'mobile' => '09123456781'],
            [['code' => 'contact_notice', 'message' => 'پیام هشدار']]
        ));

        $result = $fake->addContact([
            'attributes' => [['value' => 'Tehran', 'attribute_id' => 8]],
            'prefix' => 'man',
            'name' => 'علی',
            'mobile' => '+989123456781',
            'phone_book_id' => 33,
        ]);

        $this->assertSame(
            ['status' => true, 'resultCode' => 0, 'resultData' => ['id' => 501, 'phone_book_id' => 33, 'mobile' => '09123456781']],
            $result,
            'addContact success must return exactly the three standard keys; warnings from the envelope are not part of the contact result.'
        );
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/phone_book_data', $request['url']);
        $this->assertIsString($request['body']);
        $this->assertSame(
            ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
            $request['headers'],
            'addContact must not send an Idempotency-Key or any extra header.'
        );
        $this->assertSame(
            '{"phone_book_id":33,"mobile":"09123456781","name":"علی","prefix":"man","attributes":[{"attribute_id":8,"value":"Tehran"}]}',
            $request['body']
        );
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testAddContactAcceptsAllPrefixes(): void
    {
        foreach (FarazSMS::PREFIXES as $prefix) {
            $fake = $this->fakeWith(self::success(['id' => 1]));
            $result = $fake->addContact([
                'phone_book_id' => 33,
                'mobile' => '09123456781',
                'prefix' => $prefix,
            ]);

            $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['id' => 1]], $result, 'prefix ' . $prefix);
            $this->assertCount(1, $fake->requests);
            $this->assertSame(
                ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
                $fake->requests[0]['headers']
            );
            $decoded = json_decode((string) $fake->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($prefix, $decoded['prefix']);
            $this->assertStringContainsString('"prefix":' . json_encode($prefix), (string) $fake->requests[0]['body']);
        }
        $this->assertSame(['man', 'woman', 'co', 'org'], FarazSMS::PREFIXES);
    }

    public function testAddContactMinimalPayloadOmitsOptionalFields(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 1]), self::success(['id' => 2]), self::success(null));

        $first = $fake->addContact(['phone_book_id' => 33, 'mobile' => '+989123456781']);
        $this->assertTrue($first['status']);
        $this->assertSame('{"phone_book_id":33,"mobile":"09123456781"}', $fake->requests[0]['body']);

        $second = $fake->addContact([
            'phone_book_id' => 33,
            'mobile' => '+989123456781',
            'attributes' => [],
        ]);
        $this->assertTrue($second['status']);
        $this->assertSame('{"phone_book_id":33,"mobile":"09123456781","attributes":[]}', $fake->requests[1]['body']);

        $third = $fake->addContact(['phone_book_id' => 33, 'mobile' => '+989123456781']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => null], $third);
    }

    public function testAddContactNormalisesMobileNumber(): void
    {
        $variants = ['+989123456781', '989123456781', '9123456781', '0912 345 6781', '0912-345-6781'];

        foreach ($variants as $variant) {
            $fake = $this->fakeWith(self::success(['id' => 1]));
            $result = $fake->addContact(['phone_book_id' => 33, 'mobile' => $variant]);

            $this->assertTrue($result['status'], 'mobile variant ' . $variant);
            $this->assertCount(1, $fake->requests, 'mobile variant ' . $variant);
            $this->assertSame(
                '{"phone_book_id":33,"mobile":"09123456781"}',
                $fake->requests[0]['body'],
                'mobile variant ' . $variant
            );
        }
    }

    public function testAddContactAccepts201AndReturnsDataVerbatim(): void
    {
        $variants = [
            'associative data' => [['id' => 1], self::success(['id' => 1], [['code' => 'w', 'message' => 'n']], 201)],
            'list data' => [[1, 2], self::success([1, 2], null, 201)],
            'string data' => ['created', self::success('created', null, 201)],
            'integer data' => [42, self::success(42, null, 201)],
            'float data' => [4.5, self::success(4.5, null, 201)],
            'null data' => [null, self::success(null, null, 201)],
            'absent data key' => [null, self::transport('{"status":"success","message":null}')],
        ];

        foreach ($variants as $label => [$expectedData, $transport]) {
            $fake = $this->fakeWith($transport);
            $result = $fake->addContact(['phone_book_id' => 33, 'mobile' => '09123456781']);

            $this->assertSame(
                ['status' => true, 'resultCode' => 0, 'resultData' => $expectedData],
                $result,
                $label
            );
            $this->assertArrayNotHasKey('warnings', $result, $label);
            $this->assertArrayNotHasKey('_json', $result, $label);
        }
    }

    /**
     * @return array<string, array{0: array<string|int, mixed>, 1: string}>
     */
    public static function unknownContactKeys(): array
    {
        return [
            'phone_book_data_id instead of phone_book_id' => [
                ['phone_book_data_id' => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'phone_book_data_id'),
            ],
            'extra vendor id key alongside valid fields' => [
                ['phone_book_id' => 33, 'mobile' => '09123456781', 'phone_book_data_id' => 9],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'phone_book_data_id'),
            ],
            'nickname key' => [
                ['phone_book_id' => 33, 'mobile' => '09123456781', 'nickname' => 'x'],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'nickname'),
            ],
            'numeric key' => [
                ['phone_book_id' => 33, 'mobile' => '09123456781', 0 => 'x'],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, '0'),
            ],
            'single unknown key' => [
                ['unknown' => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'unknown'),
            ],
        ];
    }

    #[DataProvider('unknownContactKeys')]
    public function testAddContactRejectsUnknownKeys(array $contactInfo, string $expectedMessage): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->addContact($contactInfo);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests, 'addContact must reject unknown keys before any request is sent.');
    }

    public function testAddContactUnknownKeyMessageIsSanitisedRedactedAndTruncated(): void
    {
        $secret = 'super-secret-key-12345';

        $cases = [
            'control characters' => [
                new FakeFarazSMS(),
                ["bad\nkey\x1B[31m" => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'bad key [31m'),
                self::KEY,
            ],
            'C1 control characters' => [
                new FakeFarazSMS(),
                ["bad\u{0085}key" => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'bad key'),
                self::KEY,
            ],
            'leading and trailing whitespace' => [
                new FakeFarazSMS(),
                ['  padded  ' => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, 'padded'),
                self::KEY,
            ],
            'long key truncated to 50 characters' => [
                new FakeFarazSMS(),
                [str_repeat('k', 60) => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, str_repeat('k', 50)),
                self::KEY,
            ],
            'configured api key redacted to stars' => [
                new FakeFarazSMS($secret),
                [$secret => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, '***'),
                $secret,
            ],
            'default placeholder key redacted to stars' => [
                new FakeFarazSMS(),
                [self::KEY => 1],
                sprintf(self::ERR_CONTACT_UNKNOWN_KEY, '***'),
                self::KEY,
            ],
        ];

        foreach ($cases as $label => [$fake, $contactInfo, $expectedMessage, $key]) {
            $result = $fake->addContact($contactInfo);

            $this->assertErrorEnvelope($result, -1, $expectedMessage, $label);
            $this->assertCount(0, $fake->requests, $label . ': addContact must reject unknown keys before any request is sent.');
            $this->assertRequestDoesNotLeakKey($result, $key);
        }
    }

    /**
     * @return array<string, array{0: array<string|int, mixed>, 1: string}>
     */
    public static function invalidContactFields(): array
    {
        $valid = ['phone_book_id' => 33, 'mobile' => '09123456781'];

        return [
            'empty contact info' => [[], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id zero' => [['phone_book_id' => 0, 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id negative' => [['phone_book_id' => -5, 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id numeric string' => [['phone_book_id' => '33', 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id float' => [['phone_book_id' => 33.0, 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id boolean' => [['phone_book_id' => true, 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'phone_book_id null' => [['phone_book_id' => null, 'mobile' => '09123456781'], self::ERR_CONTACT_PHONE_BOOK_ID],
            'missing mobile' => [['phone_book_id' => 33], self::ERR_CONTACT_MOBILE],
            'mobile as integer' => [['phone_book_id' => 33, 'mobile' => 9123456781], self::ERR_CONTACT_MOBILE],
            'mobile empty string' => [['phone_book_id' => 33, 'mobile' => ''], self::ERR_CONTACT_MOBILE],
            'mobile too short' => [['phone_book_id' => 33, 'mobile' => '12345'], self::ERR_CONTACT_MOBILE],
            'mobile ten digits' => [['phone_book_id' => 33, 'mobile' => '0912345678'], self::ERR_CONTACT_MOBILE],
            'mobile eleven digits starting 98' => [['phone_book_id' => 33, 'mobile' => '98912345678'], self::ERR_CONTACT_MOBILE],
            'mobile null' => [['phone_book_id' => 33, 'mobile' => null], self::ERR_CONTACT_MOBILE],
            'name integer' => [$valid + ['name' => 123], self::ERR_CONTACT_NAME],
            'name null' => [$valid + ['name' => null], self::ERR_CONTACT_NAME],
            'name array' => [$valid + ['name' => ['x']], self::ERR_CONTACT_NAME],
            'prefix uppercase' => [$valid + ['prefix' => 'MAN'], self::ERR_CONTACT_PREFIX],
            'prefix unknown' => [$valid + ['prefix' => 'other'], self::ERR_CONTACT_PREFIX],
            'prefix integer' => [$valid + ['prefix' => 123], self::ERR_CONTACT_PREFIX],
            'prefix null' => [$valid + ['prefix' => null], self::ERR_CONTACT_PREFIX],
            'attributes string' => [$valid + ['attributes' => 'x'], self::ERR_CONTACT_ATTRIBUTES],
            'attributes associative map' => [$valid + ['attributes' => ['a' => ['attribute_id' => 8, 'value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attributes scalar list item' => [$valid + ['attributes' => [1]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute missing value' => [$valid + ['attributes' => [['attribute_id' => 8]]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute extra key' => [$valid + ['attributes' => [['attribute_id' => 8, 'value' => 'x', 'extra' => 1]]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute missing attribute_id' => [$valid + ['attributes' => [['value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute_id numeric string' => [$valid + ['attributes' => [['attribute_id' => '8', 'value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute_id zero' => [$valid + ['attributes' => [['attribute_id' => 0, 'value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute_id negative' => [$valid + ['attributes' => [['attribute_id' => -2, 'value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute_id float' => [$valid + ['attributes' => [['attribute_id' => 8.0, 'value' => 'x']]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute value boolean' => [$valid + ['attributes' => [['attribute_id' => 8, 'value' => true]]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute value null' => [$valid + ['attributes' => [['attribute_id' => 8, 'value' => null]]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute value array' => [$valid + ['attributes' => [['attribute_id' => 8, 'value' => ['a']]]], self::ERR_CONTACT_ATTRIBUTES],
            'attribute value object' => [$valid + ['attributes' => [['attribute_id' => 8, 'value' => new stdClass()]]], self::ERR_CONTACT_ATTRIBUTES],
        ];
    }

    #[DataProvider('invalidContactFields')]
    public function testAddContactRejectsInvalidFields(array $contactInfo, string $expectedMessage): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->addContact($contactInfo);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests, 'addContact must reject invalid fields before any request is sent.');
    }

    public function testAddContactAcceptsScalarAttributeValues(): void
    {
        $fake = $this->fakeWith(self::success(['id' => 7]));
        $result = $fake->addContact([
            'phone_book_id' => 33,
            'mobile' => '09123456781',
            'attributes' => [
                ['attribute_id' => 8, 'value' => 15],
                ['attribute_id' => 9, 'value' => 2.5],
                ['attribute_id' => 10, 'value' => 'text'],
            ],
        ]);

        $this->assertTrue($result['status']);
        $this->assertStringContainsString(
            '"attributes":[{"attribute_id":8,"value":15},{"attribute_id":9,"value":2.5},{"attribute_id":10,"value":"text"}]',
            (string) $fake->requests[0]['body']
        );
    }

    public function testAddContactMapsProviderErrors(): void
    {
        $validationTransport = self::jsonTransport([
            'status' => 'error',
            'message' => 'The phone book id field is required.',
            'data' => ['phone_book_id' => ['The phone book id field is required.']],
        ], 422);

        $cases = [
            '422 validation detail' => [
                $validationTransport,
                422,
                'درخواست توسط سرویس‌دهنده رد شد (کد HTTP 422). (The phone book id field is required.)',
            ],
            '401 without provider message' => [self::providerError(401, null, null), 401, self::HTTP_401],
            '403 with provider message' => [self::providerError(403, null, 'Forbidden action'), 403, self::HTTP_403 . ' (Forbidden action)'],
            '200 error status' => [self::jsonTransport(['status' => 'error', 'message' => 'Duplicate mobile', 'data' => null]), -1, self::ERR_PROVIDER_REJECTED . ': Duplicate mobile'],
            'transport failure' => [self::transport('', 0, 6, 'resolve failed'), -2, self::ERR_TRANSPORT_PREFIX . 'resolve failed'],
            'html body' => [self::transport('<html>oops</html>', 200), -3, self::ERR_INVALID_JSON],
            'empty body' => [self::transport('', 200), -5, self::ERR_EMPTY_BODY],
            'empty object body' => [self::transport('{}', 200), -4, self::ERR_INVALID_STRUCTURE],
        ];

        foreach ($cases as $label => [$transport, $expectedCode, $expectedMessage]) {
            $fake = $this->fakeWith($transport);
            $result = $fake->addContact(['phone_book_id' => 33, 'mobile' => '09123456781']);

            $this->assertErrorEnvelope($result, $expectedCode, $expectedMessage, $label);
            $this->assertCount(1, $fake->requests, $label);
        }
    }

    public function testAddContactJsonEncodeFailureReturnsMinusOneWithoutRequest(): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->addContact([
            'phone_book_id' => 33,
            'mobile' => '09123456781',
            'name' => "bad-\xB1\x31-utf8",
        ]);

        $this->assertErrorEnvelope($result, -1, self::ERR_JSON_ENCODE);
        $this->assertCount(0, $fake->requests);
    }

    // ---------------------------------------------------------------------
    // Idempotency-Key handling
    // ---------------------------------------------------------------------
    // Pins lower-case UUID v4 generation (unique per call), verbatim forwarding and 8..128
    // format validation of caller keys before any request, and that only the four write
    // methods send the header while reads, addContact and helpers never do.

    public function testGeneratedIdempotencyKeyIsUuidV4AndUnique(): void
    {
        $fake = new FakeFarazSMS();
        $keys = [];

        for ($i = 0; $i < 50; $i++) {
            $key = $fake->exposeGenerateIdempotencyKey();
            $this->assertIsString($key);
            $this->assertSame(36, strlen($key));
            $this->assertMatchesRegularExpression(self::UUID_V4_PATTERN, $key);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/D', $key);
            $keys[] = $key;
        }

        $this->assertCount(50, array_unique($keys), 'Every generated idempotency key must be unique.');
        $this->assertCount(0, $fake->requests);
    }

    public function testGeneratedKeysAreUsedOnAllFourWriteMethodsAndDifferPerCall(): void
    {
        $cases = [
            'sendSMS' => [self::success(['id' => 1]), static fn (FakeFarazSMS $fake): array => $fake->sendSMS('09120000000', 'سلام')],
            'sendOneSMSToMultiNumber' => [self::success(['id' => 2]), static fn (FakeFarazSMS $fake): array => $fake->sendOneSMSToMultiNumber(['09120000000'], 'سلام')],
            'sendSMSByPattern' => [self::success(['id' => 3]), static fn (FakeFarazSMS $fake): array => $fake->sendSMSByPattern('09120000000', '', 'CODE1', ['v' => '1'])],
            'sendMultiSMSToMultiNumber' => [self::success([['id' => 4]]), static fn (FakeFarazSMS $fake): array => $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام'])],
        ];

        foreach ($cases as $label => [$transport, $call]) {
            $fake = $this->fakeWith($transport);
            $result = $call($fake);

            $this->assertTrue($result['status'], $label);
            $this->assertCount(1, $fake->requests, $label);
            $this->assertWriteHeaders($fake->requests[0]);
            $generated = substr($fake->requests[0]['headers'][3], strlen('Idempotency-Key: '));
            $this->assertMatchesRegularExpression(self::UUID_V4_PATTERN, $generated, $label . ' must use a generated UUID v4 key.');
        }

        $fake = $this->fakeWith(self::success(['id' => 5]), self::success(['id' => 6]));
        $this->assertTrue($fake->sendSMS('09120000000', 'سلام')['status']);
        $this->assertTrue($fake->sendSMS('09120000000', 'سلام')['status']);
        $this->assertCount(2, $fake->requests);
        $this->assertWriteHeaders($fake->requests[0]);
        $this->assertWriteHeaders($fake->requests[1]);
        $this->assertNotSame(
            $fake->requests[0]['headers'][3],
            $fake->requests[1]['headers'][3],
            'Each call must generate a fresh idempotency key.'
        );
    }

    public function testCallerSuppliedIdempotencyKeyIsUsedVerbatimOnAllFourWriteMethods(): void
    {
        $key = 'order-1234-retry-2';

        $calls = [
            'sendSMS' => [self::success(['id' => 1]), static fn (FakeFarazSMS $fake): array => $fake->sendSMS('09120000000', 'سلام', $key)],
            'sendOneSMSToMultiNumber' => [self::success(['id' => 2]), static fn (FakeFarazSMS $fake): array => $fake->sendOneSMSToMultiNumber(['09120000000'], 'سلام', $key)],
            'sendSMSByPattern' => [self::success(['id' => 3]), static fn (FakeFarazSMS $fake): array => $fake->sendSMSByPattern('09120000000', '', 'CODE1', ['v' => '1'], $key)],
            'sendMultiSMSToMultiNumber' => [self::success([['id' => 4]]), static fn (FakeFarazSMS $fake): array => $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام'], $key)],
        ];

        foreach ($calls as $label => [$transport, $call]) {
            $fake = $this->fakeWith($transport);
            $result = $call($fake);

            $this->assertTrue($result['status'], $label);
            $this->assertCount(1, $fake->requests, $label);
            $this->assertWriteHeaders($fake->requests[0], $key);
        }
    }

    public function testIdempotencyKeyBoundaryValuesAccepted(): void
    {
        $keys = ['abcdefgh', str_repeat('a', 128), 'Order-1234_retry:2.ok', 'a.b_c:d-e', '12345678'];

        foreach ($keys as $key) {
            $fake = $this->fakeWith(self::success(['id' => 10]));
            $result = $fake->sendSMS('09120000000', 'سلام', $key);

            $this->assertTrue($result['status'], 'key ' . $key);
            $this->assertCount(1, $fake->requests, 'key ' . $key);
            $this->assertWriteHeaders($fake->requests[0], $key);
        }
    }

    #[DataProvider('invalidIdempotencyKeys')]
    public function testInvalidCallerIdempotencyKeyRejectedByAllFourWriteMethods(string $key): void
    {
        $calls = [
            'sendSMS' => [self::success(['id' => 1]), static fn (FakeFarazSMS $fake): array => $fake->sendSMS('09120000000', 'سلام', $key)],
            'sendOneSMSToMultiNumber' => [self::success(['id' => 2]), static fn (FakeFarazSMS $fake): array => $fake->sendOneSMSToMultiNumber(['09120000000'], 'سلام', $key)],
            'sendSMSByPattern' => [self::success(['id' => 3]), static fn (FakeFarazSMS $fake): array => $fake->sendSMSByPattern('09120000000', '', 'CODE1', ['v' => '1'], $key)],
            'sendMultiSMSToMultiNumber' => [self::success([['id' => 4]]), static fn (FakeFarazSMS $fake): array => $fake->sendMultiSMSToMultiNumber(['09120000000' => 'سلام'], $key)],
        ];

        foreach ($calls as $label => [$transport, $call]) {
            $fake = $this->fakeWith($transport);
            $result = $call($fake);

            $this->assertErrorEnvelope($result, -1, self::ERR_INVALID_IDEMPOTENCY_KEY, $label . ' key ' . json_encode($key));
            $this->assertCount(0, $fake->requests, $label . ' must reject the key before any request is sent.');
        }
    }

    public function testNoIdempotencyHeaderOnReadsContactAndHelpers(): void
    {
        $fake = $this->fakeWith(
            self::success(['balanceAmount' => 1000]),
            self::success(['current_page' => 1, 'data' => [], 'last_page' => 1, 'total' => 0]),
            self::statusPageTransport(['delivered']),
            self::success(['id' => 77]),
            self::success([['id' => 1, 'number' => '3000500600']]),
            self::success(['cost' => 1234])
        );

        $this->assertSame(1000, $fake->getCredit());
        $inbox = $fake->receiveSMS();
        $this->assertTrue($inbox['status']);
        $this->assertSame('delivered', $fake->getSMSStatus(5));
        $contact = $fake->addContact(['phone_book_id' => 33, 'mobile' => '09123456781']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['id' => 77]], $contact);
        $lines = $fake->getLines();
        $this->assertTrue($lines['status']);
        $cost = $fake->calculateCost('سلام', 1);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['cost' => 1234]], $cost);

        $this->assertCount(6, $fake->requests);
        foreach ($fake->requests as $index => $request) {
            foreach ($request['headers'] as $header) {
                $this->assertStringStartsNotWith('Idempotency-Key:', $header, 'request #' . $index . ' must not send an Idempotency-Key.');
            }
        }

        foreach ([0, 1, 2, 4] as $index) {
            $this->assertSame('GET', $fake->requests[$index]['method'], 'request #' . $index);
            $this->assertGetHeaders($fake->requests[$index]);
        }

        foreach ([3, 5] as $index) {
            $this->assertSame('POST', $fake->requests[$index]['method'], 'request #' . $index);
            $this->assertSame(
                ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
                $fake->requests[$index]['headers'],
                'request #' . $index . ' must carry only the three non-idempotent headers.'
            );
        }
    }

    // ---------------------------------------------------------------------
    // getLines() helper
    // ---------------------------------------------------------------------
    // Pins helper-only query shaping: search is trimmed and omitted when blank, is_dedicated
    // is sent as 1/0 and omitted when null, filters are RFC 3986 encoded, and resultData is
    // passed through verbatim without warnings.

    public function testGetLinesWithoutFiltersSendsBareGet(): void
    {
        $fake = $this->fakeWith(
            self::success([['id' => 1, 'number' => '3000500600']], [['code' => 'w', 'message' => 'n']])
        );

        $result = $fake->getLines();

        $this->assertSame(
            ['status' => true, 'resultCode' => 0, 'resultData' => [['id' => 1, 'number' => '3000500600']]],
            $result
        );
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/lines/accessible', $request['url']);
        $this->assertStringNotContainsString('?', $request['url']);
        $this->assertNull($request['body']);
        $this->assertGetHeaders($request);
        $this->assertRequestDoesNotLeakKey($result);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?bool, 2: string}>
     */
    public static function linesQueryCases(): array
    {
        return [
            'search trimmed with dedicated true' => [' 0912 ', true, '?search=0912&is_dedicated=1'],
            'empty search with dedicated false' => ['', false, '?is_dedicated=0'],
            'whitespace search no dedicated' => ['   ', null, ''],
            'no filters' => [null, null, ''],
            'whitespace search with false' => ['   ', false, '?is_dedicated=0'],
            'reserved characters in search' => ['a b&c', null, '?search=a%20b%26c'],
            'equals and ampersand' => ['x=1&y=2', true, '?search=x%3D1%26y%3D2&is_dedicated=1'],
            'persian search' => ['سلام', null, '?search=%D8%B3%D9%84%D8%A7%D9%85'],
            'trimmed spaces and dedicated false' => [' a b ', false, '?search=a%20b&is_dedicated=0'],
            'whitespace search with dedicated true' => ['  ', true, '?is_dedicated=1'],
            'zero search kept' => ['0', null, '?search=0'],
        ];
    }

    #[DataProvider('linesQueryCases')]
    public function testGetLinesQueryParameters(?string $search, ?bool $isDedicated, string $expectedQuery): void
    {
        $fake = $this->fakeWith(self::success([['id' => 1]]));
        $result = $fake->getLines($search, $isDedicated);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => [['id' => 1]]], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/lines/accessible' . $expectedQuery, $request['url']);
        $this->assertNull($request['body']);
        $this->assertGetHeaders($request);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function helperPassthroughData(): array
    {
        return [
            'list of objects' => [[['id' => 1], ['id' => 2]]],
            'associative object' => [['assoc' => 'object', 'nested' => ['k' => 'v']]],
            'plain string' => ['plain string'],
            'integer' => [123],
            'float' => [12.5],
            'null' => [null],
            'boolean false' => [false],
        ];
    }

    #[DataProvider('helperPassthroughData')]
    public function testGetLinesSuccessPassesDataThroughVerbatim(mixed $data): void
    {
        $fake = $this->fakeWith(self::success($data, [['code' => 'w', 'message' => 'n']]));
        $result = $fake->getLines();

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $data], $result);
        $this->assertArrayNotHasKey('warnings', $result);
        $this->assertArrayNotHasKey('_json', $result);
    }

    public function testGetLinesWithAbsentDataKeyReturnsNullData(): void
    {
        $fake = $this->fakeWith(self::transport('{"status":"success","message":null}'));
        $result = $fake->getLines();

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => null], $result);
    }

    public function testGetLinesErrorsFollowStandardTable(): void
    {
        foreach (self::standardErrorCases() as $label => [$transport, $code, $message]) {
            $fake = $this->fakeWith($transport);
            $result = $fake->getLines();

            $this->assertErrorEnvelope($result, $code, $message, 'getLines: ' . $label);
            $this->assertCount(1, $fake->requests, 'getLines: ' . $label);
            $this->assertSame('GET', $fake->requests[0]['method'], 'getLines: ' . $label);
            $this->assertGetHeaders($fake->requests[0]);
        }
    }

    // ---------------------------------------------------------------------
    // calculateCost() helper
    // ---------------------------------------------------------------------
    // Pins local validation (empty text, receiver count, line and format overrides), exact
    // POST body shape, verbatim text, and passthrough of the vendor cost data with no unit
    // conversion or warnings key.

    public function testCalculateCostWithInstanceDefaultsPostsExactJson(): void
    {
        $fake = $this->fakeWith(self::success(['cost' => 1234], [['code' => 'w', 'message' => 'n']]));

        $result = $fake->calculateCost('سلام', 3);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['cost' => 1234]], $result);
        $this->assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.iranpayamak.com/ws/v1/sms/calculate-cost', $request['url']);
        $this->assertSame(
            ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
            $request['headers'],
            'calculateCost must not send an Idempotency-Key or any extra header.'
        );
        $this->assertSame(
            '{"text":"سلام","receiver_count":3,"line_number":"3000500600","number_format":"english"}',
            $request['body']
        );
        $this->assertRequestDoesNotLeakKey($result);
    }

    public function testCalculateCostHonoursLineAndFormatOverrides(): void
    {
        $fake = $this->fakeWith(self::success(['cost' => 1]), self::success(['cost' => 2]), self::success(['cost' => 3]));

        $this->assertTrue($fake->calculateCost('Hello', 1, '3000123456', 'persian')['status']);
        $this->assertSame(
            '{"text":"Hello","receiver_count":1,"line_number":"3000123456","number_format":"persian"}',
            $fake->requests[0]['body']
        );

        $this->assertTrue($fake->calculateCost('Hello', 1, '3000123456')['status']);
        $this->assertSame(
            '{"text":"Hello","receiver_count":1,"line_number":"3000123456","number_format":"english"}',
            $fake->requests[1]['body']
        );

        $this->assertTrue($fake->calculateCost('Hello', 1, null, 'persian')['status']);
        $this->assertSame(
            '{"text":"Hello","receiver_count":1,"line_number":"3000500600","number_format":"persian"}',
            $fake->requests[2]['body']
        );
    }

    public function testCalculateCostPersianInstanceOverriddenToEnglishFormat(): void
    {
        $fake = new FakeFarazSMS(self::KEY, self::LINE, self::BASE, 'persian');
        $fake->queue(self::success(['cost' => 1]));
        $fake->queue(self::success(['cost' => 2]));

        $this->assertTrue($fake->calculateCost('x', 2, null, 'english')['status']);
        $this->assertSame(
            '{"text":"x","receiver_count":2,"line_number":"3000500600","number_format":"english"}',
            $fake->requests[0]['body']
        );

        $this->assertTrue($fake->calculateCost('x', 2)['status']);
        $this->assertSame(
            '{"text":"x","receiver_count":2,"line_number":"3000500600","number_format":"persian"}',
            $fake->requests[1]['body']
        );
    }

    public function testCalculateCostSendsTextVerbatim(): void
    {
        $fake = $this->fakeWith(self::success(['cost' => 1]));

        $this->assertTrue($fake->calculateCost('  سلام  ', 1)['status']);

        $decoded = json_decode((string) $fake->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('  سلام  ', $decoded['text']);
        $this->assertStringContainsString('"text":"  سلام  "', (string) $fake->requests[0]['body']);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: ?string, 3: ?string, 4: string}>
     */
    public static function invalidCalculateCostArguments(): array
    {
        return [
            'empty text' => ['', 1, null, null, self::ERR_EMPTY_MESSAGE],
            'space text' => ['   ', 1, null, null, self::ERR_EMPTY_MESSAGE],
            'newline tab text' => ["\n\t ", 1, null, null, self::ERR_EMPTY_MESSAGE],
            'text checked before count' => ['   ', 0, null, null, self::ERR_EMPTY_MESSAGE],
            'zero count' => ['x', 0, null, null, self::ERR_INVALID_RECEIVER_COUNT],
            'negative count' => ['x', -3, null, null, self::ERR_INVALID_RECEIVER_COUNT],
            'count checked before line' => ['x', 0, 'abc', null, self::ERR_INVALID_RECEIVER_COUNT],
            'letters line' => ['x', 1, 'abc', null, self::ERR_INVALID_LINE],
            'dashed line' => ['x', 1, '3000-1', null, self::ERR_INVALID_LINE],
            'empty line' => ['x', 1, '', null, self::ERR_INVALID_LINE],
            'leading space line' => ['x', 1, ' 3000', null, self::ERR_INVALID_LINE],
            'trailing space line' => ['x', 1, '3000 ', null, self::ERR_INVALID_LINE],
            'whitespace line' => ['x', 1, '   ', null, self::ERR_INVALID_LINE],
            'decimal line' => ['x', 1, '12.5', null, self::ERR_INVALID_LINE],
            'alphanumeric line' => ['x', 1, '12a', null, self::ERR_INVALID_LINE],
            'persian digits line' => ['x', 1, '۳۰۰۰', null, self::ERR_INVALID_LINE],
            'line checked before format' => ['x', 1, 'abc', 'french', self::ERR_INVALID_LINE],
            'unknown format' => ['x', 1, null, 'french', self::ERR_INVALID_NUMBER_FORMAT],
            'uppercase format' => ['x', 1, null, 'ENGLISH', self::ERR_INVALID_NUMBER_FORMAT],
            'empty format' => ['x', 1, null, '', self::ERR_INVALID_NUMBER_FORMAT],
            'mixed case format' => ['x', 1, null, 'Persian', self::ERR_INVALID_NUMBER_FORMAT],
            'leading space format' => ['x', 1, null, ' english', self::ERR_INVALID_NUMBER_FORMAT],
            'trailing space format' => ['x', 1, null, 'persian ', self::ERR_INVALID_NUMBER_FORMAT],
            'whitespace format' => ['x', 1, null, '   ', self::ERR_INVALID_NUMBER_FORMAT],
        ];
    }

    #[DataProvider('invalidCalculateCostArguments')]
    public function testCalculateCostLocalValidationRejectsBadArgumentsWithoutRequest(
        string $text,
        int $receiverCount,
        ?string $lineNumber,
        ?string $numberFormat,
        string $expectedMessage
    ): void {
        $fake = new FakeFarazSMS();
        $result = $fake->calculateCost($text, $receiverCount, $lineNumber, $numberFormat);

        $this->assertErrorEnvelope($result, -1, $expectedMessage);
        $this->assertCount(0, $fake->requests, 'calculateCost must reject bad arguments before any request is sent.');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function helperCostPassthroughData(): array
    {
        return [
            'integer cost' => [1234],
            'float cost' => [1234.5],
            'numeric string cost' => ['1234'],
            'zero cost' => [0],
            'object cost with details' => [['cost' => 1234, 'currency' => 'toman', 'details' => [['part' => 'sms', 'cost' => 1234]]]],
            'list cost' => [['x']],
            'null cost' => [null],
            'boolean false cost' => [false],
        ];
    }

    #[DataProvider('helperCostPassthroughData')]
    public function testCalculateCostSuccessPassesDataThroughVerbatim(mixed $data): void
    {
        $fake = $this->fakeWith(self::success($data, [['code' => 'w', 'message' => 'n']]));
        $result = $fake->calculateCost('سلام', 1);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $data], $result);
        $this->assertArrayNotHasKey('warnings', $result);
        $this->assertArrayNotHasKey('_json', $result);
    }

    public function testCalculateCostWithAbsentDataKeyReturnsNullData(): void
    {
        $fake = $this->fakeWith(self::transport('{"status":"success","message":null}'));
        $result = $fake->calculateCost('سلام', 1);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => null], $result);
    }

    public function testCalculateCostErrorsFollowStandardTable(): void
    {
        foreach (self::standardErrorCases() as $label => [$transport, $code, $message]) {
            $fake = $this->fakeWith($transport);
            $result = $fake->calculateCost('سلام', 1);

            $this->assertErrorEnvelope($result, $code, $message, 'calculateCost: ' . $label);
            $this->assertCount(1, $fake->requests, 'calculateCost: ' . $label);
            $this->assertSame('POST', $fake->requests[0]['method'], 'calculateCost: ' . $label);
            $this->assertSame(
                ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
                $fake->requests[0]['headers'],
                'calculateCost: ' . $label
            );
        }
    }

    public function testCalculateCostJsonEncodeFailureReturnsMinusOneWithoutRequest(): void
    {
        $fake = new FakeFarazSMS();
        $result = $fake->calculateCost("bad-\xB1\x31-utf8", 1);

        $this->assertErrorEnvelope($result, -1, self::ERR_JSON_ENCODE);
        $this->assertCount(0, $fake->requests);
    }

    // ---------------------------------------------------------------------
    // SMS facade and legacy IppanelSMS class
    // ---------------------------------------------------------------------
    // Pins that the SMS facade exposes exactly the eight Gateway methods (FarazSMS helpers
    // stay out of it) and forwards requests/results unchanged, and that the legacy
    // IppanelSMS class stays present with its deprecated docblock and constructor signature.

    public function testHelperMethodsAreNotExposedBySmsFacade(): void
    {
        $this->assertFalse(method_exists(SMS::class, 'getLines'));
        $this->assertFalse(method_exists(SMS::class, 'calculateCost'));
        $this->assertTrue(method_exists(SMS::class, 'receiveSMS'));
        $this->assertTrue(method_exists(SMS::class, 'getCredit'));
        $this->assertTrue(method_exists(SMS::class, 'addContact'));

        $reflection = new ReflectionClass(SMS::class);
        $publicMethods = [];
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== SMS::class) {
                continue;
            }
            if (str_starts_with($method->getName(), '__')) {
                continue;
            }
            $publicMethods[] = $method->getName();
        }
        sort($publicMethods);

        $this->assertSame(
            [
                'addContact',
                'getCredit',
                'getSMSStatus',
                'receiveSMS',
                'sendMultiSMSToMultiNumber',
                'sendOneSMSToMultiNumber',
                'sendSMS',
                'sendSMSByPattern',
            ],
            $publicMethods,
            'The SMS facade must expose exactly the eight Gateway methods and none of the FarazSMS helpers.'
        );
    }

    public function testSmsFacadeForwardsAllEightGatewayMethodsUnchanged(): void
    {
        $inboxData = ['current_page' => 1, 'data' => [['text' => 'سلام']], 'last_page' => 1, 'total' => 1];

        $fake = $this->fakeWith(
            self::success(['id' => 101]),
            self::success(['id' => 102]),
            self::success(['id' => 103]),
            self::success([['id' => 104], ['id' => 105]]),
            self::success($inboxData),
            self::statusPageTransport(['delivered']),
            self::success(['balanceAmount' => 5000, 'balanceCount' => 1]),
            self::success(['id' => 9])
        );

        $facade = new SMS($fake);

        $results = [];
        $results['sendSMS'] = $facade->sendSMS('09120000000', 'سلام');
        $results['sendSMSByPattern'] = $facade->sendSMSByPattern('09120000000', '', 'CODE1', ['v' => '1']);
        $results['sendOneSMSToMultiNumber'] = $facade->sendOneSMSToMultiNumber(['09120000000', '09120000001'], 'سلام');
        $results['sendMultiSMSToMultiNumber'] = $facade->sendMultiSMSToMultiNumber(['09120000000' => 'الف', '09120000001' => 'ب']);
        $results['receiveSMS'] = $facade->receiveSMS();
        $results['getSMSStatus'] = $facade->getSMSStatus(555);
        $results['getCredit'] = $facade->getCredit();
        $results['addContact'] = $facade->addContact(['phone_book_id' => 33, 'mobile' => '09123456781']);

        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 101], $results['sendSMS']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 102], $results['sendSMSByPattern']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => 103], $results['sendOneSMSToMultiNumber']);
        $this->assertSame(
            [
                'status' => true,
                'resultCode' => 0,
                'resultData' => [
                    ['status' => true, 'id' => 104, 'message' => null],
                    ['status' => true, 'id' => 105, 'message' => null],
                ],
            ],
            $results['sendMultiSMSToMultiNumber']
        );
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => $inboxData], $results['receiveSMS']);
        $this->assertSame('delivered', $results['getSMSStatus']);
        $this->assertSame(5000, $results['getCredit']);
        $this->assertSame(['status' => true, 'resultCode' => 0, 'resultData' => ['id' => 9]], $results['addContact']);

        foreach ($results as $label => $result) {
            if (is_array($result)) {
                $this->assertArrayNotHasKey('_json', $result, $label);
                $this->assertRequestDoesNotLeakKey($result, self::KEY);
            }
        }

        $this->assertCount(8, $fake->requests);

        $expected = [
            ['POST', 'https://api.iranpayamak.com/ws/v1/sms/simple', 4],
            ['POST', 'https://api.iranpayamak.com/ws/v1/sms/pattern', 4],
            ['POST', 'https://api.iranpayamak.com/ws/v1/sms/simple', 4],
            ['POST', 'https://api.iranpayamak.com/ws/v1/sms/peer-to-peer', 4],
            ['GET', 'https://api.iranpayamak.com/ws/v1/inbox?page=1&limit=10', 2],
            ['GET', 'https://api.iranpayamak.com/ws/v1/send_request/555/items?limit=100&page=1', 2],
            ['GET', 'https://api.iranpayamak.com/ws/v1/account/balance', 2],
            ['POST', 'https://api.iranpayamak.com/ws/v1/phone_book_data', 3],
        ];

        foreach ($expected as $index => [$method, $url, $headerCount]) {
            $request = $fake->requests[$index];
            $this->assertSame($method, $request['method'], 'request #' . $index);
            $this->assertSame($url, $request['url'], 'request #' . $index);
            $this->assertCount($headerCount, $request['headers'], 'request #' . $index);
            $this->assertSame('Api-Key: ' . self::KEY, $request['headers'][0], 'request #' . $index);
            $this->assertSame('Accept: application/json', $request['headers'][1], 'request #' . $index);
            $this->assertStringNotContainsString(self::KEY, (string) $request['body'], 'request #' . $index . ' body must not contain the API key.');
            if ($method === 'GET') {
                $this->assertGetHeaders($request);
            } elseif ($index === 7) {
                $this->assertSame(
                    ['Api-Key: ' . self::KEY, 'Accept: application/json', 'Content-Type: application/json'],
                    $request['headers'],
                    'request #' . $index
                );
            } else {
                $this->assertWriteHeaders($request);
            }
        }
    }

    public function testLegacyIppanelSmsClassIsPresentAndMarkedDeprecated(): void
    {
        $this->assertTrue(class_exists(IppanelSMS::class));

        $reflection = new ReflectionClass(IppanelSMS::class);
        $this->assertTrue($reflection->isSubclassOf(AbstractGateway::class));

        $doc = (string) $reflection->getDocComment();
        $this->assertStringContainsString('@deprecated', $doc);
        $this->assertStringContainsString('ippanel.com', $doc);
        $this->assertStringContainsString('Not affiliated', $doc);
        $this->assertStringContainsString('3.0', $doc);

        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $params = $constructor->getParameters();
        $this->assertCount(4, $params);
        $this->assertSame(
            ['username', 'password', 'from', 'url'],
            array_map(static fn (ReflectionParameter $param): string => $param->getName(), $params)
        );
        $this->assertFalse($params[0]->isOptional());
        $this->assertFalse($params[1]->isOptional());
        $this->assertFalse($params[2]->isOptional());
        $this->assertTrue($params[3]->isOptional());
        $this->assertTrue($params[3]->allowsNull());
        $this->assertNull($params[3]->getDefaultValue());

        foreach ($params as $param) {
            $type = $param->getType();
            $this->assertNotNull($type);
            $this->assertSame('string', ltrim((string) $type, '?'));
        }
    }
}

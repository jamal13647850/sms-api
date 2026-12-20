<?php

declare(strict_types=1);

/**
 * Live (online) tests for the official FarazSMS driver.
 *
 * WARNING: these tests talk to the real IranPayamak (Faraz SMS) REST API and SPEND REAL CREDIT
 * from the account behind FARAZSMS_API_KEY (sendSMS, and sendSMSByPattern when enabled).
 *
 * They are opt-in and skipped by default:
 *   - Set FARAZSMS_LIVE=1 in the process environment (for example on the command line); the project .env file is then loaded automatically.
 *   - FARAZSMS_API_KEY, FARAZSMS_LINE and TEST_RECIPIENT_1 must be set (non-empty).
 *   - The pattern test runs only when FARAZSMS_LIVE_PATTERN_CODE is also set (spends credit).
 *   - The addContact test runs only when FARAZSMS_LIVE_PHONE_BOOK_ID is also set.
 *   - The .env file is loaded (via Dotenv safeLoad) only when FARAZSMS_LIVE=1 is already set
 *     in the process environment; otherwise it is never read.
 *
 * Credential values are never printed or included in failure messages; only variable names are.
 *
 * Run with: FARAZSMS_LIVE=1 ./vendor/bin/phpunit --no-coverage --do-not-cache-result --group live tests/FarazSMSLiveTest.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use jamal13647850\smsapi\FarazSMS;

#[Group('live')]
final class FarazSMSLiveTest extends TestCase
{
    private static function env(string $name): string
    {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            return $value;
        }

        $fallback = $_ENV[$name] ?? $_SERVER[$name] ?? '';

        return is_string($fallback) ? $fallback : '';
    }

    /**
     * Fail closed before any driver is constructed or any request is sent.
     *
     * The process environment must already set FARAZSMS_LIVE=1 before Dotenv is allowed to
     * load the project .env file (so the file alone can never opt in); afterward the flag
     * and all required credential variables are re-checked and missing values skip the class.
     */
    protected function setUp(): void
    {
        if (self::env('FARAZSMS_LIVE') !== '1') {
            $this->markTestSkipped(
                'Live FarazSMS tests are opt-in: set FARAZSMS_LIVE=1 together with FARAZSMS_API_KEY, FARAZSMS_LINE and TEST_RECIPIENT_1.'
            );
        }

        try {
            Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Unable to load the project .env file for the live FarazSMS tests.');
        }

        if (self::env('FARAZSMS_LIVE') !== '1') {
            $this->markTestSkipped('FARAZSMS_LIVE must be set to 1 in the environment or in the project .env file.');
        }

        $missing = [];
        foreach (['FARAZSMS_API_KEY', 'FARAZSMS_LINE', 'TEST_RECIPIENT_1'] as $name) {
            if (trim(self::env($name)) === '') {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            $this->markTestSkipped('Missing required live-test environment variables: ' . implode(', ', $missing) . '.');
        }
    }

    private function driver(): FarazSMS
    {
        return new FarazSMS(self::env('FARAZSMS_API_KEY'), self::env('FARAZSMS_LINE'));
    }

    /**
     * (a) getCredit() returns an integer balance of zero or more.
     */
    public function testGetCreditReturnsNonNegativeInteger(): void
    {
        $credit = $this->driver()->getCredit();

        $this->assertIsInt($credit);
        $this->assertGreaterThanOrEqual(0, $credit);
    }

    /**
     * (b) sendSMS() to TEST_RECIPIENT_1 returns a successful message id, and
     *     getSMSStatus() for that id reports one of the documented statuses.
     */
    public function testSendSmsAndGetSmsStatus(): void
    {
        $recipient = self::env('TEST_RECIPIENT_1');
        if (trim($recipient) === '') {
            $this->markTestSkipped('TEST_RECIPIENT_1 is not set; refusing to send a live SMS.');
        }

        $message = 'تست خودکار کتابخانه پیامک ' . date('Y-m-d H:i:s');

        $result = $this->driver()->sendSMS($recipient, $message);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('resultCode', $result);
        $this->assertArrayHasKey('resultData', $result);
        $this->assertTrue(
            $result['status'] === true,
            'Live sendSMS did not succeed (resultCode=' . (string) ($result['resultCode'] ?? 'n/a') . ').'
        );
        $this->assertIsInt($result['resultData'], 'A successful sendSMS must return the integer message id.');
        $this->assertGreaterThan(0, $result['resultData']);

        $status = $this->driver()->getSMSStatus($result['resultData']);

        $this->assertContains($status, ['pending', 'sent', 'delivered', 'unknown']);
    }

    /**
     * (c) sendSMSByPattern() to TEST_RECIPIENT_1; runs only when FARAZSMS_LIVE_PATTERN_CODE
     *     is set because it SPENDS CREDIT. Pattern parameters are intentionally empty so no
     *     real personal data is sent.
     */
    public function testSendSmsByPatternWhenPatternCodeConfigured(): void
    {
        $patternCode = trim(self::env('FARAZSMS_LIVE_PATTERN_CODE'));
        if ($patternCode === '') {
            $this->markTestSkipped('Set FARAZSMS_LIVE_PATTERN_CODE to run the live pattern test (spends credit).');
        }

        $result = $this->driver()->sendSMSByPattern(self::env('TEST_RECIPIENT_1'), '', $patternCode, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('resultCode', $result);
        $this->assertArrayHasKey('resultData', $result);
        if ($result['status'] === true) {
            $this->assertIsInt($result['resultData'], 'A successful sendSMSByPattern must return the integer message id.');
            $this->assertGreaterThan(0, $result['resultData']);
        } else {
            $this->assertIsInt($result['resultCode']);
        }
    }

    /**
     * (d) receiveSMS() returns the standard envelope; on success the paged inbox data is present.
     */
    public function testReceiveSmsReturnsPagedInboxEnvelope(): void
    {
        $result = $this->driver()->receiveSMS(1, 5);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('resultCode', $result);
        $this->assertArrayHasKey('resultData', $result);

        if ($result['status'] === true) {
            $this->assertIsArray($result['resultData']);
            $this->assertArrayHasKey('data', $result['resultData']);
            $this->assertIsArray($result['resultData']['data']);
            $this->assertArrayHasKey('current_page', $result['resultData']);
            $this->assertArrayHasKey('last_page', $result['resultData']);
            $this->assertArrayHasKey('total', $result['resultData']);
        } else {
            $this->assertIsInt($result['resultCode']);
            $this->assertIsString($result['resultData']);
        }
    }

    /**
     * (e) addContact() runs only when FARAZSMS_LIVE_PHONE_BOOK_ID is set to a positive integer;
     *     it adds TEST_RECIPIENT_1 to that phone book (a real write on the account).
     */
    public function testAddContactWhenPhoneBookConfigured(): void
    {
        $phoneBookId = trim(self::env('FARAZSMS_LIVE_PHONE_BOOK_ID'));
        if ($phoneBookId === '' || !ctype_digit($phoneBookId) || (int) $phoneBookId <= 0) {
            $this->markTestSkipped('Set FARAZSMS_LIVE_PHONE_BOOK_ID to a positive integer to run the live addContact test.');
        }

        $result = $this->driver()->addContact([
            'phone_book_id' => (int) $phoneBookId,
            'mobile' => self::env('TEST_RECIPIENT_1'),
        ]);

        $this->assertIsArray($result);
        $this->assertSame(['status', 'resultCode', 'resultData'], array_keys($result));
        $this->assertIsBool($result['status']);
        $this->assertIsInt($result['resultCode']);
    }
}

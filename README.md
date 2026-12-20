# SMS API Library

A comprehensive PHP library for sending SMS messages through various Iranian SMS providers.

[![MIT License](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP Version](https://img.shields.io/badge/PHP-8.2%2B-blue.svg)](https://php.net)

## Overview

This package provides a unified interface for sending SMS messages through different SMS gateways/providers in Iran. It follows SOLID principles with a clean architecture pattern that allows you to easily switch between different SMS service providers.

## Features

- **Unified Interface**: Use the same code for all SMS providers
- **Type Safety**: Full PHP 8.2+ type declarations with strict types
- **Error Handling**: Comprehensive error handling with detailed messages
- **Phone Number Validation**: Automatic normalization and validation of Iranian phone numbers
- **Pattern/Template Support**: Send SMS using predefined patterns
- **Credit Management**: Check account balance across all providers
- **Modern Architecture**: Abstract base class to reduce code duplication

## Supported Providers

| Provider | sendSMS | Pattern | Credit | Receive SMS | Status |
|----------|---------|---------|--------|-------------|--------|
| FarazSMS | ✅ | ✅ | ✅ | ✅ | ✅ |
| SMS.ir | ✅ | ✅ | ✅ | ✅ | ✅ |
| FaraPayamak | ✅ | ✅ | ✅ | ✅ | ✅ |
| Payamito | ✅ | ✅ | ✅ | ✅ | ✅ |
| MedianaSMS | ✅ | ✅ | ✅ | ❌ | ❌ |
| Elanak (SOAP) | ✅ | ❌ | ✅ | ✅ | ✅ |
| **Melipayamak** | ✅ | ✅ | ✅ | ✅ | ✅ |

> **FarazSMS** targets the official IranPayamak web service (`https://api.iranpayamak.com`) and also supports adding contacts (`addContact()`). The previous unofficial adapter is kept as the deprecated `IppanelSMS` class (see [Provider-Specific Configuration](#provider-specific-configuration)).

## Requirements

- PHP 8.2 or higher
- curl extension enabled
- json extension enabled
- soap extension enabled (for Elanak provider)

## Installation

Install the package via Composer:

```bash
composer require jamal13647850/sms-api
```

## Configuration

Copy the example environment file and configure your credentials:

```bash
cp .env.example .env
```

Edit `.env` and fill in your actual API credentials. **Never commit the `.env` file to version control!**

### Environment Variables

Required variables for FarazSMS (official IranPayamak service):
```bash
FARAZSMS_API_KEY=your_faraz_api_key
FARAZSMS_LINE=3000XXXXX
# Optional override (defaults to https://api.iranpayamak.com):
# FARAZSMS_BASE_URL=https://api.iranpayamak.com
```

The library does not read `.env` itself. Pass the values to the constructor, for example `new FarazSMS($_ENV['FARAZSMS_API_KEY'], $_ENV['FARAZSMS_LINE'])`, and if you want a custom base URL pass it as the third argument, `new FarazSMS($key, $line, 'https://api.iranpayamak.com')`. (`FARAZSMS_BASE_URL` is only a convention for your own bootstrap code; the optional live test suite does not read it.)

Required variables for Melipayamak:
```bash
MELIPAYAMAK_USERNAME=your_username
MELIPAYAMAK_PASSWORD=your_apikey_from_developers_menu
MELIPAYAMAK_FROM_PRIMARY=5000XXXXXXXX
MELIPAYAMAK_FROM_SECONDARY=5000XXXXXXXX
TEST_RECIPIENT_1=0912XXXXXXX
TEST_RECIPIENT_2=0939XXXXXXX
```

## Basic Usage

```php
<?php
declare(strict_types=1);

require_once 'vendor/autoload.php';

use jamal13647850\smsapi\FarazSMS;
use jamal13647850\smsapi\SMS;

// Create a gateway instance (e.g., FarazSMS - official IranPayamak service)
$gateway = new FarazSMS(
    'your_api_key',
    '3000123456'
);

// Create the SMS service with your chosen gateway
$sms = new SMS($gateway);

// Send a simple SMS
$result = $sms->sendSMS('09120000000', 'Hello, this is a test message');

// Check the result
if ($result['status']) {
    echo "SMS sent successfully! Message ID: " . $result['resultData'];
} else {
    echo "Failed to send SMS. Error ({$result['resultCode']}): " . $result['resultData'];
}

// Check your account balance (FarazSMS returns the balance in Toman)
$credit = $sms->getCredit();
echo "Your remaining credit (Toman): " . $credit;
```

## Response Format

All methods return a standardized response array:

```php
[
    'status' => true|false,      // Boolean indicating success/failure
    'resultCode' => 0,           // Provider-specific result code
    'resultData' => mixed        // Message ID, error message, or data
]
```

## Features

### 1. Send SMS to a Single Number

```php
$result = $sms->sendSMS('09120000000', 'Your message here');
```

### 2. Send SMS to Multiple Numbers

```php
$numbers = ['09120000000', '09987654321'];
$result = $sms->sendSMS($numbers, 'Your message here');
```

### 3. Send SMS Using Predefined Patterns

Some providers support pattern-based messages (templates):

```php
$parameters = [
    'name' => 'John',
    'code' => '1234'
];
$result = $sms->sendSMSByPattern('09120000000', '', 'SJ3FgPrE0C', $parameters);
```

**Note:** For FarazSMS, pattern codes are strings taken from the official panel (such as `'SJ3FgPrE0C'`), not numeric ids, and the `$message` argument is ignored because the text comes from the pattern and its attributes.

**Real-world example with Melipayamak:**
```php
use jamal13647850\smsapi\Melipayamak;
use jamal13647850\smsapi\SMS;

$gateway = new Melipayamak(
    '09109568855',
    'c4150f06-312c-4152-b76b-34ac9c525437',
    '50004000882270'
);

$sms = new SMS($gateway);

// Send pattern SMS with Persian parameter
$result = $sms->sendSMSByPattern(
    '09124118355',
    '',
    '185341',                    // Pattern ID
    ['product' => 'فرش دستباف'] // Parameter value
);

if ($result['status']) {
    echo "Pattern SMS sent! Message ID: " . $result['resultData'];
    // Output: Pattern SMS sent! Message ID: 5343713930900543701
}
```

### 4. Check Account Credit

```php
$credit = $sms->getCredit();
```

> **Unit:** FarazSMS returns the wallet balance in **Toman** (the provider's `balanceAmount`), not the SMS count. Other providers return their own units.

### 5. Get Message Delivery Status

```php
$status = $sms->getSMSStatus('message-id-here');
// Returns: 'sent', 'delivered', 'failed', 'pending', or 'unknown'
```

### 6. Receive Incoming SMS

```php
$messages = $sms->receiveSMS();
```

## Provider-Specific Configuration

### FarazSMS

`FarazSMS` talks to the **official IranPayamak web service** of Faraz SMS (`https://api.iranpayamak.com`, REST with JSON bodies and JSON responses). Requests are authenticated with the `Api-Key` header — **not** with a username and password. Create the key in the panel under «خدمات و وب‌سرویس» → «لیست کلیدهای دسترسی».

```php
use jamal13647850\smsapi\FarazSMS;

$gateway = new FarazSMS(
    'your_api_key',                 // API key from the panel (sent only in the Api-Key header)
    '3000123456',                   // sender line number, digits only
    'https://api.iranpayamak.com',  // optional base URL (default; https required)
    'english',                      // optional: 'english' (default) or 'persian'
    30                              // optional: request timeout in seconds, 1..120 (default 30)
);
```

#### Constructor parameters

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `apiKey` | `string` | required | API key sent only in the `Api-Key` request header. Non-empty printable ASCII without whitespace. Masked as `***` in debug output (var_dump/print_r). Instances refuse `serialize()`/`unserialize()` with a `LogicException`; `var_export()` and an `(array)` cast still reveal private properties, so never export, cast or persist an instance. See `SECURITY.md`. |
| `lineNumber` | `string` | required | Sender line number; digits `0-9` only. |
| `baseUrl` | `string` | `'https://api.iranpayamak.com'` | Must be `https` without credentials, query or fragment; it must not contain whitespace or control characters; `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`. A trailing slash is removed. |
| `numberFormat` | `string` | `'english'` | Recipient number format: `'english'` or `'persian'`. |
| `timeoutSeconds` | `int` | `30` | Request timeout in seconds, `1`–`120`. The connection timeout is `min(10, timeoutSeconds)` seconds. |

An invalid argument throws `InvalidArgumentException` with a Persian message; the API key never appears in that message.

#### Sending

```php
$sms = new SMS($gateway);

// Plain text to one recipient or to several recipients
$result = $sms->sendSMS('09120000000', 'Hello');
$result = $sms->sendSMS(['09120000000', '09120000001'], 'Hello');
$messageId = $result['resultData']; // integer id of the send request, accepted by getSMSStatus()

// Pattern message: the pattern code is a string from the official panel; $message is ignored
$result = $sms->sendSMSByPattern(
    '09120000000',
    '',                 // ignored for patterns
    'SJ3FgPrE0C',       // pattern code (string from the official panel)
    ['code' => '1234', 'name' => 'John'] // attributes: variable name => scalar value
);

// Different messages to different numbers: one peer per entry, up to 1000 entries
$result = $sms->sendMultiSMSToMultiNumber([
    '09120000000' => 'Message for the first number',
    '09120000001' => 'Message for the second number',
]);
```

- `sendSMS()`, `sendOneSMSToMultiNumber()` and `sendSMSByPattern()` return `resultData` = the integer send request id, which is the value to pass to `getSMSStatus()`.
- Pattern `attributes` must be a keyed map of variable name => scalar value (`string`, `int`, `float` or `bool`); scalar values are sent as strings (`true` → `"1"`, `false` → `"0"`). Positional lists (`array_is_list()`, e.g. `[1, 2]` or `['0' => 'a', '1' => 'b']`) and non-scalar values are rejected with `resultCode` `-1`. A keyed array with numeric keys that is not a list, such as `['1' => 'a', '2' => 'b']`, is accepted as variable names `"1"` and `"2"` and stays a JSON object (`{"1":"a","2":"b"}`). An empty `$parameters` array omits the `attributes` field. String keys are trimmed; a key that is empty after trimming, or two keys that become identical after trimming, are rejected with `resultCode` `-1`.
- `sendMultiSMSToMultiNumber()` returns `resultData` as a list of per-peer entries `['status' => bool, 'id' => int|null, 'message' => string|null]`. If the provider rejects any peer, the overall `status` is `false` and `resultCode` is `-1`, while `resultData` still holds every peer entry.
- A successful send may include an extra `warnings` key copied verbatim from the provider when it returned warnings: `['status', 'resultCode', 'resultData', 'warnings']`. Other responses have the standard three keys. `warnings` entries and the per-peer `message` strings of `sendMultiSMSToMultiNumber()` are provider-controlled text passed through as-is (not HTML-escaped or length-limited); escape and limit them before showing them in HTML or writing them to logs.

**Idempotency:** `sendSMS()`, `sendOneSMSToMultiNumber()`, `sendSMSByPattern()` and `sendMultiSMSToMultiNumber()` accept an optional trailing `?string $idempotencyKey` (8–128 characters from `A-Z a-z 0-9 . _ : -`). When it is omitted, a random UUID v4 is generated for the call. If a send times out or fails with a transport error, retry within 24 hours with the **same** key so the provider does not send the message twice. (The vendor documents this 24-hour replay window explicitly for the pattern and peer-to-peer endpoints.) These optional parameters, and the `page`/`limit` arguments of `receiveSMS()`, exist only on the `FarazSMS` instance. The `SMS` facade passes only the `Gateway` interface arguments, so through `$sms->…` a random key is generated for every send and `$sms->receiveSMS()` always fetches page 1 with limit 10. To supply a key, call the method on `$gateway` directly, e.g. `$gateway->sendSMS($to, $message, 'order-1234-retry-2')`.

#### Balance, status, inbox and contacts

```php
// Wallet balance in Toman (int); returns 0 when it cannot be retrieved
$credit = $sms->getCredit();

// Delivery status of a send request: 'pending', 'sent', 'delivered', 'failed' or 'unknown'
$status = $sms->getSMSStatus($messageId);

// Incoming messages, paged: page (default 1) and limit (1..100, default 10)
$inbox = $sms->receiveSMS();          // page 1, 10 items
$inbox = $gateway->receiveSMS(2, 50); // page 2, 50 items
// $inbox['resultData'] is the provider paged object returned verbatim
// (current_page, data, per_page, total, last_page, ...)

// Add a contact to a phone book
$contact = $gateway->addContact([
    'phone_book_id' => 12345,              // required, positive integer
    'mobile' => '09120000000',             // required, Iranian mobile number
    'name' => 'John Doe',                  // optional, string
    'prefix' => 'man',                     // optional: 'man', 'woman', 'co' or 'org'
    'attributes' => [                      // optional list of attribute entries
        ['attribute_id' => 1, 'value' => 'value'],
    ],
]);
```

- `getSMSStatus($messageId)` aggregates the delivery items of a send request. It returns `'pending'` while any item is still queued, `'delivered'` when every item is delivered, `'sent'` when at least one item is sent/delivered and none is pending, `'failed'` when every item failed, and `'unknown'` otherwise (invalid id, request failure, no items, or an unrecognised provider status). Items with status `delivery-undetermined` are counted as neither pending, sent/delivered nor failed (a list containing only such items returns `'unknown'`; a mix such as `delivered` + `delivery-undetermined` returns `'sent'`). It never throws, and it may make up to 20 sequential HTTP requests (one per result page, `STATUS_MAX_PAGES`), each bounded by the configured timeout.
- `addContact()` accepts only the keys `phone_book_id`, `mobile`, `name`, `prefix` and `attributes`; any other key is rejected with `resultCode` `-1`. The rejected key is echoed back in the message after removing control characters, redacting the API key and truncating to 50 characters. On success `resultData` is the provider's `data` value (which may be `null`).

#### Extra helper methods (not part of the `Gateway` interface or the `SMS` facade)

Two more endpoints of the official API are exposed as methods on the `FarazSMS` instance only; the `SMS` facade does not forward them:

```php
// List accessible lines (GET /ws/v1/lines/accessible)
$lines = $gateway->getLines();
$lines = $gateway->getLines('3000', true); // optional search term, optional dedicated-line filter (bool)

// Estimate the cost of a simple message in Toman (POST /ws/v1/sms/calculate-cost)
$cost = $gateway->calculateCost('Hello', 1); // text, receiverCount
$cost = $gateway->calculateCost('Hello', 2, '3000123456', 'english'); // optional line number (digits only) and number format overrides
```

- `getLines(?string $search = null, ?bool $isDedicated = null)` sends `search` (trimmed; omitted when `null` or blank) and `is_dedicated=1|0` (omitted when `null`).
- `calculateCost(string $text, int $receiverCount, ?string $lineNumber = null, ?string $numberFormat = null)` validates the input before any request is sent; on failure `resultCode` is `-1` and `resultData` is one of these Persian messages:
  - empty or whitespace-only text: «متن پیام نمی‌تواند خالی باشد.»
  - `receiverCount` below 1: «تعداد گیرندگان باید حداقل ۱ باشد.»
  - line number not digits only: «شماره خط نامعتبر است؛ شماره خط باید فقط شامل ارقام 0 تا 9 باشد.»
  - number format other than `english`/`persian`: «قالب شماره گیرندگان نامعتبر است؛ مقادیر مجاز: english یا persian.»
  - `line_number` and `number_format` default to the instance values. The estimate is in **Toman**.

> **Raw provider payload:** the vendor publishes no success schema for `/ws/v1/lines/accessible` or `/ws/v1/sms/calculate-cost`. For both helpers `resultData` is the provider's `data` value returned verbatim (for example a list of lines, or `{"cost": 1234}`, or a number) — treat it as the raw provider payload. For `getLines()` the vendor's API documentation is also inconsistent about the authentication scheme (its OpenAPI annotation says bearer while the rest of its documentation and the panel use `Api-Key`); the driver sends `Api-Key` like every other endpoint, so verify that endpoint against your own account before relying on it.

### Legacy ippanel driver (`IppanelSMS`)

Until version 1.x the class `FarazSMS` talked to the unofficial `ippanel.com` endpoint, which is not provided by Faraz SMS. That adapter was moved verbatim (same behaviour, same parameters) to `jamal13647850\smsapi\IppanelSMS`. It is **deprecated since 3.0** and will be removed in 4.0.

```php
use jamal13647850\smsapi\IppanelSMS;

$gateway = new IppanelSMS(
    'your_username',
    'your_password',
    'your_sender_number',
    'https://ippanel.com/services.jspd' // optional URL (default, unchanged)
);
```

| Before (1.x) | Now (2.0+) |
|--------------|------------|
| `new FarazSMS($username, $password, $from, $url)` using `https://ippanel.com/services.jspd` | Official service: `new FarazSMS($apiKey, $lineNumber, $baseUrl = 'https://api.iranpayamak.com', $numberFormat = 'english', $timeoutSeconds = 30)` |
| Old ippanel.com behaviour behind the name `FarazSMS` | Same behaviour under the name `IppanelSMS` (`https://ippanel.com/services.jspd` source URL, `username` / `password` / `from` / optional `$url` parameters unchanged) |
| Old credential environment variables `FARAZSMS_*` with the suffixes `USERNAME`, `PASSWORD` and `FROM` | No longer used by `FarazSMS`; use `FARAZSMS_API_KEY` and `FARAZSMS_LINE` (pass `FARAZSMS_BASE_URL` yourself as the third constructor argument if you set it) |

### SMS.ir

```php
use jamal13647850\smsapi\SMSir;

$gateway = new SMSir(
    'your_api_key',
    'your_sender_number', 
    'https://api.sms.ir/v1/send/' // optional URL
);
```

### FaraPayamak / Payamito

```php
use jamal13647850\smsapi\FaraPayamak;

$gateway = new FaraPayamak(
    'your_username',
    'your_password',
    'your_sender_number',
    'https://rest.payamak-panel.com/api/SendSMS/' // optional URL
);
```

### Elanak

```php
use jamal13647850\smsapi\Elanak;

$gateway = new Elanak(
    'your_username',
    'your_password',
    'your_sender_number',
    'http://158.58.186.243/webservice/' // optional URL
);
```

### MedianaSMS

```php
use jamal13647850\smsapi\MedianaSMS;

$gateway = new MedianaSMS(
    'your_username',
    'your_password',
    'your_sender_number',
    'https://ippanel.com/services.jspd' // optional URL
);
```

### Melipayamak

```php
use jamal13647850\smsapi\Melipayamak;

$gateway = new Melipayamak(
    'your_username',           // Username from panel
    'your_apikey',             // ApiKey from Developers menu (NOT password!)
    'your_sender_number',      // e.g., 50004000882270
    'https://rest.payamak-panel.com/api/SendSMS/' // optional URL
);
```

**⚠️ Important:** Melipayamak uses **ApiKey** authentication, not your account password. Get the ApiKey from your panel's "توسعه‌دهندگان" (Developers) menu.

#### Melipayamak Pattern SMS Example

```php
// Send SMS using pattern with parameter
$result = $gateway->sendSMSByPattern(
    '09124118355',                    // Recipient
    '',                               // Empty message (not used with patterns)
    '185341',                         // Pattern ID from panel
    ['product' => 'فرش دستباف']      // Pattern parameters
);

if ($result['status']) {
    echo "Pattern SMS sent! Message ID: " . $result['resultData'];
}
```

## Switching Between Providers

One of the main advantages of this library is the ability to easily switch between different SMS providers:

```php
// Using FarazSMS (official IranPayamak service)
$farazGateway = new FarazSMS('your_api_key', '3000123456');
$sms = new SMS($farazGateway);
$sms->sendSMS('09120000000', 'Test message');

// Switch to SMS.ir
$smsirGateway = new SMSir('api_key', 'number');
$sms = new SMS($smsirGateway);
$sms->sendSMS('09120000000', 'Test message');
```

> The previous unofficial adapter is still available as `new IppanelSMS('username', 'password', 'number')` (deprecated since 3.0).

## Architecture

This library uses a clean architecture pattern:

- **Gateway Interface**: Defines the contract all providers must implement
- **AbstractGateway**: Provides common functionality (HTTP requests, phone validation, etc.)
- **Provider Classes**: Implement provider-specific logic
- **SMS Facade**: Provides a unified interface for consumers

```
┌─────────────┐     ┌──────────────┐     ┌─────────────────┐
│     SMS     │────▶│   Gateway    │◀────│ AbstractGateway │
│   (Facade)  │     │ (Interface)  │     │   (Base Class)  │
└─────────────┘     └──────────────┘     └─────────────────┘
                                                  │
    ┌────────┬────────┬──────────┬─────────┬────┴────┬─────────┬──────────┐
    ▼        ▼        ▼          ▼         ▼         ▼         ▼          ▼
┌──────┐ ┌───────┐ ┌──────────┐ ┌───────┐ ┌────────┐ ┌────────┐ ┌──────────┐
│Faraz │ │SMS.ir ││FaraPayamak│ │Payamito│ │Mediana │ │ Elanak ││Melipayamak│
│ SMS  │ │       ││           │ │        │ │  SMS   │ │ (SOAP) ││   (REST)  │
└──────┘ └───────┘└───────────┘ └───────┘ └────────┘ └────────┘ └──────────┘
```

Provider notes: `FarazSMS` uses the official IranPayamak REST API (`https://api.iranpayamak.com`). The deprecated legacy driver `IppanelSMS` (the old unofficial adapter) is an additional `Gateway` implementation that sits alongside the classes above and is not shown in the diagram.

## Error Handling

The library provides detailed error information:

```php
$result = $sms->sendSMS('09120000000', 'Test message');

if ($result['status']) {
    // Success
    $messageId = $result['resultData'];
} else {
    // Error
    $errorCode = $result['resultCode'];
    $errorMessage = $result['resultData'];
    
    echo "Error {$errorCode}: {$errorMessage}";
}
```

Common error codes:
- `0`: Success in `FarazSMS`. Other drivers may use a different success code (for example `Melipayamak`, `SMS.ir`, `FaraPayamak` and `Payamito` return `1`)
- Negative codes (`-1` to `-5`): library-generated codes in `FarazSMS`, listed below; other drivers may also return `-1` or relay a provider error code
- Positive codes: in `FarazSMS` these are HTTP status codes or 3xx redirect codes returned as `resultCode` (see `FarazSMS` specifics below). Other drivers can return positive provider codes on success or on error (for example `Melipayamak` returns `1` on success and `16`/`17` for validation errors; `FaraPayamak`, `Payamito` and `SMS.ir` relay the provider status)
- `-1`: General error — local validation errors in `FarazSMS` (invalid recipient, empty message, invalid pattern code or attributes, invalid idempotency key, unknown or invalid contact key or contact fields, invalid paging or cost arguments, invalid multi-peer rows, unencodable payload), a provider envelope with `"status": "error"` received on an HTTP 2xx response, or a partially rejected multi-peer send (see the per-peer `resultData` entries)
- `-2`: cURL/transport error (connection failure, timeout, TLS error, …) raised before any HTTP response was received
- `-3`: JSON decode error (response body is not valid JSON; in `FarazSMS` never returned for HTTP ≥ 400, which always reports the HTTP status code)
- `-4`: Invalid response format — valid JSON that lacks a `status` of `success` or `error`, or a success payload missing the fields required by the called method (for example `data` or the send id); in `FarazSMS` also returned for an unexpected non-2xx status below 400 such as `1xx`, and never returned for HTTP ≥ 400, which always reports the HTTP status code
- `-5`: Empty response body (in `FarazSMS` never returned for HTTP ≥ 400)
- `FarazSMS` HTTP status codes: HTTP errors and 3xx redirects are returned as `resultCode` (see `FarazSMS` specifics below)

`FarazSMS` specifics:
- HTTP error responses (400, 401, 403, 404, 409, 422, 429, 5xx, …) are always returned as `resultCode` = the HTTP status code and `resultData` = a Persian message, even when the body is empty, not JSON or not a valid envelope (a generic Persian HTTP status message is used then). When the body is a valid JSON envelope, for 422 validation errors the field messages are joined; for errors that carry a machine-readable `reason` such as `insufficient_balance` a Persian explanation is used.
- 3xx responses are never followed: `resultCode` is the 3xx status code and `resultData` states that the unexpected redirect stopped the request. Requests are never retried automatically.
- `-2` is a cURL/transport error raised before any HTTP response was received. The cURL error text is appended after removing control characters, redacting the API key and truncating to 300 characters.
- Provider-supplied error detail appended in parentheses (the envelope `message`, or the 422 field messages joined with «؛ ») has C0, DEL and C1 control characters removed, occurrences of the API key redacted and the result truncated to 300 characters. It is otherwise kept verbatim, not HTML-escaped. A recognised machine-readable `reason` maps directly to a fixed Persian explanation.
- `getCredit()` and `getSMSStatus()` never throw: they return `0` and `'unknown'` respectively on any failure, including unexpected runtime errors.

## Testing

### Manual Testing

Run the manual test script (edit the placeholder credentials at the top of the file first; it does not read `.env`):

```bash
php test.php
```

The test file includes examples for all providers.

### Automated Unit Tests

We provide comprehensive PHPUnit tests for all providers:

```bash
# Install dependencies
composer install

# Run all tests
./vendor/bin/phpunit

# Run tests for specific provider
./vendor/bin/phpunit tests/MelipayamakTest.php

# Run specific test with verbose output
./vendor/bin/phpunit tests/MelipayamakTest.php --filter testSendSmsByPattern
```

**Note:** Integration tests require valid API credentials in your `.env` file. See `.env.example` for the required format.

### FarazSMS tests

The FarazSMS driver has an offline unit suite that needs no credentials and makes no network calls (the HTTP transport is replaced with a fake):

```bash
./vendor/bin/phpunit tests/FarazSMSTest.php
```

If your PHP installation has no coverage driver (Xdebug or PCOV), `phpunit.xml` still asks for coverage, so PHPUnit prints a runner warning and exits with code 1 even though every test passes. Add `--no-coverage` to run without the coverage report:

```bash
./vendor/bin/phpunit --no-coverage --do-not-cache-result tests/FarazSMSTest.php
```

`--do-not-cache-result` keeps the tracked `.phpunit.cache/test-results` file untouched; drop it only if you want PHPUnit to update its result cache.

An optional live contract suite is skipped by default. It runs only when `FARAZSMS_LIVE=1` is set in the process environment and `FARAZSMS_API_KEY`, `FARAZSMS_LINE` and `TEST_RECIPIENT_1` are set in the environment or in `.env` (the suite loads `.env` once `FARAZSMS_LIVE=1` is present). Set `FARAZSMS_LIVE_PATTERN_CODE` to also run a pattern send (spends credit) and `FARAZSMS_LIVE_PHONE_BOOK_ID` (positive integer) to also run `addContact()`, which writes a contact to that phone book.

```bash
FARAZSMS_LIVE=1 ./vendor/bin/phpunit --no-coverage --do-not-cache-result --group live tests/FarazSMSLiveTest.php
```

⚠️ The live suite talks to the real API and **spends credit** from your Faraz SMS wallet: it reads the wallet balance, sends a plain SMS to `TEST_RECIPIENT_1` and checks its delivery status, reads page 1 (5 items) of the inbox, sends a pattern SMS when `FARAZSMS_LIVE_PATTERN_CODE` is set (this also spends credit), and adds `TEST_RECIPIENT_1` to a phone book when `FARAZSMS_LIVE_PHONE_BOOK_ID` is set (a real write on the account).

`tests/MelipayamakTest.php` is an integration suite that requires live Melipayamak credentials in `.env`; it is not an offline suite.

## Contributing

Contributions are welcome! Here's how you can help:

1. Fork the repository
2. Create your feature branch: `git checkout -b feature/my-new-feature`
3. Commit your changes: `git commit -am 'Add some feature'`
4. Push to the branch: `git push origin feature/my-new-feature`
5. Submit a pull request

### Code Style

- Follow PSR-12 coding standards
- Use strict types: `declare(strict_types=1);`
- Add type hints for all parameters and return types
- Write clear documentation comments

## Security

- **Never hardcode credentials** in your code
- Use environment variables or secure configuration management
- Keep your API keys private
- The `.env` file is already in `.gitignore` - don't remove it

For detailed security guidelines, see [SECURITY.md](SECURITY.md).

## License

This project is licensed under the MIT License - see the LICENSE file for details.

## Author

**Sayyed Jamal Ghasemi**  
📧 jamal13647850@gmail.com  
🔗 [LinkedIn](https://www.linkedin.com/in/jamal1364/)

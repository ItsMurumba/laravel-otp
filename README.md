# Laravel OTP

A flexible and feature-rich Laravel package for generating and sending One-Time Passwords (OTP) through multiple channels including Email, SMS, Hostpinnacle SMS, WhatsApp, Telegram, and Slack.

## Features

- 📱 Multiple delivery channels (Email, SMS, Hostpinnacle SMS, WhatsApp, Telegram, Slack)
- 🔢 Configurable OTP formats (numeric, alphanumeric)
- ⏱️ Customizable expiration time
- 🔄 Easy channel switching
- ✅ Channel-specific validation
- 🛠️ Extensible architecture

## Requirements

- PHP 8.2 or higher
- Laravel 12 or 13 (CI is tested against both). Laravel 10 and 11 aren't supported: both have an open, unpatched CVE ([CVE-2026-48019](https://packagist.org/advisories/PKSA-mdq4-51ck-6kdq)) with no fix released for those majors.

## Installation

You can install the package via composer:

```bash
composer require itsmurumba/laravel-otp
```

After installation, publish the configuration file:

```bash
php artisan vendor:publish --provider="Itsmurumba\Otp\OtpServiceProvider"
```

## Configuration

Copy the required environment variables from `.env.example` to your `.env` file and configure them according to your needs:

```bash
cp .env.example .env
```

#### General

- `OTP_LENGTH` — length of generated codes (default: `6`)
- `OTP_EXPIRES_IN` — expiration time in minutes (default: `5`)
- `OTP_GENERATOR` — `numeric` or `alphanumeric` (default: `numeric`)

The package supports the following channels, each requiring specific configurations:

#### Email

- Requires Laravel mail settings
- Uses standard Laravel mail configuration

#### SMS

- Requires SMS API credentials
- Configure `SMS_API_KEY` and `SMS_API_URL`

#### Hostpinnacle SMS

- Requires the Hostpinnacle package: `composer require itsmurumba/laravel-hostpinnacle`. The channel is there only when that package is installed.
- Configure `HOSTPINNACLE_API_KEY`, `HOSTPINNACLE_SENDER_ID`, `HOSTPINNACLE_LOGIN_USERNAME`, `HOSTPINNACLE_LOGIN_PASSWORD` and `HOSTPINNACLE_BASE_URL`

#### WhatsApp

- Requires WhatsApp Business API credentials
- Configure `WHATSAPP_API_KEY` and `WHATSAPP_API_URL`

#### Telegram

- Requires Telegram Bot Token
- Configure `TELEGRAM_BOT_TOKEN`

#### Slack

- Requires Slack Webhook URL
- Configure `SLACK_WEBHOOK_URL`

## Usage

### Basic Usage

```php
use Itsmurumba\Otp\Facades\Otp;

// Generate and send an OTP (defaults to config('otp.default_channels'), "sms" out of the box)
$otp = Otp::generateAndSend('recipient@example.com', 'email');

// Verify an OTP
$isValid = Otp::verify('recipient@example.com', $otp);
```

You can also resolve the underlying service directly instead of the facade (via the `otp()` helper or the `otp` container binding):

```php
$otpService = otp(); // same as app('otp')

$otp = $otpService->length(6)
    ->expiresIn(10)
    ->rateLimit(3, 15)
    ->generateAndSend('recipient@example.com', 'email');

$isValid = $otpService->verify('recipient@example.com', $otp);
```

`length()`, `expiresIn()` and `rateLimit()` apply only to the calls chained after them. Everything else uses `config/otp.php`. `rateLimit()` also covers checking codes, so chain it before `verify()` too if you change it in code.

**Changed after v0.0.1:** before, they changed the shared service for good. Code such as `$service->rateLimit(2, 15);` that ignores the result no longer has any effect: chain the next call or write `$service = $service->rateLimit(2, 15);`.

### Channel-Specific Usage

#### Email

```php
use Itsmurumba\Otp\Channels\EmailChannel;

$channel = new EmailChannel();
$result = $channel->send('user@example.com', '123456');
```

#### SMS

```php
use Itsmurumba\Otp\Channels\SmsChannel;

$channel = new SmsChannel();
$result = $channel->send('+1234567890', '123456');
```

#### Hostpinnacle SMS

Use one phone number with its country code, with or without `+`. `{otp}` in the message is replaced by the code.

```php
$otp = otp()->generateAndSend('+254700000000', 'hostpinnacle', [
    'message' => 'Your Acme code is {otp}. It expires in 5 minutes.',
]);
```

#### WhatsApp

```php
use Itsmurumba\Otp\Channels\WhatsAppChannel;

$channel = new WhatsAppChannel();
$result = $channel->send('+1234567890', '123456');
```

#### Telegram

```php
use Itsmurumba\Otp\Channels\TelegramChannel;

$channel = new TelegramChannel();
$result = $channel->send('chat_id', '123456');
```

#### Slack

```php
use Itsmurumba\Otp\Channels\SlackChannel;

$channel = new SlackChannel();
$result = $channel->send('#channel-name', '123456');
```

### Sending via Multiple Channels

Pass an array of channel names to send the same OTP through more than one channel:

```php
$otp = $otpService->generateAndSend('+1234567890', ['sms', 'whatsapp']);
```

### When a code can't be sent

If no channel accepts the message, `generateAndSend()` throws `OtpNotSentException` and cancels the code. The request still counts towards the sending limit. If at least one channel accepts it, nothing is thrown.

```php
use Itsmurumba\Otp\Exceptions\OtpNotSentException;

try {
    otp()->generateAndSend('+1234567890', ['sms', 'whatsapp']);
} catch (OtpNotSentException $e) {
    return back()->withErrors(['phone' => 'We could not send your code. Please try again.']);
}
```

The reason is in your log, not in the exception.

**Changed after v0.0.1:** before, `generateAndSend()` returned the code as if it had been sent.

**Changed after v0.0.1:** before, a failed connection logged the address it tried, and so your Telegram bot token or Slack webhook. Search your old logs for `Failed to send OTP` lines that contain an address. If a Telegram line does, get a new token from BotFather. If a Slack line does, create a new webhook and remove the old one. Check the SMS and WhatsApp lines too if your provider's address holds a secret.

### OTP Verification

```php
$isValid = $otpService->verify('+1234567890', $otp);
```

`verify()` checks the code against the newest one sent to that identifier and returns `true` once. It returns `false` for a wrong, expired, used or replaced code.

- **Only the newest code works.** Sending another code cancels the earlier one.
- **Tries are limited.** `rate_limit` in `config/otp.php` (3 in 15 minutes by default) applies to sending and to checking, counted separately. Past the limit, both throw `RateLimitExceededException`, so catch it around `verify()` too. A new code does not reset the count of tries; a correct one does.
- **Spellings share one limit.** Case, spaces and phone punctuation (`+`, brackets, dashes) are ignored when counting. Still save and pass each phone number in one format: `0712…` and `254712…` count as two people.
- **Codes are stored as a keyed hash.** This needs `APP_KEY`. Changing the key cancels codes already sent.
- **Limits live in the cache.** Use a store that all your servers share, such as Redis or the database, not `array`.

`generateAndSend()` returns the code so you can test with it. Never send it back to the browser.

### Upgrading from v0.0.1-rc.1

Nothing in the API changed and there is no migration. Codes sent just before the upgrade stop working, so those people need a new one.

## Testing

```bash
composer test
```

To run the test suite with code coverage (requires Xdebug or PCOV):

```bash
composer test:coverage
```

## Security

OTP codes are hashed (SHA-256) before being stored, so a database read or leaked backup doesn't expose usable codes. Generated codes are only ever returned to your application in plaintext, to send via a channel.

If you discover any security-related issues, please email kevmurumba@gmail.com instead of using the issue tracker.

## Credits

- [Kelvin Murumba](https://github.com/itsmurumba)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

<?php

use Itsmurumba\Otp\Services\OtpService;
use Itsmurumba\Otp\Channels\EmailChannel;
use Itsmurumba\Otp\Contracts\ChannelInterface;
use Itsmurumba\Otp\Contracts\GeneratorInterface;
use Itsmurumba\Otp\Exceptions\InvalidChannelException;
use Itsmurumba\Otp\Exceptions\OtpNotSentException;
use Itsmurumba\Otp\Exceptions\RateLimitExceededException;
use Itsmurumba\Otp\Mail\OtpMail;
use Itsmurumba\Otp\Models\Otp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    Http::fake();
    config(['otp.channels.sms' => ['api_key' => 'test-api-key', 'api_url' => 'https://sms.test/send']]);
});

function serviceWithChannels(array $results): OtpService
{
    $generator = Mockery::mock(GeneratorInterface::class);
    $generator->shouldReceive('generate')->andReturn('493817');
    $service = new OtpService($generator);

    foreach ($results as $name => $result) {
        $channel = Mockery::mock(ChannelInterface::class);
        $channel->shouldReceive('getName')->andReturn($name);
        $channel->shouldReceive('send')->andReturn($result);
        $service->registerChannel($channel);
    }

    return $service;
}

test('it generates and sends an OTP via the default sms channel', function () {
    $service = new OtpService();
    $recipient = '+1234567890';

    $otp = $service->generateAndSend($recipient);

    expect($otp)->toBeString()->toHaveLength(6);
    $this->assertDatabaseHas('otps', [
        'identifier' => $recipient,
        'code' => hash_hmac('sha256', $otp, config('app.key')),
        'channel' => 'sms',
    ]);
});

test('it generates and sends an OTP via a registered channel', function () {
    Mail::fake();

    $service = new OtpService();
    $service->registerChannel(new EmailChannel());
    $recipient = 'test@example.com';

    $otp = $service->generateAndSend($recipient, 'email');

    expect($otp)->toBeString()->toHaveLength(6);
    Mail::assertSent(fn (OtpMail $mail) => $mail->hasTo($recipient));
});

test('it throws for a channel that is not registered', function () {
    $service = new OtpService();

    $service->generateAndSend('test@example.com', 'unregistered-channel');
})->throws(InvalidChannelException::class);

test('it verifies a valid otp and marks it as verified', function () {
    $service = new OtpService();
    $recipient = '+1234567890';

    $otp = $service->generateAndSend($recipient);

    expect($service->verify($recipient, $otp))->toBeTrue();
    $this->assertDatabaseHas('otps', [
        'identifier' => $recipient,
        'code' => hash_hmac('sha256', $otp, config('app.key')),
        'verified' => true,
    ]);
});

test('it fails verification for an incorrect otp', function () {
    $service = new OtpService();
    $recipient = '+1234567890';

    $service->generateAndSend($recipient);

    expect($service->verify($recipient, 'wrong-otp'))->toBeFalse();
});

test('it enforces rate limiting', function () {
    $service = (new OtpService())->rateLimit(2, 15);
    $recipient = '+1234567890';

    $service->generateAndSend($recipient);
    $service->generateAndSend($recipient);

    $service->generateAndSend($recipient);
})->throws(RateLimitExceededException::class);

test('it rate limits verification attempts independently from generation', function () {
    $service = (new OtpService())->rateLimit(2, 15);
    $recipient = '+1234567890';

    $otp = $service->generateAndSend($recipient);

    expect($service->verify($recipient, 'wrong-1'))->toBeFalse();
    expect($service->verify($recipient, 'wrong-2'))->toBeFalse();

    expect(fn () => $service->verify($recipient, $otp))
        ->toThrow(RateLimitExceededException::class);
});

test('it resolves a container instance wired from config', function () {
    config([
        'otp.length' => 4,
        'otp.expires_in' => 1,
        'otp.rate_limit' => ['max_attempts' => 1, 'decay_minutes' => 15],
    ]);

    $service = $this->app->make('otp');
    $recipient = '+1234567890';

    $otp = $service->generateAndSend($recipient);
    expect($otp)->toHaveLength(4);

    expect(fn () => $service->generateAndSend($recipient))
        ->toThrow(RateLimitExceededException::class);
});

test('settings chained on one call do not affect the next', function () {
    config([
        'otp.length' => 4,
        'otp.expires_in' => 3,
        'otp.rate_limit' => ['max_attempts' => 2, 'decay_minutes' => 15],
    ]);
    $this->freezeSecond();

    $first = app('otp')->length(8)->expiresIn(30)->rateLimit(1, 60)->generateAndSend('+1234567890');
    expect($first)->toHaveLength(8);
    expect(Otp::latest('id')->first()->expires_at->equalTo(now()->addMinutes(30)))->toBeTrue();

    $second = app('otp')->generateAndSend('+1234567890');
    expect($second)->toHaveLength(4);
    expect(Otp::latest('id')->first()->expires_at->equalTo(now()->addMinutes(3)))->toBeTrue();

    expect(fn () => app('otp')->generateAndSend('+1234567890'))->toThrow(RateLimitExceededException::class);
});

test('a limit chained on one call does not change the limit on checking', function () {
    config(['otp.rate_limit' => ['max_attempts' => 1, 'decay_minutes' => 15]]);

    app('otp')->rateLimit(50, 15)->generateAndSend('+1234567890');

    expect(app('otp')->verify('+1234567890', 'wrong-1'))->toBeFalse();
    expect(fn () => app('otp')->verify('+1234567890', 'wrong-2'))->toThrow(RateLimitExceededException::class);
});

test('it falls back to the configured default channel when none is given', function () {
    Mail::fake();
    config(['otp.default_channels' => 'email']);

    $service = $this->app->make('otp');
    $recipient = 'test@example.com';

    $service->generateAndSend($recipient);

    Mail::assertSent(fn (OtpMail $mail) => $mail->hasTo($recipient));
});

test('it stores a keyed hash, not the code or a plain digest of it', function () {
    $service = new OtpService();

    $otp = $service->generateAndSend('+1234567890');

    expect(Otp::sole()->code)->not->toBe($otp)->not->toBe(hash('sha256', $otp));
});

test('it refuses to run without an application key', function () {
    config(['app.key' => null]);

    (new OtpService())->generateAndSend('+1234567890');
})->throws(RuntimeException::class);

test('a new code cancels the earlier one', function () {
    $generator = Mockery::mock(GeneratorInterface::class);
    $generator->shouldReceive('generate')->andReturn('111111', '222222');
    $service = new OtpService($generator);
    $recipient = '+1234567890';

    $service->generateAndSend($recipient);
    $service->generateAndSend($recipient);

    expect($service->verify($recipient, '111111'))->toBeFalse();
    expect($service->verify($recipient, '222222'))->toBeTrue();
});

test('a new code leaves other recipients codes alone', function () {
    $service = new OtpService();

    $first = $service->generateAndSend('+1234567890');
    $service->generateAndSend('+1987654321');

    expect($service->verify('+1234567890', $first))->toBeTrue();
});

test('a code works only once', function () {
    $service = new OtpService();
    $recipient = '+1234567890';
    $otp = $service->generateAndSend($recipient);

    expect($service->verify($recipient, $otp))->toBeTrue();
    expect($service->verify($recipient, $otp))->toBeFalse();
});

test('only one of two simultaneous checks can use a code', function () {
    $service = new OtpService();
    $service->generateAndSend('+1234567890');
    $first = Otp::sole();
    $second = Otp::sole();

    expect($first->markAsVerified())->toBeTrue();
    expect($second->markAsVerified())->toBeFalse();
});

test('a new code does not clear the count of wrong tries', function () {
    $service = (new OtpService())->rateLimit(2, 15);
    $recipient = '+1234567890';

    $service->generateAndSend($recipient);
    $service->verify($recipient, 'wrong-1');
    $service->verify($recipient, 'wrong-2');
    $otp = $service->generateAndSend($recipient);

    expect(fn () => $service->verify($recipient, $otp))
        ->toThrow(RateLimitExceededException::class);
});

test('wrong tries are forgotten once the window passes', function () {
    $service = (new OtpService())->rateLimit(1, 15);
    $recipient = '+1234567890';
    $service->verify($recipient, 'wrong-1');

    $this->travel(16)->minutes();

    $otp = $service->generateAndSend($recipient);
    expect($service->verify($recipient, $otp))->toBeTrue();
});

test('an unregistered channel leaves the current code and the send limit untouched', function () {
    $service = (new OtpService())->rateLimit(2, 15);
    $recipient = '+1234567890';
    $otp = $service->generateAndSend($recipient);

    expect(fn () => $service->generateAndSend($recipient, 'unregistered-channel'))
        ->toThrow(InvalidChannelException::class);
    expect(Otp::count())->toBe(1);
    expect($service->verify($recipient, $otp))->toBeTrue();
});

test('a code sent to one address does not work for another the database treats as equal', function () {
    // MySQL's default collations ignore accents, so stand in for one here
    DB::connection()->getPdo()->sqliteCreateCollation('loose', fn ($a, $b) => strcmp(Str::ascii($a), Str::ascii($b)));
    Schema::table('otps', fn (Blueprint $table) => $table->string('identifier')->collation('loose')->change());
    $service = new OtpService();

    $otp = $service->generateAndSend('josé@example.com');

    expect($service->verify('jose@example.com', $otp))->toBeFalse();
    expect($service->verify('josé@example.com', $otp))->toBeTrue();
});

test('a correct code does not clear the wrong tries of a look-alike address', function () {
    $service = (new OtpService())->rateLimit(1, 15);
    $service->verify('jose@example.com', 'wrong-1');

    $service->verify('josé@example.com', $service->generateAndSend('josé@example.com'));

    expect(fn () => $service->verify('jose@example.com', 'wrong-2'))
        ->toThrow(RateLimitExceededException::class);
});

test('a refused check does not put the code in the stack trace', function () {
    ini_set('zend.exception_ignore_args', '0');
    $service = (new OtpService())->rateLimit(1, 15);
    $service->verify('+1234567890', '493817');

    try {
        $service->verify('+1234567890', '493817');
    } catch (RateLimitExceededException $e) {
        expect($e->getTraceAsString())->toContain('verify')->not->toContain('493817');

        return;
    }

    $this->fail('The second check was not refused.');
});

test('it does not throw when at least one channel sends', function (array $results) {
    $service = serviceWithChannels($results);

    $otp = $service->generateAndSend('+1234567890', ['first', 'second']);

    expect($service->verify('+1234567890', $otp))->toBeTrue();
})->with([
    'both send' => [['first' => true, 'second' => true]],
    'only the first sends' => [['first' => true, 'second' => false]],
    'only the second sends' => [['first' => false, 'second' => true]],
]);

test('it throws and cancels the code when no channel sends', function () {
    $this->freezeSecond();
    $service = serviceWithChannels(['first' => false, 'second' => false]);

    expect(fn () => $service->generateAndSend('+1234567890', ['first', 'second']))
        ->toThrow(function (OtpNotSentException $e) {
            expect($e->getMessage())->toContain('first, second')->not->toContain('493817');
        });

    expect($service->verify('+1234567890', '493817'))->toBeFalse();
});

test('a code that could not be sent counts towards the sending limit', function () {
    $service = serviceWithChannels(['first' => false])->rateLimit(1, 15);

    expect(fn () => $service->generateAndSend('+1234567890', 'first'))->toThrow(OtpNotSentException::class);
    expect(fn () => $service->generateAndSend('+1234567890', 'first'))->toThrow(RateLimitExceededException::class);
});

test('the exception for an unsent code does not hold the provider key', function () {
    config(['otp.channels.sms' => ['api_key' => 'secret-key', 'api_url' => 'https://down.test/send']]);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['*' => Http::response(['error' => 'bad key secret-key'], 401)]);

    expect(fn () => (new OtpService())->generateAndSend('+1234567890'))
        ->toThrow(fn (OtpNotSentException $e) => expect((string) $e)->not->toContain('secret-key'));
});

test('it cleans up expired and verified otps', function () {
    $service = new OtpService();

    Otp::create([
        'identifier' => 'expired@example.com',
        'code' => '123456',
        'channel' => 'email',
        'expires_at' => now()->subMinute(),
    ]);

    Otp::create([
        'identifier' => 'active@example.com',
        'code' => '654321',
        'channel' => 'email',
        'expires_at' => now()->addMinutes(5),
    ]);

    $deleted = $service->cleanup();

    expect($deleted)->toBe(1);
    $this->assertDatabaseHas('otps', ['identifier' => 'active@example.com']);
    $this->assertDatabaseMissing('otps', ['identifier' => 'expired@example.com']);
});

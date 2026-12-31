<?php

use Itsmurumba\Hostpinnacle\HostpinnacleServiceProvider;
use Itsmurumba\Otp\Channels\HostpinnacleChannel;
use Itsmurumba\Otp\Channels\SlackChannel;
use Itsmurumba\Otp\Channels\SmsChannel;
use Itsmurumba\Otp\Channels\TelegramChannel;
use Itsmurumba\Otp\Channels\WhatsAppChannel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

test('a provider reply that repeats the code is not logged', function (string $channel) {
    config([
        'otp.channels.sms' => ['api_key' => 'test', 'api_url' => 'https://provider.test/send'],
        'otp.channels.whatsapp' => ['api_key' => 'test', 'api_url' => 'https://provider.test/send'],
        'otp.channels.telegram.bot_token' => 'test',
        'otp.channels.slack.webhook_url' => 'https://provider.test/send',
    ]);
    Http::fake(['*' => Http::response(['error' => 'Rejected: Your OTP code is: 493817'], 400)]);
    $logged = [];
    Event::listen(function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message . json_encode($event->context);
    });

    expect((new $channel())->send('+1234567890', '493817'))->toBeFalse();

    expect($logged)->toHaveCount(1);
    expect($logged[0])->toContain('400')->not->toContain('493817');
})->with([SmsChannel::class, WhatsAppChannel::class, TelegramChannel::class, SlackChannel::class]);

test('a failed connection does not log the address, which can hold a secret', function (string $channel, string $name) {
    config([
        'otp.channels.sms' => ['api_key' => 'test', 'api_url' => 'https://provider.test/SECRET'],
        'otp.channels.whatsapp' => ['api_key' => 'test', 'api_url' => 'https://provider.test/SECRET'],
        'otp.channels.telegram.bot_token' => 'SECRET',
        'otp.channels.slack.webhook_url' => 'https://provider.test/SECRET',
        'hostpinnacle' => ['apiKey' => 'test', 'userId' => 'test', 'password' => 'test', 'senderId' => 'test', 'baseUrl' => 'https://provider.test/SECRET'],
    ]);
    $this->app->register(HostpinnacleServiceProvider::class);
    $address = null;
    Http::fake(function ($request) use (&$address) {
        $address = $request->url();

        return Http::failedConnection("cURL error 28: Timed out for {$address}");
    });
    $logged = [];
    Event::listen(function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message . json_encode($event->context);
    });

    expect((new $channel())->send('+1234567890', '493817'))->toBeFalse();

    expect($address)->toContain('SECRET');
    expect($logged)->toHaveCount(1);
    expect($logged[0])
        ->toContain($name, 'ConnectionException', 'cURL error 28')
        ->not->toContain('SECRET')
        ->not->toContain('://');
})->with([
    [SmsChannel::class, 'SMS'],
    [WhatsAppChannel::class, 'WhatsApp'],
    [TelegramChannel::class, 'Telegram'],
    [SlackChannel::class, 'Slack'],
    [HostpinnacleChannel::class, 'Hostpinnacle'],
]);

test('a channel without its settings says so in the log', function (string $channel) {
    config(['otp.channels' => []]);
    Http::fake();
    $logged = [];
    Event::listen(function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message;
    });

    expect((new $channel())->send('+1234567890', '493817'))->toBeFalse();

    expect($logged)->toHaveCount(1);
    expect($logged[0])->toContain('not configured');
    Http::assertNothingSent();
})->with([SmsChannel::class, WhatsAppChannel::class, TelegramChannel::class, SlackChannel::class]);

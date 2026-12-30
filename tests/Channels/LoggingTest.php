<?php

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

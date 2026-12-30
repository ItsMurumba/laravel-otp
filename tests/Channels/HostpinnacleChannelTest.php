<?php

use Itsmurumba\Hostpinnacle\HostpinnacleServiceProvider;
use Itsmurumba\Otp\Channels\HostpinnacleChannel;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['hostpinnacle' => [
        'apiKey' => 'test-api-key',
        'senderId' => 'TEST',
        'username' => 'test-user',
        'password' => 'test-password',
        'baseUrl' => 'https://hostpinnacle.test',
    ]]);
    $this->app->register(HostpinnacleServiceProvider::class);

    $this->logged = '';
    Event::listen(function (MessageLogged $event) {
        $this->logged .= $event->message . json_encode($event->context);
    });
});

test('it sends an OTP through Hostpinnacle', function () {
    Http::fake(['hostpinnacle.test/send' => Http::response(['status' => 'success'])]);

    $otp = app('otp')->generateAndSend('+254700000000', 'hostpinnacle', ['message' => 'Acme: {otp}']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->isForm()
        && $request->hasHeader('apikey', 'test-api-key')
        && $request['mobile'] === '254700000000'
        && $request['msg'] === "Acme: {$otp}");
    expect($this->logged)->toBe('');
});

test('it uses the default text when none is given', function () {
    Http::fake(['*' => Http::response(['status' => 'success'])]);

    $otp = app('otp')->generateAndSend('254700000000', 'hostpinnacle');

    Http::assertSent(fn (Request $request) => $request['msg'] === "Your OTP code is: {$otp}");
});

test('it returns false and keeps the code out of the log when sending fails', function (Closure $reply) {
    Http::fake(['*' => $reply]);

    expect((new HostpinnacleChannel())->send('+254700000000', '493817'))->toBeFalse();
    expect($this->logged)->not->toBe('')->not->toContain('493817')->not->toContain('254700000000');
})->with([
    'refusal with HTTP 200' => fn () => fn () => Http::response(['status' => 'error', 'reason' => 'Refused: Your OTP code is: 493817']),
    'HTTP 500' => fn () => fn () => Http::response(['status' => 'success'], 500),
    'unreadable reply' => fn () => fn () => Http::response('Your OTP code is: 493817'),
    'connection failure' => fn () => Http::failedConnection(),
]);

test('it refuses anything but one phone number', function (string $recipient) {
    Http::fake();

    expect((new HostpinnacleChannel())->send($recipient, '493817'))->toBeFalse();
    Http::assertNothingSent();
})->with(['254700000000,254700000001', 'test@example.com', '']);

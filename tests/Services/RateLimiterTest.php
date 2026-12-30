<?php

use Itsmurumba\Otp\Services\RateLimiter;

test('attempt allows up to the limit, then refuses', function () {
    $limiter = (new RateLimiter())->maxAttempts(2);

    expect($limiter->attempt('a'))->toBeTrue();
    expect($limiter->attempt('a'))->toBeTrue();
    expect($limiter->attempt('a'))->toBeFalse();
    expect($limiter->attempt('b'))->toBeTrue();
});

test('spellings of one address or phone number share one limit', function (string $identifier, string $other) {
    $limiter = (new RateLimiter())->maxAttempts(1);

    expect($limiter->attempt($identifier))->toBeTrue();
    expect($limiter->attempt($other))->toBeFalse();
})->with([
    'case' => ['jane@example.com', 'JANE@example.com'],
    'spaces' => ['jane@example.com', ' jane@example.com '],
    'invisible characters' => ['jane@example.com', "jane@example.com\u{0080}\u{200B}"],
    'phone without plus' => ['+1234567890', '1234567890'],
    'phone with punctuation' => ['+1234567890', '+1 (234) 567-890'],
]);

test('identifiers of different people do not share a limit', function (string $identifier, string $other) {
    $limiter = (new RateLimiter())->maxAttempts(1);

    expect($limiter->attempt($identifier))->toBeTrue();
    expect($limiter->attempt($other))->toBeTrue();
})->with([
    'accents' => ['jose@example.com', 'josé@example.com'],
    'negative chat ids' => ['1234567890', '-1234567890'],
]);

test('the window starts at the first try and is not extended by later ones', function () {
    $limiter = (new RateLimiter())->maxAttempts(1)->decayMinutes(15);
    $limiter->attempt('a');

    $this->travel(10)->minutes();
    expect($limiter->attempt('a'))->toBeFalse();

    $this->travel(6)->minutes();
    expect($limiter->attempt('a'))->toBeTrue();
});

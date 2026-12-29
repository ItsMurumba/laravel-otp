<?php

use Itsmurumba\Otp\Services\RateLimiter;

test('attempt allows up to the limit, then refuses', function () {
    $limiter = (new RateLimiter())->maxAttempts(2);

    expect($limiter->attempt('a'))->toBeTrue();
    expect($limiter->attempt('a'))->toBeTrue();
    expect($limiter->attempt('a'))->toBeFalse();
    expect($limiter->attempt('b'))->toBeTrue();
});

test('spellings a database may treat as equal share one limit', function () {
    $limiter = (new RateLimiter())->maxAttempts(1);

    expect($limiter->attempt('jose@example.com'))->toBeTrue();
    expect($limiter->attempt('JOSE@example.com'))->toBeFalse();
    expect($limiter->attempt(' josé@example.com '))->toBeFalse();
});

test('the window starts at the first try and is not extended by later ones', function () {
    $limiter = (new RateLimiter())->maxAttempts(1)->decayMinutes(15);
    $limiter->attempt('a');

    $this->travel(10)->minutes();
    expect($limiter->attempt('a'))->toBeFalse();

    $this->travel(6)->minutes();
    expect($limiter->attempt('a'))->toBeTrue();
});

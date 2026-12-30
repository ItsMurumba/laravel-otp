<?php

namespace Itsmurumba\Otp\Services;

use Illuminate\Support\Facades\RateLimiter as LaravelRateLimiter;

class RateLimiter
{
    /**
     * @var string
     */
    protected $prefix = 'otp:rate-limit:';

    /**
     * @var int
     */
    protected $maxAttempts = 3;

    /**
     * @var int
     */
    protected $decayMinutes = 15;

    /**
     * Create a new rate limiter instance
     *
     * @param string $prefix Cache key prefix, so separate limiters (e.g. generate vs verify) don't share a bucket
     */
    public function __construct(string $prefix = 'otp:rate-limit:')
    {
        $this->prefix = $prefix;
    }

    /**
     * Check if the identifier has exceeded the rate limit
     *
     * @param string $identifier
     * @return bool
     */
    public function tooManyAttempts(string $identifier): bool
    {
        return LaravelRateLimiter::tooManyAttempts($this->getKey($identifier), $this->maxAttempts);
    }

    /**
     * Increment the rate limit counter
     *
     * @param string $identifier
     * @return int
     */
    public function hit(string $identifier): int
    {
        return LaravelRateLimiter::hit($this->getKey($identifier), $this->decayMinutes * 60);
    }

    /**
     * Count an attempt and report whether it is within the limit. Counting comes first, so
     * attempts made at the same moment can't all pass on the same count.
     *
     * @param string $identifier
     * @return bool
     */
    public function attempt(string $identifier): bool
    {
        return !$this->tooManyAttempts($identifier) && $this->hit($identifier) <= $this->maxAttempts;
    }

    /**
     * Get the number of attempts remaining
     *
     * @param string $identifier
     * @return int
     */
    public function remaining(string $identifier): int
    {
        return max(0, LaravelRateLimiter::remaining($this->getKey($identifier), $this->maxAttempts));
    }

    /**
     * Reset the rate limit counter
     *
     * @param string $identifier
     * @return void
     */
    public function reset(string $identifier): void
    {
        LaravelRateLimiter::clear($this->getKey($identifier));
    }

    /**
     * Get the cache key for the identifier. Spellings of one address or phone number share a
     * key, so they share one limit. Look-alikes that can belong to different people (accents,
     * negative chat ids) must not, or one person could clear another's count.
     *
     * @param string $identifier
     * @return string
     */
    public function getKey(string $identifier): string
    {
        $key = strtolower(preg_replace('/[\s\p{Z}\p{C}]+/u', '', $identifier) ?? $identifier);

        if (preg_match('/^\+?[\d(][\d().-]*$/D', $key)) {
            $key = preg_replace('/\D/', '', $key);
        }

        // Hashed because Laravel's limiter strips accents from its keys
        return $this->prefix . hash('sha256', $key);
    }

    /**
     * Set the maximum number of attempts
     *
     * @param int $maxAttempts
     * @return self
     */
    public function maxAttempts(int $maxAttempts): self
    {
        $this->maxAttempts = $maxAttempts;
        return $this;
    }

    /**
     * Set the decay time in minutes
     *
     * @param int $minutes
     * @return self
     */
    public function decayMinutes(int $minutes): self
    {
        $this->decayMinutes = $minutes;
        return $this;
    }
}

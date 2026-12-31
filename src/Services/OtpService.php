<?php

namespace Itsmurumba\Otp\Services;

use Itsmurumba\Otp\Contracts\ChannelInterface;
use Itsmurumba\Otp\Contracts\GeneratorInterface;
use Itsmurumba\Otp\Generators\NumericGenerator;
use Itsmurumba\Otp\Channels\SmsChannel;
use Itsmurumba\Otp\Models\Otp;
use Itsmurumba\Otp\Exceptions\InvalidChannelException;
use Itsmurumba\Otp\Exceptions\OtpNotSentException;
use Itsmurumba\Otp\Exceptions\RateLimitExceededException;
use Carbon\Carbon;
use RuntimeException;

class OtpService
{
    /**
     * @var GeneratorInterface
     */
    protected $generator;

    /**
     * @var array
     */
    protected $channels = [];

    /**
     * @var int
     */
    protected $length = 6;

    /**
     * @var int
     */
    protected $expiresIn = 5; // minutes

    /**
     * @var RateLimiter
     */
    protected $rateLimiter;

    /**
     * @var RateLimiter
     */
    protected $verifyRateLimiter;

    /**
     * Create a new OTP service instance
     *
     * @param GeneratorInterface|null $generator
     * @param RateLimiter|null $rateLimiter
     */
    public function __construct(?GeneratorInterface $generator = null, ?RateLimiter $rateLimiter = null)
    {
        $this->generator = $generator ?? new NumericGenerator();
        $this->rateLimiter = $rateLimiter ?? new RateLimiter();
        $this->verifyRateLimiter = new RateLimiter('otp:verify-rate-limit:');
        $this->registerDefaultChannels();
    }

    /**
     * Register default channels
     *
     * @return void
     */
    protected function registerDefaultChannels(): void
    {
        $this->registerChannel(new SmsChannel());
    }

    /**
     * Register a new channel
     *
     * @param ChannelInterface $channel
     * @return void
     */
    public function registerChannel(ChannelInterface $channel): void
    {
        $this->channels[$channel->getName()] = $channel;
    }

    /**
     * Get a copy of the service with another OTP length. The service is shared, so changing it
     * would carry over to later calls.
     *
     * @param int $length
     * @return self
     */
    public function length(int $length): self
    {
        $copy = clone $this;
        $copy->length = $length;
        return $copy;
    }

    /**
     * Get a copy of the service with another OTP expiration time
     *
     * @param int $minutes
     * @return self
     */
    public function expiresIn(int $minutes): self
    {
        $copy = clone $this;
        $copy->expiresIn = $minutes;
        return $copy;
    }

    /**
     * Get a copy of the service with other rate limiting parameters
     *
     * @param int $maxAttempts
     * @param int $decayMinutes
     * @return self
     */
    public function rateLimit(int $maxAttempts, int $decayMinutes): self
    {
        $copy = clone $this;
        $copy->rateLimiter = (clone $this->rateLimiter)->maxAttempts($maxAttempts)
            ->decayMinutes($decayMinutes);
        $copy->verifyRateLimiter = (clone $this->verifyRateLimiter)->maxAttempts($maxAttempts)
            ->decayMinutes($decayMinutes);
        return $copy;
    }

    /**
     * Generate and send OTP
     *
     * @param string $recipient
     * @param string|array|null $channels Defaults to config('otp.default_channels') when omitted
     * @param array $data
     * @return string
     * @throws InvalidChannelException
     * @throws RateLimitExceededException
     * @throws OtpNotSentException When no channel accepted the message
     */
    public function generateAndSend(string $recipient, $channels = null, array $data = []): string
    {
        $channels = $channels ?? config('otp.default_channels', 'sms');

        $channelNames = is_array($channels) ? $channels : [$channels];

        foreach ($channelNames as $channel) {
            if (!isset($this->channels[$channel])) {
                throw new InvalidChannelException("Channel {$channel} is not registered.");
            }
        }

        if (!$this->rateLimiter->attempt($recipient)) {
            throw new RateLimitExceededException(
                "Too many OTP attempts. Please try again later.",
                $this->rateLimiter->remaining($recipient)
            );
        }

        $otp = $this->generator->generate($this->length);
        $hash = $this->hash($otp);

        // Only the newest code works
        Otp::forIdentifier($recipient)->valid()->update(['expires_at' => Carbon::now()]);

        $otpRecord = Otp::create([
            'identifier' => $recipient,
            'code' => $hash,
            'channel' => implode(',', $channelNames),
            'expires_at' => Carbon::now()->addMinutes($this->expiresIn),
        ]);

        $sent = false;

        foreach ($channelNames as $channel) {
            $sent = $this->channels[$channel]->send($recipient, $otp, $data) || $sent;
        }

        if (!$sent) {
            $otpRecord->update(['expires_at' => Carbon::now()->subSecond()]);

            throw new OtpNotSentException('The code could not be sent through: ' . implode(', ', $channelNames) . '.');
        }

        return $otp;
    }

    /**
     * Verify an OTP
     *
     * @param string $identifier
     * @param string $otp
     * @return bool
     * @throws RateLimitExceededException
     */
    public function verify(string $identifier, #[\SensitiveParameter] string $otp): bool
    {
        if (!$this->verifyRateLimiter->attempt($identifier)) {
            throw new RateLimitExceededException(
                "Too many OTP verification attempts. Please try again later.",
                $this->verifyRateLimiter->remaining($identifier)
            );
        }

        $otpRecord = Otp::forIdentifier($identifier)->latest('id')->first();

        // The database may match a different identifier, e.g. MySQL ignores accents by default
        if (!$otpRecord?->isValid()
            || $this->verifyRateLimiter->getKey($otpRecord->identifier) !== $this->verifyRateLimiter->getKey($identifier)
            || !hash_equals($otpRecord->code, $this->hash($otp))
            || !$otpRecord->markAsVerified()) {
            return false;
        }

        // Reset rate limits on successful verification
        $this->rateLimiter->reset($identifier);
        $this->verifyRateLimiter->reset($identifier);

        return true;
    }

    /**
     * Hash an OTP code for storage/comparison. Keyed with the application key, because a
     * plain digest of a short code can be reversed by trying every code.
     *
     * @param string $otp
     * @return string
     * @throws RuntimeException
     */
    private function hash(#[\SensitiveParameter] string $otp): string
    {
        $key = config('app.key');

        if (empty($key)) {
            throw new RuntimeException('Set an application key (APP_KEY) before using one-time codes.');
        }

        return hash_hmac('sha256', $otp, $key);
    }

    /**
     * Clean up expired OTPs
     *
     * @return int Number of deleted records
     */
    public function cleanup(): int
    {
        return Otp::where('expires_at', '<', now())
            ->orWhere('verified', true)
            ->delete();
    }
}

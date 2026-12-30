<?php

namespace Itsmurumba\Otp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Otp extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'identifier',
        'code',
        'channel',
        'verified',
        'expires_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'verified' => 'boolean',
        'expires_at' => 'datetime',
    ];

    /**
     * Scope a query to only include valid OTPs.
     */
    public function scopeValid(Builder $query): void
    {
        $query->where('expires_at', '>', now())
            ->where('verified', false);
    }

    /**
     * Scope a query to only include OTPs for a specific identifier.
     */
    public function scopeForIdentifier(Builder $query, string $identifier): void
    {
        $query->where('identifier', $identifier);
    }

    /**
     * Mark the OTP as verified. Returns false when it already was, so one code can't be used twice at once.
     */
    public function markAsVerified(): bool
    {
        $marked = static::whereKey($this->getKey())->where('verified', false)->update(['verified' => true]);
        $this->forceFill(['verified' => true])->syncOriginalAttribute('verified');

        return $marked === 1;
    }

    /**
     * Check if the OTP is expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Check if the OTP is valid.
     */
    public function isValid(): bool
    {
        return !$this->isExpired() && !$this->verified;
    }
}

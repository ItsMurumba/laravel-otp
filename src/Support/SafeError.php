<?php

namespace Itsmurumba\Otp\Support;

final class SafeError
{
    /**
     * Names an error without its message, which can hold the address and so a token or webhook.
     */
    public static function describe(\Throwable $e): string
    {
        preg_match('/^cURL error \d+/', $e->getMessage(), $curl);

        return implode(', ', [$e::class, ...$curl]);
    }
}

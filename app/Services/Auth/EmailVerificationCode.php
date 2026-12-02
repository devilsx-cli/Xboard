<?php

namespace App\Services\Auth;

use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

class EmailVerificationCode
{
    public static function consume(string $email, string $code): bool
    {
        $key = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        return (bool) Cache::lock($key . ':consume', 10)->get(function () use ($key, $code) {
            $stored = Cache::get($key);
            if ($stored === null || !hash_equals((string) $stored, $code)) {
                return false;
            }
            return Cache::forget($key);
        });
    }
}

<?php

namespace App\Support;

/**
 * Deterministic keyed hash (HMAC-SHA256) so encrypted identifiers can still be matched exactly
 * (duplicate detection, lookup by phone / national id) without storing them in clear text.
 * Rotating APP_KEY requires re-indexing; see SECURITY_AND_PRIVACY.md.
 */
final class BlindIndex
{
    public static function make(string $value): string
    {
        return hash_hmac('sha256', self::normalize($value), (string) config('app.key'));
    }

    public static function phone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone);
        // Nigerian numbers: +234 803 123 4567 and 0803 123 4567 are the same line.
        if (str_starts_with($digits, '234') && strlen($digits) >= 13) {
            $digits = '0'.substr($digits, 3);
        }

        return self::make($digits);
    }

    private static function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', '', $value)));
    }
}

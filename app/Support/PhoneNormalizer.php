<?php

namespace App\Support;

/**
 * Canonicalizes Nepali mobile numbers to a single comparable form so the
 * accounting and marketing systems dedupe the same person regardless of how
 * the number was typed: "+977 980-1234567", "9801234567", "0980-1234567" all
 * collapse to "9801234567".
 *
 * Rule: strip everything but digits, drop a leading 977 country code and any
 * leading zeros, keep the last 10 digits, and require a valid 10-digit mobile
 * (starts with 9). Returns null when the input can't be a real mobile — the
 * caller treats null as "no usable match key" and skips it.
 */
class PhoneNormalizer
{
    public static function canonical(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);

        if ($digits === '') {
            return null;
        }

        // Drop the 977 country code if present on an over-length number.
        if (strlen($digits) > 10 && str_starts_with($digits, '977')) {
            $digits = substr($digits, 3);
        }

        $digits = ltrim($digits, '0');

        if (strlen($digits) >= 10) {
            $digits = substr($digits, -10);
        }

        return (strlen($digits) === 10 && $digits[0] === '9') ? $digits : null;
    }
}

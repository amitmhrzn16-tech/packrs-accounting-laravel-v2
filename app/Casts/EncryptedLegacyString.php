<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Like the built-in `encrypted` cast, but tolerant of values written before the
 * column was encrypted.
 *
 * The plain `encrypted` cast throws a DecryptException on any legacy plaintext
 * row, which would take out the whole page if the code ever reached production
 * ahead of the backfill migration. Reading falls back to the raw value; writing
 * always encrypts, so a row heals itself the next time it's saved.
 */
class EncryptedLegacyString implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return (string) $value; // pre-encryption row
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return [$key => null];
        }

        return [$key => Crypt::encryptString((string) $value)];
    }
}

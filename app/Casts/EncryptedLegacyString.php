<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Like the built-in `encrypted` cast, but tolerant of values written before the
 * column was encrypted.
 *
 * The plain `encrypted` cast throws a DecryptException on any legacy plaintext
 * row, which would take out the whole page if the code ever reached production
 * ahead of the backfill migration. Reading falls back to the raw value; writing
 * always encrypts, so a row heals itself the next time it's saved.
 *
 * That tolerance was doing more than it was asked to. "Decrypt failed" was
 * treated as "this must be legacy plaintext" whatever the value looked like, so
 * a payload that was encrypted and can no longer be read — APP_KEY rotated, or
 * the column too narrow for the ciphertext — was handed back as though the
 * ciphertext itself were the secret. Downstream that is indistinguishable from
 * a wrong password: the DMS scraper posts it at a login form and reports the
 * panel's "Incorrect e-mail, mobile number, or password", which sends somebody
 * to re-type a password that was never the problem.
 *
 * So the two cases are now told apart by shape. A Laravel payload is base64 of
 * a JSON object carrying iv/value/mac; legacy plaintext is not, and still comes
 * back untouched. Something that is unmistakably a payload and will not open is
 * a fault worth naming.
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
        } catch (\Throwable $e) {
            if (self::looksEncrypted((string) $value)) {
                throw new RuntimeException(sprintf(
                    '%s->%s is encrypted but cannot be decrypted: %s. The value was written with a '
                        .'different APP_KEY, or was truncated by the column it is stored in. Re-enter '
                        .'the credential to replace it — reading it as-is would hand the ciphertext '
                        .'onward as though it were the secret.',
                    class_basename($model),
                    $key,
                    $e->getMessage(),
                ), 0, $e);
            }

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

    /**
     * Whether this is unmistakably a Laravel encrypted payload.
     *
     * Shape only, deliberately: whether it decrypts is the question being
     * answered, so it cannot also be the test.
     *
     * The decode is tolerant rather than strict, and the parse is allowed to
     * fail. A ciphertext cut short by a narrow column is neither valid base64
     * nor valid JSON any more — and it is the single case this check exists
     * for, so a test that only recognised intact payloads would have missed it
     * exactly where it mattered. What survives a truncation is still the
     * wrapper's opening, which no plausible legacy password resembles.
     */
    private static function looksEncrypted(string $value): bool
    {
        $decoded = base64_decode($value, false);

        if ($decoded === false || ! str_starts_with($decoded, '{')) {
            return false;
        }

        $payload = json_decode($decoded, true);

        if (is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac'])) {
            return true;
        }

        return str_contains($decoded, '"iv":"') && str_contains($decoded, '"value":"');
    }
}

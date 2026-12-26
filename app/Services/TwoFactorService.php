<?php

namespace App\Services;

use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

/**
 * The second step of signing in: a six-digit code from an authenticator app,
 * or one of ten backup codes when the phone is not at hand.
 *
 * The codes are worked out on the phone and here from one shared key and the
 * clock (RFC 6238). Nothing is asked of Google, so there is no account to
 * connect and nothing to pay.
 */
class TwoFactorService
{
    public const RECOVERY_CODES = 10;

    /** A code is good for its own half minute and the one either side of it. */
    private const WINDOW = 1;

    /** No 0/o, 1/l/i: these are read off paper and typed on a phone. */
    private const RECOVERY_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    private const SESSION_KEY = 'auth.two_factor_verified';

    private const TOKEN_ABILITY = 'two-factor:';

    public function __construct(private readonly Google2FA $google2fa) {}

    /**
     * A fresh key, kept on the user but not yet asked for at sign-in. It only
     * counts once a code made from it has been typed back.
     *
     * @return array{secret: string, otpauth_url: string, qr_code_svg: string}
     */
    public function begin(User $user): array
    {
        $secret = $this->google2fa->generateSecretKey(32);

        $user->totp_secret = $secret;
        $user->save();

        $url = $this->google2fa->getQRCodeUrl(
            (string) config('app.name', 'Packrs Accounting'),
            $user->email,
            $secret,
        );

        return [
            'secret' => $secret,
            'otpauth_url' => $url,
            'qr_code_svg' => (new Writer(
                new ImageRenderer(new RendererStyle(300), new SvgImageBackEnd)
            ))->writeString($url),
        ];
    }

    /** Whether the code matches, without using it up. For setting up, where a sign-in may follow at once. */
    public function matches(User $user, string $code): bool
    {
        return $this->stepOf($user, $code) !== null;
    }

    /**
     * Whether the code matches, once. A code read over somebody's shoulder is
     * still inside its minute and a half, so the second person to type it is
     * refused (RFC 6238, 5.2). `add` is atomic, so two at once cannot both win.
     */
    public function useCode(User $user, string $code): bool
    {
        $step = $this->stepOf($user, $code);

        return $step !== null
            && Cache::add("two-factor:used:{$user->id}:{$step}", true, now()->addMinutes(5));
    }

    /** Turn it on, and hand back the only readable copy of the backup codes. */
    public function turnOn(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $user->totp_enabled_at = now();
            $user->save();

            return $this->newRecoveryCodes($user);
        });
    }

    public function turnOff(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->totp_secret = null;
            $user->totp_enabled_at = null;
            $user->save();
            $user->twoFactorRecoveryCodes()->delete();
        });
    }

    /**
     * For somebody who lost their phone and their backup codes. Whoever holds
     * that phone may still be signed in on it, so every device is signed out.
     */
    public function resetFor(User $user): void
    {
        $this->turnOff($user);
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    /** @return list<string> */
    public function newRecoveryCodes(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $user->twoFactorRecoveryCodes()->delete();

            $codes = [];
            for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
                $codes[] = $code = $this->randomRecoveryCode();
                $user->twoFactorRecoveryCodes()->create([
                    'code_hash' => Hash::make($this->plain($code)),
                ]);
            }

            return $codes;
        });
    }

    /** Spend a backup code. Each works once, even when it is sent twice at the same moment. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $plain = $this->plain($code);
        if ($plain === '') {
            return false;
        }

        foreach ($user->twoFactorRecoveryCodes()->whereNull('used_at')->get() as $candidate) {
            if (Hash::check($plain, $candidate->code_hash)) {
                return TwoFactorRecoveryCode::whereKey($candidate->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]) === 1;
            }
        }

        return false;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return $user->twoFactorRecoveryCodes()->whereNull('used_at')->count();
    }

    // ── Which sign-ins have done the second step ────────────────────────────
    //
    // The browser remembers it in its session. The phone app has no session, so
    // its token carries it. Both hold the moment two-factor was turned on, not
    // a plain yes: turn it off and on again and every older sign-in has to give
    // a code from the new key.

    public function isVerified(Request $request, User $user): bool
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            return in_array($this->ability($user), $token->abilities ?? [], true);
        }

        return $request->hasSession()
            && $request->session()->get(self::SESSION_KEY) === $this->stamp($user);
    }

    public function markVerified(Request $request, User $user): void
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->forceFill(['abilities' => $this->tokenAbilities($user)])->save();

            return;
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $this->stamp($user));
        }
    }

    /** @return list<string> what a token given out after a full sign-in may do */
    public function tokenAbilities(User $user): array
    {
        return $user->hasTwoFactorEnabled() ? ['*', $this->ability($user)] : ['*'];
    }

    private function ability(User $user): string
    {
        return self::TOKEN_ABILITY.$this->stamp($user);
    }

    private function stamp(User $user): string
    {
        return (string) $user->totp_enabled_at?->getTimestamp();
    }

    /** The half-minute step the code belongs to, or null when it is not one of ours. */
    private function stepOf(User $user, string $code): ?int
    {
        if (! $user->totp_secret || ! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        // Given an older step, the library answers with the step that matched
        // instead of a bare true.
        $step = $this->google2fa->verifyKeyNewer($user->totp_secret, $code, 0, self::WINDOW, $this->now());

        return $step === false ? null : (int) $step;
    }

    /** Laravel's clock, so a test can move it. */
    private function now(): int
    {
        return intdiv(now()->getTimestamp(), $this->google2fa->getKeyRegeneration());
    }

    private function randomRecoveryCode(): string
    {
        $last = strlen(self::RECOVERY_ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::RECOVERY_ALPHABET[random_int(0, $last)];
        }

        return substr($code, 0, 5).'-'.substr($code, 5);
    }

    /** The code as hashed: however it was typed, spaces, dashes and capitals aside. */
    private function plain(string $code): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }
}

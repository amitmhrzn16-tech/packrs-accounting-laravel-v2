<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TwoFactorRecoveryCode;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    public function enable(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['error' => 'Two-factor already enabled. Disable first to regenerate.'], 409);
        }

        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();

        $user->totp_secret = $secret;
        $user->save();

        $issuer = rawurlencode((string) config('app.name', 'Packrs Accounting'));
        $label = rawurlencode("{$issuer}:{$user->email}");
        $otpauth = "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";

        $renderer = new ImageRenderer(new RendererStyle(300), new SvgImageBackEnd);
        $qrCodeSvg = (new Writer($renderer))->writeString($otpauth);

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => $otpauth,
            'qr_code_svg' => $qrCodeSvg,
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();

        if (! $user->totp_secret) {
            return response()->json(['error' => 'Call /2fa/enable first.'], 400);
        }

        $google2fa = new Google2FA;
        if (! $google2fa->verifyKey($user->totp_secret, $data['code'], 1)) {
            return response()->json(['error' => 'Invalid code.'], 422);
        }

        $recoveryCodes = $this->generateRecoveryCodes($user);

        $user->totp_enabled_at = now();
        $user->save();

        $request->session()->put('auth.two_factor_verified', true);

        return response()->json([
            'enabled' => true,
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($data['password'], $user->password_hash)) {
            return response()->json(['error' => 'Password incorrect.'], 403);
        }

        DB::transaction(function () use ($user) {
            $user->totp_secret = null;
            $user->totp_enabled_at = null;
            $user->save();
            TwoFactorRecoveryCode::where('user_id', $user->id)->delete();
        });

        return response()->json(['disabled' => true]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['error' => 'Two-factor not enabled.'], 400);
        }

        return response()->json([
            'recovery_codes' => $this->generateRecoveryCodes($user),
        ]);
    }

    private function generateRecoveryCodes($user): array
    {
        $codes = [];

        DB::transaction(function () use ($user, &$codes) {
            TwoFactorRecoveryCode::where('user_id', $user->id)->delete();

            for ($i = 0; $i < 10; $i++) {
                $plain = Str::random(10);
                $codes[] = $plain;
                TwoFactorRecoveryCode::create([
                    'user_id' => $user->id,
                    'code_hash' => Hash::make($plain),
                ]);
            }
        });

        return $codes;
    }
}

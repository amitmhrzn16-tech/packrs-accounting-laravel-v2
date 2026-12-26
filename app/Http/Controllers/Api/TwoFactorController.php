<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'enabled' => $user->hasTwoFactorEnabled(),
            'enabled_at' => $user->totp_enabled_at?->toIso8601String(),
            'recovery_codes_left' => $this->twoFactor->recoveryCodesLeft($user),
        ]);
    }

    public function enable(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['error' => 'Two-factor already enabled. Disable first to regenerate.'], 409);
        }

        return response()->json($this->twoFactor->begin($user));
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();

        // Already on: a code must not be a way to swap the backup codes, which
        // asks for the password.
        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['error' => 'Two-factor already enabled.'], 409);
        }

        if (! $user->totp_secret) {
            return response()->json(['error' => 'Call /2fa/enable first.'], 400);
        }

        if (! $this->twoFactor->matches($user, $data['code'])) {
            return response()->json(['error' => 'Invalid code.'], 422);
        }

        $recoveryCodes = $this->twoFactor->turnOn($user);
        $this->twoFactor->markVerified($request, $user);

        return response()->json([
            'enabled' => true,
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        if ($refusal = $this->refuseWithoutPassword($request)) {
            return $refusal;
        }

        $this->twoFactor->turnOff($request->user());

        return response()->json(['disabled' => true]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['error' => 'Two-factor not enabled.'], 400);
        }

        // The codes are a way in, so an unattended screen must not hand them out.
        if ($refusal = $this->refuseWithoutPassword($request)) {
            return $refusal;
        }

        return response()->json([
            'recovery_codes' => $this->twoFactor->newRecoveryCodes($user),
        ]);
    }

    /**
     * Turn it off for somebody who lost their phone and their backup codes.
     * Super admins only, like the password reset on the same screen.
     */
    public function reset(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only super admins can reset two-factor'], 403);
        }

        if ($request->user()->id === $id) {
            return response()->json(['message' => 'Turn off your own from your Account page'], 400);
        }

        $this->twoFactor->resetFor(User::findOrFail($id));

        return response()->json(['message' => 'Two-factor turned off']);
    }

    private function refuseWithoutPassword(Request $request): ?JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
        ]);

        return Hash::check($data['password'], $request->user()->password_hash)
            ? null
            : response()->json(['error' => 'Password incorrect.'], 403);
    }
}

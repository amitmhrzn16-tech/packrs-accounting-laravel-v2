<?php

namespace App\Http\Middleware;

use App\Models\BiometricDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the office punch collector by its device token and binds the
 * device (and its company) to the request. The token is per device and can be
 * revoked from HR > Fingerprint Punches.
 */
class BiometricDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) ($request->bearerToken() ?? '');
        $device = $token === '' ? null : BiometricDevice::where('token_hash', BiometricDevice::hashToken($token))
            ->whereNull('revoked_at')
            ->first();

        if (! $device) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->attributes->set('biometricDevice', $device);

        return $next($request);
    }
}

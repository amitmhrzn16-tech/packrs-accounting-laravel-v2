<?php

namespace App\Http\Middleware;

use App\Models\VendorKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A vendor's key. It sets no user, because there is none: everything that asks
 * who is signed in, and so every screen and module, stays shut to it.
 */
class AuthenticateVendorKey
{
    public function handle(Request $request, Closure $next): Response
    {
        // Never from the address: that is kept in every log on the way here.
        $token = trim((string) ($request->bearerToken() ?: $request->header('X-Api-Key')));
        $key = $token === '' ? null : VendorKey::with(['vendor', 'company'])->where('token_hash', VendorKey::hash($token))->first();

        // One answer for a wrong key, a paused one and one that was ended.
        abort_if($key === null || $key->state() !== 'on' || $key->company === null || ! $key->vendor?->is_active
            || $key->vendor->company_id !== $key->company_id, 401, 'This key is not valid, or has been switched off.');

        $request->attributes->set('vendor_key', $key);
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}

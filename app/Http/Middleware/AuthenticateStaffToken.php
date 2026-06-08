<?php

namespace App\Http\Middleware;

use App\Models\Staff;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets native (APK) riders authenticate the staff-guard routes with a Sanctum
 * Bearer token instead of the SPA session cookie. Web riders are unaffected —
 * they carry no Bearer token and fall through to the cookie session.
 *
 * Runs BEFORE `auth:staff`: when a valid Staff token is present we set it as
 * the staff guard's user for this request, so every downstream controller that
 * calls Auth::guard('staff')->user() keeps working unchanged. Tokens belonging
 * to a non-Staff model (e.g. an admin User) are ignored here, so they can never
 * reach rider routes.
 */
class AuthenticateStaffToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer && ! Auth::guard('staff')->check()) {
            $token = PersonalAccessToken::findToken($bearer);

            $expired = $token?->expires_at && $token->expires_at->isPast();

            if ($token && ! $expired && $token->tokenable instanceof Staff) {
                $staff = $token->tokenable;

                if ($staff->can_login && $staff->is_active !== false) {
                    $token->forceFill(['last_used_at' => now()])->save();
                    Auth::guard('staff')->setUser($staff);
                    $request->setUserResolver(fn () => $staff);
                }
            }
        }

        return $next($request);
    }
}

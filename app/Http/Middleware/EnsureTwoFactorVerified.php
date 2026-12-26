<?php

namespace App\Http\Middleware;

use App\Services\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops a sign-in that has given a password but not the second step: a browser
 * or phone that was already signed in when its owner turned two-factor on.
 *
 * `two_factor_required` tells the app which 423 this is (attendance has its
 * own), so it can ask them to sign in again.
 */
class EnsureTwoFactorVerified
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->hasTwoFactorEnabled() && ! $this->twoFactor->isVerified($request, $user)) {
            return response()->json([
                'message' => 'Two-factor authentication required.',
                'two_factor_required' => true,
            ], 423);
        }

        return $next($request);
    }
}

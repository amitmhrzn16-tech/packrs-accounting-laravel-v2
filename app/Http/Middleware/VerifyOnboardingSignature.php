<?php

namespace App\Http\Middleware;

use App\Models\HrOnboardingLink;
use App\Services\Hr\OnboardingSystem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only the connected onboarding system, and only within five minutes of signing. */
class VerifyOnboardingSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $link = HrOnboardingLink::find((string) $request->route('connection'));
        $time = (string) $request->header(OnboardingSystem::TIME_HEADER);
        $given = (string) $request->header(OnboardingSystem::SIGNATURE_HEADER);

        $fresh = ctype_digit($time) && abs(time() - (int) $time) <= OnboardingSystem::WINDOW_SECONDS;

        // One answer for every reason, so nothing can be learned by trying.
        if (! $link || ! $fresh || ! hash_equals(
            OnboardingSystem::signature($link->key, $time, $request->method(), $request->path(), $request->getContent()),
            $given,
        )) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $link->forceFill(['last_seen_at' => now()])->save();
        $request->attributes->set('hr_onboarding_link', $link);

        return $next($request);
    }
}

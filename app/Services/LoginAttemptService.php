<?php

namespace App\Services;

use App\Models\LoginHistory;
use App\Models\User;
use Illuminate\Http\Request;

class LoginAttemptService
{
    public const MAX_FAILURES = 5;

    public const LOCKOUT_MINUTES = 15;

    public function recordSuccess(User $user, Request $request, bool $totpUsed = false, ?string $reason = null): void
    {
        LoginHistory::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'success' => true,
            'reason' => $reason,
            'totp_used' => $totpUsed,
            'created_at' => now(),
        ]);

        $user->forceFill([
            'failed_login_count' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();
    }

    public function recordFailure(?User $user, Request $request, string $reason): void
    {
        LoginHistory::create([
            'user_id' => $user?->id,
            'email' => strtolower((string) $request->input('email')),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'success' => false,
            'reason' => $reason,
            'created_at' => now(),
        ]);

        if ($user) {
            $attempts = ($user->failed_login_count ?? 0) + 1;
            $user->failed_login_count = $attempts;

            if ($attempts >= self::MAX_FAILURES) {
                $user->locked_until = now()->addMinutes(self::LOCKOUT_MINUTES);
            }

            $user->save();
        }
    }
}

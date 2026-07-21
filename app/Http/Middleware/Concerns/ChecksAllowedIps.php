<?php

namespace App\Http\Middleware\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Optional IP allowlisting for token-authenticated integration endpoints.
 * A blank allowlist means "no restriction" so the feature is strictly opt-in
 * and can't accidentally lock out an existing integration.
 */
trait ChecksAllowedIps
{
    protected function enforceIpAllowlist(Request $request, ?string $allowlist, string $label): void
    {
        $allowlist = trim((string) $allowlist);
        if ($allowlist === '') {
            return; // opt-in: unset = allow all
        }

        $allowed = array_filter(array_map('trim', explode(',', $allowlist)));

        if (! in_array($request->ip(), $allowed, true)) {
            Log::warning("{$label} request from disallowed IP", ['ip' => $request->ip()]);
            abort(403, 'Forbidden');
        }
    }
}

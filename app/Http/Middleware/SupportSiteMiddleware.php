<?php

namespace App\Http\Middleware;

use App\Models\McpConnection;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The support system's key. A company admin makes it under Settings, Claude,
 * and can revoke it there. It opens the two readings of SupportSiteController
 * and nothing else, and it ends when the admin who made it is no admin any more.
 */
class SupportSiteMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = trim((string) $request->bearerToken());
        $key = $token === '' ? null : McpConnection::with(['user', 'company'])
            ->where('token_hash', McpConnection::hash($token))
            ->where('scope', McpConnection::SUPPORT_SITE)->where('is_active', true)->first();
        abort_if($key?->user === null || $key->company === null, 401, 'This key is not valid, or has been revoked.');
        abort_unless($key->user->role === 'super_admin' || $key->user->companyRole($key->company_id) === 'company_admin', 403, 'The person who made this key is no admin any more.');

        app()->instance('currentCompany', $key->company);
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}

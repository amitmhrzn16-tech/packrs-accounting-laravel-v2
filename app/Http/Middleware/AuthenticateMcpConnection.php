<?php

namespace App\Http\Middleware;

use App\Models\McpConnection;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve a connector's token into the person and the company it speaks for.
 *
 * Deliberately outside `auth:sanctum`. Claude's servers hold no session and no
 * cookie, and the sanctum group ends in EnsureTwoFactorVerified, which reads
 * `$request->session()` — a store that `statefulApi()` only starts for requests
 * from the SPA's own domains. So a Sanctum personal access token was never the
 * right credential for this, whatever its abilities said.
 *
 * What this does instead is narrower and easier to reason about: look the token
 * up, set the request's user to the person it belongs to, bind their company,
 * and let every tool re-ask the ordinary permission questions about them.
 *
 * Three header spellings, because Claude's connector UI offers them and the
 * person adding one picks: Authorization: Bearer, X-Api-Key, X-Auth-Token. A
 * token in the query string is NOT read — Claude's own docs say not to put one
 * there, and a URL is logged by every proxy between here and them.
 */
class AuthenticateMcpConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->tokenFrom($request);

        if ($token === null) {
            return $this->unauthorized('No connector token. Send it as "Authorization: Bearer ...".');
        }

        $connection = McpConnection::with(['user', 'company'])
            ->where('token_hash', McpConnection::hash($token))
            ->first();

        if (! $connection || ! $connection->is_active || $connection->scope === McpConnection::SUPPORT_SITE) {
            return $this->unauthorized('This connector token is not valid, or has been revoked.');
        }

        if (! $connection->user || ! $connection->company) {
            return $this->unauthorized('The person or company this connector belonged to is gone.');
        }

        // The person, so `$request->user()` answers the same way it does for a
        // browser request and every permission check downstream is about them.
        $request->setUserResolver(fn () => $connection->user);

        // The company, so BelongsToCompany scopes and the module switch apply.
        app()->instance('currentCompany', $connection->company);

        // Spatie scopes roles per team; without this a company_admin's own
        // permissions read as absent and every report would 403.
        setPermissionsTeamId($connection->company_id);

        $request->attributes->set('mcp_connection', $connection);

        $this->touch($connection);

        return $next($request);
    }

    private function tokenFrom(Request $request): ?string
    {
        foreach ([$request->bearerToken(), $request->header('X-Api-Key'), $request->header('X-Auth-Token')] as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Last used, at a minute's resolution.
     *
     * Enough to answer "is this connector still in use?" before revoking one,
     * and a write on every single tool call is not worth that answer.
     */
    private function touch(McpConnection $connection): void
    {
        if ($connection->last_used_at && $connection->last_used_at->diffInSeconds(now()) < 60) {
            return;
        }

        $connection->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    /**
     * 401, and said in JSON-RPC's own words where it can be.
     *
     * The status matters beyond politeness: a client treats 401 as "this
     * credential is wrong", and anything else as "the server is broken", which
     * sends somebody debugging the wrong thing.
     */
    private function unauthorized(string $message): Response
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32001, 'message' => $message],
        ], 401);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the admin/accountant API (the `auth:sanctum` group) so it only ever
 * authenticates a real User. Without this, a rider's Staff Bearer token would
 * be accepted by Sanctum on these routes (Sanctum resolves any token's
 * tokenable regardless of model) and either leak data or 500 in controllers
 * that assume a User. Must run AFTER `auth:sanctum`.
 */
class EnsureSanctumUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof User) {
            abort(401, 'Unauthenticated.');
        }

        return $next($request);
    }
}

<?php

use App\Http\Middleware\EnsureCompanyAccess;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureTwoFactorVerified;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Cloudways / nginx / load balancers, trust X-Forwarded-* so
        // $request->secure() and cookie "secure" flags match HTTPS clients.
        $trustedProxies = env('TRUSTED_PROXIES');
        if ($trustedProxies !== null && $trustedProxies !== '') {
            $middleware->trustProxies(
                at: $trustedProxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))))
            );
        } elseif (env('APP_ENV') === 'production') {
            $middleware->trustProxies(at: '*');
        }

        $middleware->statefulApi();

        $middleware->appendToGroup('api', [
            SecurityHeaders::class,
        ]);

        // Resolve a rider's Bearer token into the staff guard BEFORE the
        // framework's Authenticate middleware runs — otherwise auth:staff
        // (which is higher in the default priority list) 401s first and our
        // resolver never executes.
        // The priority list references the AuthenticatesRequests *contract*
        // (which auth:staff's Authenticate middleware implements), not the
        // concrete class — insert before the contract so we win the ordering.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\AuthenticateStaffToken::class,
        );

        $middleware->alias([
            'auth.staff.token' => \App\Http\Middleware\AuthenticateStaffToken::class,
            'sanctum.user' => \App\Http\Middleware\EnsureSanctumUser::class,
            'company.access' => EnsureCompanyAccess::class,
            'module' => EnsureModuleEnabled::class,
            'feature' => \App\Http\Middleware\EnsureFeatureAccess::class,
            'role.cap' => \App\Http\Middleware\EnsureRoleActionCap::class,
            '2fa' => EnsureTwoFactorVerified::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->booted(function (): void {
        RateLimiter::for('auth', function (Request $request) {
            // Frontend login flow may fire two requests per click (user
            // login then staff login fall-through), so a 5/min cap trips
            // after just 2-3 honest attempts. Per-email cap stays tighter
            // than per-IP so brute force still gets the brakes.
            return [
                Limit::perMinute(20)->by($request->ip()),
                Limit::perMinute(8)->by(strtolower((string) $request->input('email'))),
            ];
        });

        // PIN unlock is an authenticated, per-user gate (no email in the
        // payload), so it must be keyed by the user — NOT the login limiter,
        // whose per-email cap collapses to a single shared ''-bucket here and
        // would throttle the whole app to 8 unlocks/min. Generous enough for
        // honest mistypes; still bounds brute force on the 4-digit PIN.
        RateLimiter::for('pin', fn (Request $request) =>
            Limit::perMinute(10)->by((string) (optional($request->user())->id ?: $request->ip()))
        );

        RateLimiter::for('api-read', fn (Request $request) =>
            Limit::perMinute(300)->by(optional($request->user())->id ?: $request->ip())
        );

        RateLimiter::for('api-write', fn (Request $request) =>
            Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip())
        );

        // Reports are heavier than plain reads, but the master dashboard loads
        // one per company, so 10/min throttled multi-company users. 60/min per
        // user leaves ample headroom while still bounding abuse.
        RateLimiter::for('reports', fn (Request $request) =>
            Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip())
        );
    })
    ->create();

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

        // ApplicationBuilder::withMiddleware() ships a default of
        // redirectGuestsTo(fn () => route('login')), and Authenticate's
        // unauthenticated() resolves it eagerly for any request that isn't
        // asking for JSON. This app is API + SPA and defines no route named
        // `login`, so that default threw RouteNotFoundException from inside
        // the middleware — a 500 where a 401 belonged. Hand it null; the
        // matching shouldRenderJsonWhen() below keeps the handler from
        // reaching for route('login') again on the way out.
        $middleware->redirectGuestsTo(fn () => null);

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
        // Anything under /api fails as JSON regardless of what the caller put
        // in its Accept header.
        //
        // By default the handler branches on $request->expectsJson(), and the
        // web branch for an unauthenticated request is
        // `redirect()->guest($e->redirectTo($request) ?? route('login'))`.
        // This app is API + SPA and has no route named `login`, so a guest
        // hitting a real endpoint without Accept: application/json got a 500
        // "Route [login] not defined" where it should have got a 401. Note
        // redirectGuestsTo() does NOT help: the handler's ?? fallback still
        // reaches for route('login') when the callback returns null.
        //
        // The SPA always asks for JSON, so browsers never saw this — but
        // uptime monitors, crawlers and curl did, and every one of them was
        // logged as a 500.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api', 'api/*') || $request->expectsJson()
        );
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

        // Per user for the same reason: turning two-factor on or off carries no
        // email either. Room for a few mistyped codes or passwords.
        RateLimiter::for('two-factor', fn (Request $request) =>
            Limit::perMinute(15)->by((string) (optional($request->user())->id ?: $request->ip()))
        );

        RateLimiter::for('api-read', fn (Request $request) =>
            Limit::perMinute(300)->by(optional($request->user())->id ?: $request->ip())
        );

        RateLimiter::for('api-write', fn (Request $request) =>
            Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip())
        );

        /*
         | The Claude connector, counted per connector rather than per address.
         |
         | Claude's servers call from a shared pool of addresses, so an
         | IP-keyed limit is every customer of this app sharing one bucket —
         | one busy connector would throttle strangers. The token identifies
         | the connector on its own, before any middleware has run, so the key
         | is its hash; an unauthenticated request has no token and falls back
         | to the address, which is the right bucket for whoever is guessing.
         |
         | 120/min is generous for a person asking questions and far below what
         | a loop would need.
         */
        // Slack: per Slack user when the request says who, else per IP. Slack
        // sends at most what a person types or clicks, so 60 a minute is room
        // for a busy channel and a wall for anything scripted.
        RateLimiter::for('slack', function (Request $request) {
            $who = (string) ($request->input('team_id', '').':'.$request->input('user_id', ''));

            return Limit::perMinute(60)->by($who !== ':' ? 'slack:'.$who : 'slack-ip:'.$request->ip());
        });

        RateLimiter::for('mcp', function (Request $request) {
            $token = $request->bearerToken()
                ?: $request->header('X-Api-Key')
                ?: $request->header('X-Auth-Token');

            return Limit::perMinute(120)->by(
                $token ? 'mcp:'.hash('sha256', $token) : 'mcp-ip:'.$request->ip()
            );
        });

        // Reports are heavier than plain reads, but the master dashboard loads
        // one per company, so 10/min throttled multi-company users. 60/min per
        // user leaves ample headroom while still bounding abuse.
        // The punch collector posts every 30 seconds plus up to 20 clips a
        // round, from the office's one IP.
        RateLimiter::for('biometric', fn (Request $request) =>
            Limit::perMinute(600)->by($request->ip())
        );

        RateLimiter::for('reports', fn (Request $request) =>
            Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip())
        );
    })
    ->create();

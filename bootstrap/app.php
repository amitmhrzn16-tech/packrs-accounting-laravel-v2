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
        $middleware->statefulApi();

        $middleware->appendToGroup('api', [
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'company.access' => EnsureCompanyAccess::class,
            'module' => EnsureModuleEnabled::class,
            'feature' => \App\Http\Middleware\EnsureFeatureAccess::class,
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
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perMinute(5)->by(strtolower((string) $request->input('email'))),
            ];
        });

        RateLimiter::for('api-read', fn (Request $request) =>
            Limit::perMinute(300)->by(optional($request->user())->id ?: $request->ip())
        );

        RateLimiter::for('api-write', fn (Request $request) =>
            Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip())
        );

        RateLimiter::for('reports', fn (Request $request) =>
            Limit::perMinute(10)->by(optional($request->user())->id ?: $request->ip())
        );
    })
    ->create();

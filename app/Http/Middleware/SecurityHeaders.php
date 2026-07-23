<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if (app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');

            // Raw attachment downloads (a PDF/image opened in the browser's
            // built-in viewer) must NOT carry the strict app CSP: that viewer
            // relies on inline styles and data: fonts/images, which
            // default-src 'self' blocks, so the file fails to render.
            if (! $request->routeIs('attachments.download')) {
                $response->headers->set(
                    'Content-Security-Policy',
                    "default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
                );
            }
        }

        return $response;
    }
}

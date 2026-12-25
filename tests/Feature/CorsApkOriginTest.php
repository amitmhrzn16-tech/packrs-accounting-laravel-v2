<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The packaged mobile app (Capacitor) runs from WebView origin
 * https://localhost in token/Bearer mode. If CORS stops allowing that origin,
 * APK login fails with a "network error". Regression guard — see
 * docs/mobile-apk.md.
 */
class CorsApkOriginTest extends TestCase
{
    public function test_apk_localhost_origin_matches_an_allowed_pattern(): void
    {
        $patterns = config('cors.allowed_origins_patterns');

        $allowed = collect($patterns)
            ->contains(fn ($p) => @preg_match($p, 'https://localhost') === 1);

        $this->assertTrue(
            $allowed,
            'APK WebView origin https://localhost must be an allowed CORS origin.',
        );
    }

    public function test_preflight_returns_cors_header_for_apk_origin(): void
    {
        $res = $this->call('OPTIONS', '/api/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://localhost',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $this->assertSame(
            'https://localhost',
            $res->headers->get('Access-Control-Allow-Origin'),
            'Preflight from the APK origin must be permitted by CORS.',
        );
    }

    /** The iPhone app's pages come from capacitor://localhost. */
    public function test_preflight_returns_cors_header_for_the_iphone_app(): void
    {
        $res = $this->call('OPTIONS', '/api/auth/staff/login', [], [], [], [
            'HTTP_ORIGIN' => 'capacitor://localhost',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $this->assertSame('capacitor://localhost', $res->headers->get('Access-Control-Allow-Origin'));
    }
}

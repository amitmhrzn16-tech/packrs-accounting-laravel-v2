<?php

namespace App\Http\Controllers;

use App\Services\SsoService;
use Illuminate\Http\Request;

class SsoController extends Controller
{
    public function __construct(
        protected SsoService $ssoService,
    ) {}

    /**
     * Start “Login via DMS” from the SPA login page.
     *
     * Route: GET /sso/login-with-dms
     *
     * 1. Require SSO_DMS_BASE_URL (otherwise bounce to /login?sso=denied).
     * 2. Ask DMS POST /api/sso/login-intent (shared redirect token, server-side).
     * 3. Redirect the browser to the DMS login_url from that response.
     *
     * Mint/network failures also return to /login?sso=denied.
     */
    public function loginWithDms(Request $request)
    {
        if (app()->environment('production') && ! $request->secure()) {
            return redirect()->secure($request->getRequestUri());
        }

        if (! $this->ssoService->isDmsConfigured()) {
            return redirect('/login?sso=denied');
        }

        try {
            $minted = $this->ssoService->mintLoginIntent();

            return redirect()->away($minted['login_url']);
        } catch (\Throwable) {
            return redirect('/login?sso=denied');
        }
    }

    /**
     * Finish SSO after DMS has issued a user JWT.
     *
     * Route: GET /sso/login?token=JWT
     *
     * Completes entirely here for the web SPA:
     * 1. Clear any existing local session/tokens.
     * 2. Validate the token with DMS and sync the user.
     * 3. Sign the user into the web guard (session cookie).
     * 4. Redirect to the SPA post-login path; AuthContext uses /api/auth/me.
     *
     * Mobile-compatible later: add a separate completion path (Bearer token /
     * deep-link redirect) without changing validate + provision. Do not bring
     * back a SPA handoff endpoint for web.
     *
     * The JWT is never decoded here — only validated via DMS.
     */
    public function login(Request $request)
    {
        if (app()->environment('production') && ! $request->secure()) {
            return redirect()->secure($request->getRequestUri());
        }

        $this->ssoService->logoutCurrentUser($request);

        try {
            $token = $request->query('token');
            if (! is_string($token) || $token === '') {
                throw new \RuntimeException('Missing SSO token.');
            }

            $this->ssoService->completeBrowserLogin($request, $token);

            $path = $this->ssoService->postLoginPath();
            $separator = str_contains($path, '?') ? '&' : '?';

            return redirect($path.$separator.'sso=ok');
        } catch (\Throwable) {
            return redirect('/login?sso=failed');
        }
    }

    /**
     * Public SSO UI config for the SPA (safe to expose — no shared token).
     *
     * Route: GET /sso/config
     *
     * Used by Vite :5173 (no Blade inject) so Laravel's SSO_* .env values
     * drive the login button without duplicating them as VITE_* vars.
     */
    public function config()
    {
        $base = trim((string) config('sso.dms_base_url'));

        return response()->json([
            'dms_base_url' => $base,
            'login_label' => (string) config('sso.dms_login_label', 'Login via DMS'),
            'enabled' => $this->ssoService->isDmsConfigured(),
        ]);
    }
}

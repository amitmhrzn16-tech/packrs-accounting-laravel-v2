<?php

namespace App\Services;

use App\Models\User;
use App\Services\Sso\DmsClient;
use App\Services\Sso\DmsUrlResolver;
use App\Services\Sso\LoginIntentClient;
use App\Services\Sso\UserProvisioner;
use App\Services\Sso\VendorCompanyProvisioner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Orchestrates SSO login: validate token with DMS, then sync the local user.
 *
 * Web completion uses a cookie session and redirects to the SPA; the SPA
 * rehydrates via GET /api/auth/me. No handoff endpoint.
 *
 * Mobile (Capacitor) will need a separate completion branch later — e.g. mint
 * a Sanctum PAT and redirect to a deep link — without changing validate/provision.
 */
class SsoService
{
    public function __construct(
        protected DmsClient $dmsClient,
        protected UserProvisioner $userProvisioner,
        protected VendorCompanyProvisioner $vendorCompanyProvisioner,
        protected LoginIntentClient $loginIntentClient,
        protected DmsUrlResolver $dmsUrlResolver,
        protected LoginAttemptService $loginAttempts,
    ) {}

    public function isDmsConfigured(): bool
    {
        return $this->dmsUrlResolver->isConfigured();
    }

    /**
     * @return array{intent: string, login_url: string, expires_at: int|null}
     */
    public function mintLoginIntent(): array
    {
        return $this->loginIntentClient->mint();
    }

    public function syncUserFromToken(string $token): User
    {
        $profile = $this->dmsClient->validateToken($token);
        $user = $this->userProvisioner->syncFromProfile($profile);

        if (! empty($profile['is_vendor']) && is_array($profile['vendor'] ?? null)) {
            $this->vendorCompanyProvisioner->ensureCompanyAdmin($user, $profile['vendor']);
        }

        return $user->fresh();
    }

    /**
     * Validate the DMS JWT and sign the user into the web session.
     *
     * Caller redirects to the SPA; AuthContext loads the user from /api/auth/me.
     */
    public function completeBrowserLogin(Request $request, string $token): User
    {
        $user = $this->syncUserFromToken($token);
        $this->authenticate($user, $request);
        $this->loginAttempts->recordSuccess($user, $request);

        return $user;
    }

    public function authenticate(User $user, Request $request): void
    {
        Auth::guard('web')->login($user, remember: false);
        $request->session()->regenerate();
    }

    public function postLoginPath(): string
    {
        $path = trim((string) config('sso.post_login_path', '/dashboard'));

        return $path !== '' ? $path : '/dashboard';
    }

    public function logoutCurrentUser(Request $request): void
    {
        // Same shape as AuthController::logout — revoke only this request's
        // Bearer token (if any). Cookie clients have a TransientToken with no
        // DB row. Never wipe all personal access tokens (that would kick every device).
        $user = Auth::guard('web')->user() ?? $request->user();
        if ($user) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}

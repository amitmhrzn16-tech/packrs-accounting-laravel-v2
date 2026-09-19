<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\CredentialRevoker;
use App\Services\LoginAttemptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    public function __construct(
        private readonly LoginAttemptService $attempts,
        private readonly CredentialRevoker $revoker,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::where('email', $data['email'])->first();

        if ($user?->isLocked()) {
            $this->attempts->recordFailure($user, $request, 'account_locked');
            throw ValidationException::withMessages([
                'email' => ['Account is temporarily locked. Try again in a few minutes.'],
            ]);
        }

        if (! $user || ! Hash::check($data['password'], $user->password_hash)) {
            $this->attempts->recordFailure($user, $request, 'bad_credentials');
            throw ValidationException::withMessages([
                'email' => ['Invalid email or password.'],
            ]);
        }

        $totpUsed = false;

        if ($user->hasTwoFactorEnabled()) {
            $code = (string) ($data['totp_code'] ?? '');
            if ($code === '') {
                return response()->json(['two_factor_required' => true], 202);
            }

            $google2fa = new Google2FA;
            $valid = $google2fa->verifyKey($user->totp_secret, $code, 1);

            if (! $valid) {
                $this->attempts->recordFailure($user, $request, 'bad_totp');
                throw ValidationException::withMessages([
                    'totp_code' => ['Invalid authentication code.'],
                ]);
            }

            $totpUsed = true;
        }

        Auth::guard('web')->login($user, remember: false);

        if ($request->hasSession()) {
            $request->session()->regenerate();
            if ($totpUsed) {
                $request->session()->put('auth.two_factor_verified', true);
            }
        }

        $this->attempts->recordSuccess($user, $request, $totpUsed);

        $payload = $this->presentUser($user);

        // Mobile/native clients send a `device_name` and authenticate with a
        // Bearer token instead of the session cookie (cross-origin WebView
        // can't rely on the SPA cookie flow). Web clients omit it and keep
        // the cookie session created above — no token is minted for them.
        if (filled($request->input('device_name'))) {
            $deviceName = (string) $request->input('device_name');
            $payload['token'] = $user->createToken($deviceName)->plainTextToken;
        }

        return response()->json($payload);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Public self-registration is closed by default: only the very first
        // user (initial super_admin bootstrap) may register anonymously. Any
        // further accounts are created by an admin via POST /users, unless
        // REGISTRATION_ENABLED is explicitly turned on.
        if (User::withoutTrashed()->count() > 0 && ! config('auth.registration_enabled', false)) {
            return response()->json([
                'message' => 'Public registration is disabled. Contact an administrator.',
            ], 403);
        }

        $user = DB::transaction(function () use ($data) {
            $isFirstUser = User::withoutTrashed()->count() === 0;

            return User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password_hash' => Hash::make($data['password']),
                'role' => $isFirstUser ? 'super_admin' : 'viewer',
                'password_changed_at' => now(),
            ]);
        });

        Auth::guard('web')->login($user, remember: false);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $this->attempts->recordSuccess($user, $request);

        return response()->json($this->presentUser($user), 201);
    }

    public function logout(Request $request): JsonResponse
    {
        // Token clients: revoke the Bearer token they authenticated with so it
        // can't be replayed. (Cookie clients carry a TransientToken, which has
        // no DB row to delete.)
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->presentUser($request->user()));
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $user = User::where('email', $email)->first();

        if ($user) {
            $token = Str::random(64);
            PasswordResetToken::create([
                'user_id' => $user->id,
                'token' => hash('sha256', $token),
                'expires_at' => now()->addHour(),
            ]);

            $resetUrl = rtrim(config('app.frontend_url', ''), '/').'/reset-password?token='.$token;
            Mail::raw("Reset your password: {$resetUrl}", function ($message) use ($user) {
                $message->to($user->email)->subject('Password Reset - Packrs Accounting');
            });
        }

        return response()->json(['message' => 'If the email exists, a reset link has been sent.']);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $hashed = hash('sha256', $data['token']);

        $resetToken = PasswordResetToken::where('token', $hashed)
            ->where('used', false)
            ->where('expires_at', '>', now())
            ->first();

        if (! $resetToken) {
            return response()->json(['error' => 'Invalid or expired token'], 400);
        }

        $user = User::findOrFail($resetToken->user_id);
        $user->password_hash = Hash::make($data['password']);
        $user->password_changed_at = now();
        $user->failed_login_count = 0;
        $user->locked_until = null;
        $user->save();

        $resetToken->used = true;
        $resetToken->save();

        // A reset is the recovery path for an account somebody else may be
        // holding. Leaving their session or mobile token alive would hand the
        // account straight back to them, so everything signed in as this user
        // is cut off — including any other reset link still outstanding.
        PasswordResetToken::where('user_id', $user->id)
            ->where('used', false)
            ->update(['used' => true]);

        $this->revoker->revokeAll($user);

        return response()->json(['message' => 'Password reset successfully']);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password_hash)) {
            return response()->json(['error' => 'Current password is incorrect'], 403);
        }

        $user->password_hash = Hash::make($data['new_password']);
        $user->password_changed_at = now();
        $user->must_change_password = false;
        $user->save();

        // Everywhere else that was signed in on the old password goes with it;
        // the tab doing the changing stays put.
        $current = $user->currentAccessToken();

        $this->revoker->revokeAll(
            $user,
            $request->hasSession() ? $request->session()->getId() : null,
            $current instanceof PersonalAccessToken ? $current->getKey() : null,
        );

        return response()->json(['message' => 'Password changed successfully']);
    }

    private function presentUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }
}

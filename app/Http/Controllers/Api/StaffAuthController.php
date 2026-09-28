<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class StaffAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($data['email']));
        $staff = Staff::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $staff || ! $staff->can_login || ! $staff->password || ! Hash::check($data['password'], $staff->password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email or password.'],
            ]);
        }

        if ($staff->is_active === false) {
            throw ValidationException::withMessages([
                'email' => ['This account is inactive.'],
            ]);
        }

        // Regenerating before login causes Sanctum's stateful flow to
        // reset the session before the staff guard writes its login key,
        // so the auth marker never makes it onto the new session and
        // subsequent requests come back as 401.
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        Auth::guard('staff')->login($staff, remember: false);

        $staff->forceFill(['last_login_at' => now()])->save();

        $payload = $this->present($staff);

        // Native riders send a `device_name` and authenticate with a Bearer
        // token (see AuthenticateStaffToken). Web riders omit it and keep the
        // staff session cookie created above.
        if (filled($request->input('device_name'))) {
            $payload['token'] = $staff->createToken((string) $request->input('device_name'))->plainTextToken;
        }

        return response()->json($payload);
    }

    public function me(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json($this->present($staff));
    }

    public function logout(Request $request): JsonResponse
    {
        // Token riders: revoke the Bearer token they presented so it can't be
        // replayed (the staff guard set its user via setUser, so there's no
        // currentAccessToken() — resolve it from the header instead).
        if ($bearer = $request->bearerToken()) {
            $token = PersonalAccessToken::findToken($bearer);
            if ($token && $token->tokenable instanceof Staff) {
                $token->delete();
            }
        }

        Auth::guard('staff')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        if (! Hash::check($data['current_password'], $staff->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Current password is incorrect.'],
            ]);
        }

        $staff->forceFill(['password' => $data['new_password']])->save();

        return response()->json(['ok' => true]);
    }

    private function present(Staff $staff): array
    {
        return [
            'id' => $staff->id,
            'name' => $staff->name,
            'email' => $staff->email,
            'phone' => $staff->phone,
            'position' => $staff->position,
            'company_id' => $staff->company_id,
            // Printed at the head of a rider's expense voucher, which is the
            // only thing in their portal that leaves the screen on paper.
            'company_name' => optional($staff->company)->name,
            'role' => 'rider',
            'is_staff_account' => true,
            'last_login_at' => $staff->last_login_at,
        ];
    }
}

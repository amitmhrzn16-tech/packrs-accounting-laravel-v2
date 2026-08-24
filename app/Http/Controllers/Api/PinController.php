<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PinController extends Controller
{
    public function status(Request $request)
    {
        $pin = UserPin::where('user_id', $request->user()->id)->first();

        return response()->json([
            'hasPin' => $pin && $pin->is_set,
        ]);
    }

    public function set(Request $request)
    {
        $request->validate([
            'pin' => 'required|string|size:4|regex:/^\d{4}$/',
            'current_pin' => 'nullable|string',
        ]);

        $user = $request->user();
        $existing = UserPin::where('user_id', $user->id)->first();

        // If PIN exists, require current PIN to change
        if ($existing && $existing->is_set) {
            if (! $request->current_pin) {
                return response()->json(['error' => 'Current PIN is required to change PIN'], 400);
            }
            if (! Hash::check($request->current_pin, $existing->pin_hash)) {
                return response()->json(['error' => 'Current PIN is incorrect'], 403);
            }
        }

        $pinHash = Hash::make($request->pin);

        if ($existing) {
            $existing->update(['pin_hash' => $pinHash, 'is_set' => true]);
        } else {
            UserPin::create([
                'user_id' => $user->id,
                'pin_hash' => $pinHash,
                'is_set' => true,
            ]);
        }

        return response()->json(['message' => 'PIN set successfully']);
    }

    public function verify(Request $request)
    {
        $request->validate(['pin' => 'required|string|size:4']);

        $userPin = UserPin::where('user_id', $request->user()->id)->first();

        if (! $userPin || ! $userPin->is_set) {
            return response()->json(['verified' => true, 'pinNotSet' => true]);
        }

        if (! Hash::check($request->pin, $userPin->pin_hash)) {
            return response()->json(['verified' => false, 'error' => 'Incorrect PIN'], 403);
        }

        return response()->json(['verified' => true]);
    }

    public function adminReset(Request $request)
    {
        $request->validate(['target_user_id' => 'required|uuid']);

        $user = $request->user();

        if (! in_array($user->role, ['super_admin', 'company_admin'])) {
            return response()->json(['error' => 'Only admins can reset user PINs'], 403);
        }

        if ($request->target_user_id === $user->id) {
            return response()->json(['error' => 'Use the change PIN flow for your own PIN'], 400);
        }

        // A company_admin may only reset PINs for users who share one of their
        // companies; super_admin may reset anyone.
        if ($user->role !== 'super_admin') {
            $adminCompanyIds = $user->companyUsers()->pluck('company_id');
            $target = User::find($request->target_user_id);

            $sharesCompany = $target
                && $target->companyUsers()->whereIn('company_id', $adminCompanyIds)->exists();

            if (! $sharesCompany) {
                return response()->json(['error' => 'You cannot reset this user\'s PIN'], 403);
            }
        }

        UserPin::where('user_id', $request->target_user_id)
            ->update(['is_set' => false]);

        return response()->json(['message' => 'PIN reset successfully']);
    }
}

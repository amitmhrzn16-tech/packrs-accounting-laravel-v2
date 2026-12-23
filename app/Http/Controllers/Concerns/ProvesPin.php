<?php

namespace App\Http\Controllers\Concerns;

use App\Models\UserPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Ask for the person's own PIN on the server, for what a screen left open must
 * not give away. The lock screen is the browser's; this is not.
 */
trait ProvesPin
{
    protected function provePin(Request $request): void
    {
        $request->validate(['pin' => 'nullable|string|size:4']);
        $user = $request->user();
        $tries = "prove-pin:{$user->id}";

        $pin = UserPin::where('user_id', $user->id)->where('is_set', true)->first();
        abort_unless($pin, 422, 'Set your PIN first. It keeps staff ID and bank details from anybody who finds your screen open.');
        // Four digits are few, so only a few tries.
        abort_if(RateLimiter::tooManyAttempts($tries, 5), 429, 'Too many wrong PINs. Try again in 15 minutes.');

        if (! Hash::check((string) $request->input('pin'), $pin->pin_hash)) {
            RateLimiter::hit($tries, 15 * 60);
            abort(422, 'That PIN is not right.');
        }
        RateLimiter::clear($tries);
    }
}

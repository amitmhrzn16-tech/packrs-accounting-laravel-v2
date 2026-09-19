<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cuts off everything that was signed in as a user before their password
 * changed.
 *
 * A password change is usually somebody saying "someone else may have this".
 * If the old cookie session and the old mobile Bearer token keep working after
 * it, the change has moved the lock without taking back the keys: whoever had
 * access still has it, and the person who just changed their password believes
 * they don't. The same goes for a reset link used after an account is
 * suspected compromised, and for an admin resetting somebody else's password.
 *
 * So each of those paths ends here: every `sessions` row for the user and every
 * personal access token they hold is deleted, optionally sparing the session
 * the request is being made from, so the person doing the changing isn't
 * logged out of the tab they are looking at.
 */
class CredentialRevoker
{
    /**
     * Revoke everything signed in as this user.
     *
     * @param  string|null  $exceptSessionId  a cookie session to leave alone —
     *                                        the caller's own, when they are
     *                                        the one changing their password
     * @param  mixed  $exceptTokenId  likewise for a Bearer token, so a rider
     *                                changing their password in the app is not
     *                                thrown back to the login screen
     * @return int how many sessions and tokens were cut off
     */
    public function revokeAll(User $user, ?string $exceptSessionId = null, mixed $exceptTokenId = null): int
    {
        $revoked = 0;

        // Bearer tokens (the mobile app). Cookie clients hold a TransientToken
        // with no row here, so this only ever touches real credentials.
        $tokens = $user->tokens();
        if ($exceptTokenId !== null) {
            $tokens->whereKeyNot($exceptTokenId);
        }
        $revoked += $tokens->delete();

        // Cookie sessions. Only present on the database session driver — the
        // array driver used in tests and the file driver have no such table.
        if (Schema::hasTable('sessions')) {
            $query = DB::table('sessions')->where('user_id', $user->id);

            if ($exceptSessionId !== null) {
                $query->where('id', '!=', $exceptSessionId);
            }

            $revoked += $query->delete();
        }

        return $revoked;
    }
}

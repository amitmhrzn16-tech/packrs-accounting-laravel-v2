<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * What can be said about a DMS sign-in before anything is sent.
 *
 * The rejection message already names the credential and what is wrong with
 * its shape — but only after a sync has failed, which needs the DMS to be
 * reachable and answer. When it is not, the one thing nobody can find out is
 * the one thing that is knowable without it: whose login this is, and whether
 * it could ever have worked.
 *
 * So this says it from stored configuration alone. No network, no DMS, no
 * waiting: it is computed when the DMS Sync page loads.
 *
 * It reports only what is certain from here. It cannot say a password is
 * wrong — that is the panel's to say, and the panel's answer is already
 * quoted where it belongs. Everything below is a fact about what is stored.
 */
class DmsCredentialCheck
{
    /**
     * @return array{source: ?string, identifier: ?string, vendor_account_id: ?string, has_password: bool, problems: list<string>, notes: list<string>}
     */
    public static function for(DmsSyncConfig $config): array
    {
        $vendor = DmsCredentials::fallbackVendor($config);
        $credentials = DmsCredentials::resolve($config, $vendor);

        $identifier = trim((string) $credentials->username);
        $password = (string) $credentials->password;

        $problems = [];
        $notes = [];

        /*
         | Whose login, named before it is used.
         |
         | Under `vendor_key` a connection with no sign-in of its own borrows
         | whichever active vendor account has one, ordered by name. That is a
         | row nobody chose for this and has no reason to suspect, so it is
         | worth saying out loud on the page rather than only in a failure.
         */
        $source = match (true) {
            $identifier === '' => null,
            $vendor !== null => "the vendor account \"{$vendor->vendor_name}\"",
            default => "this connection's own sign-in",
        };

        if ($identifier === '') {
            $problems[] = $credentials->hasApiKey()
                ? 'This connection has an API key but no username. The DMS is an admin panel with '
                    .'no JSON API, so the sync signs in through its login form — an API key cannot.'
                : 'No sign-in is configured. Under this auth mode the sync uses the connection\'s '
                    .'own username, or borrows one from an active vendor account that has one, and '
                    .'there is neither.';
        }

        if ($identifier !== '' && $password === '') {
            $problems[] = 'No password is saved for '.$source.'.';
        }

        /*
         | Whitespace, which the panel answers exactly as it answers a wrong
         | password. Certain, because it is a fact about the stored value.
         */
        if ($password !== '' && $password !== trim($password)) {
            $problems[] = 'The saved password begins or ends with a space or a line break, and is '
                .'sent that way. If it was pasted in, that alone is enough to be rejected.';
        }

        if ($identifier !== '' && $identifier !== (string) $credentials->username) {
            $notes[] = 'The saved sign-in has a space at one end. That is trimmed before it is '
                .'sent, so it is not the problem — but it is worth tidying.';
        }

        /*
         | A note, not a problem.
         |
         | What the sign-in field will accept is the panel's to say, and this
         | panel says it on its own login form — which is why the rejection
         | message quotes it from there rather than from here. All that can
         | honestly be said without asking is the shape of what is stored.
         */
        if ($identifier !== '' && ! self::couldBeEmailOrMobile($identifier)) {
            $notes[] = "The sign-in saved here is \"{$identifier}\" — neither an e-mail address nor "
                .'a mobile number. Some DMS panels ask for one of those, so check what its login '
                .'page actually wants before re-typing the password.';
        }

        return [
            'source' => $source,
            'identifier' => $identifier !== '' ? $identifier : null,
            'vendor_account_id' => $vendor?->id,
            'has_password' => $password !== '',
            'problems' => $problems,
            'notes' => $notes,
        ];
    }

    /**
     * Loosely: an e-mail has an @, and a mobile number is seven or more digits
     * once punctuation is out. Loose on purpose — country codes, spaces and
     * dashes are all somebody's idea of how to write one, and the question is
     * only whether this could be either.
     */
    private static function couldBeEmailOrMobile(string $identifier): bool
    {
        return str_contains($identifier, '@')
            || strlen((string) preg_replace('/\D/', '', $identifier)) >= 7;
    }
}

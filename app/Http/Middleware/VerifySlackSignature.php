<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only Slack, and only fresh.
 *
 * Slack signs every slash command and button press with the app's Signing
 * Secret: HMAC-SHA256 over "v0:{timestamp}:{raw body}". Checked against the
 * raw body exactly as received — re-encoding the parsed form would not
 * reproduce it byte for byte.
 *
 * The timestamp is checked too. A signature proves Slack sent it; the five
 * minute window is what stops somebody who saw one valid request from
 * sending it again tomorrow.
 *
 * With no secret configured, everything is refused. The inbound side of the
 * Slack link is off until somebody sets SLACK_SIGNING_SECRET on purpose.
 */
class VerifySlackSignature
{
    public const MAX_AGE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.slack.signing_secret');

        if ($secret === '') {
            return response()->json(['message' => 'Slack is not set up on this server.'], 503);
        }

        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $signature = (string) $request->header('X-Slack-Signature');

        if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return response()->json(['message' => 'Not signed by Slack.'], 401);
        }

        if (abs(time() - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return response()->json(['message' => 'Slack request is too old.'], 401);
        }

        $expected = 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Not signed by Slack.'], 401);
        }

        return $next($request);
    }

    /** What a correctly signed request carries. Used by the tests. */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$body, $secret);
    }
}

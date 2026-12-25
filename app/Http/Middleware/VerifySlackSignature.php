<?php

namespace App\Http\Middleware;

use App\Models\Company;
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
 * Slack link is off until somebody sets SLACK_SIGNING_SECRET on the server or
 * an admin pastes the Slack app's Signing Secret in Settings → Integrations.
 */
class VerifySlackSignature
{
    public const MAX_AGE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secrets = self::secrets();

        if ($secrets === []) {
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

        $base = 'v0:'.$timestamp.':'.$request->getContent();

        foreach ($secrets as $secret) {
            if (hash_equals('v0='.hash_hmac('sha256', $base, $secret), $signature)) {
                return $next($request);
            }
        }

        return response()->json(['message' => 'Not signed by Slack.'], 401);
    }

    /**
     * Every secret a request may be signed with: the server's, if set, and
     * any an admin saved in Settings. Checked against all of them because a
     * request has to be verified before anything in it — the workspace, the
     * user — can be trusted to say which company it is for. There are a
     * handful of companies, so this is a handful of HMACs.
     *
     * @return string[]
     */
    public static function secrets(): array
    {
        $secrets = [];

        $env = trim((string) config('services.slack.signing_secret'));
        if ($env !== '') {
            $secrets[] = $env;
        }

        foreach (Company::whereNotNull('slack_signing_secret')->get(['id', 'slack_signing_secret']) as $company) {
            try {
                $saved = trim((string) $company->slack_signing_secret);
            } catch (\Throwable) {
                continue;   // undecryptable after a key change: as if unset
            }
            if ($saved !== '') {
                $secrets[] = $saved;
            }
        }

        return array_values(array_unique($secrets));
    }

    /** What a correctly signed request carries. Used by the tests. */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$body, $secret);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SlackAction;
use App\Models\SlackIdentity;
use App\Models\SlackLinkCode;
use App\Slack\SlackBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The two Slack endpoints (signed by Slack, see VerifySlackSignature) and the
 * three in-app ones that link a Slack user and show what Slack has done.
 */
class SlackController extends Controller
{
    // ── From Slack ──────────────────────────────────────────────────────────

    /** POST /api/slack/commands — the slash command. */
    public function command(Request $request, SlackBridge $bridge): JsonResponse
    {
        $result = $bridge->command($request->all());

        if ($result['later']) {
            // After the response has gone, so Slack's three seconds are spent
            // only on "Running…" and the report follows via response_url.
            app()->terminating($result['later']);
        }

        return response()->json($result['response']);
    }

    /** POST /api/slack/interactions — a button press. */
    public function interaction(Request $request, SlackBridge $bridge): Response
    {
        $payload = json_decode((string) $request->input('payload', ''), true);

        if (is_array($payload)) {
            $bridge->interaction($payload);
        }

        // Slack wants a bare 200; the result is posted to response_url.
        return response('', 200);
    }

    // ── From the app ────────────────────────────────────────────────────────

    /** POST /api/companies/{companyId}/integrations/slack/link-code */
    public function linkCode(Request $request, string $companyId): JsonResponse
    {
        $issued = SlackLinkCode::issue($companyId, $request->user()->id);

        return response()->json([
            'code' => $issued['code'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
            'command' => '/packrs link '.$issued['code'],
        ], 201);
    }

    /** GET /api/companies/{companyId}/integrations/slack/me — am I linked? */
    public function me(Request $request, string $companyId): JsonResponse
    {
        $links = SlackIdentity::where('company_id', $companyId)
            ->where('user_id', $request->user()->id)
            ->get(['id', 'slack_team_id', 'slack_user_id', 'slack_user_name', 'linked_at']);

        return response()->json(['data' => $links]);
    }

    /** POST /api/companies/{companyId}/integrations/slack/me/unlink */
    public function unlink(Request $request, string $companyId): JsonResponse
    {
        $n = SlackIdentity::where('company_id', $companyId)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['unlinked' => $n]);
    }

    /**
     * GET /api/companies/{companyId}/integrations/slack/actions
     *
     * Everyone's, for a company admin; your own, for anyone else.
     */
    public function actions(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        $all = $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin';

        $rows = SlackAction::where('company_id', $companyId)
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        return response()->json(['data' => $rows, 'sees_everyone' => $all]);
    }
}

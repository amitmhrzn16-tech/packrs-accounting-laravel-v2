<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DmsStatusReport;
use App\Models\DmsStatusReportRun;
use App\Slack\SlackBot;
use App\Slack\SlackBotException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The settings card for the DMS status report to Slack.
 *
 * Company admins only, reads included: it says which channel customers' names
 * and numbers go to, and the switch sends them there.
 */
class DmsStatusReportController extends Controller
{
    /** GET /api/companies/{companyId}/integrations/dms-status-report */
    public function show(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);

        return response()->json($this->payload($this->report($companyId)));
    }

    /** PUT, same address. A token that is left out stays as it is. */
    public function update(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);

        $data = $request->validate([
            'slack_bot_token' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^xoxb-[A-Za-z0-9-]+$/'],
            'slack_channel_id' => ['sometimes', 'nullable', 'string', 'regex:/^[CG][A-Z0-9]{7,30}$/'],
            'wait_for_mac' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
        ], [
            'slack_bot_token.regex' => 'That is not a bot token. It starts with xoxb-.',
            'slack_channel_id.regex' => 'That is not a channel id. It looks like C04GKNVFP2R.',
        ]);

        $report = $this->report($companyId);
        if (blank($data['slack_bot_token'] ?? null)) {
            unset($data['slack_bot_token']);
        }
        // Saved first, whatever comes of the switch: a token with a permission
        // missing is still the right token, and should not need pasting twice.
        $enable = $data['enabled'] ?? null;
        unset($data['enabled']);
        $report->fill($data)->save();

        if ($enable === true && ! $report->enabled) {
            if (($problems = $this->problems($report)) !== []) {
                return response()->json([
                    'message' => 'Saved, but not switched on. '.implode(' ', $problems),
                    'problems' => $problems,
                ], 422);
            }
            $report->update(['enabled' => true, 'enabled_at' => now()]);
        } elseif ($enable === false) {
            $report->update(['enabled' => false, 'enabled_at' => null]);
        }

        return response()->json($this->payload($report));
    }

    /** POST …/check: does everything it needs work? Posts nothing. */
    public function check(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $problems = $this->problems($this->report($companyId));

        return response()->json(['ok' => $problems === [], 'problems' => $problems]);
    }

    /** POST …/send: one report now, into the channel. The scheduler picks it up within a minute. */
    public function send(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $report = $this->report($companyId);

        if (($problems = $this->problems($report)) !== []) {
            return response()->json(['message' => implode(' ', $problems), 'problems' => $problems], 422);
        }

        $busy = $report->runs()->whereIn('status', [
            DmsStatusReportRun::QUEUED, DmsStatusReportRun::RUNNING, DmsStatusReportRun::RETRYING,
        ])->exists();
        if ($busy) {
            return response()->json(['message' => 'A report is already on its way.'], 409);
        }

        $report->runs()->create([
            'slot_at' => now()->startOfSecond(),
            'manual' => true,
            'status' => DmsStatusReportRun::QUEUED,
        ]);

        return response()->json($this->payload($report), 202);
    }

    private function admin(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can see or change the DMS report.',
        );
    }

    private function report(string $companyId): DmsStatusReport
    {
        $report = DmsStatusReport::firstOrNew(['company_id' => $companyId]);
        if (! $report->exists) {
            $report->fill(['enabled' => false, 'wait_for_mac' => true])->save();
        }

        return $report;
    }

    /** @return string[] what stops it working, each in words somebody can act on */
    private function problems(DmsStatusReport $report): array
    {
        $problems = [];
        if ($report->dmsConfig() === null) {
            $problems[] = 'No DMS login is saved for this company. Add it under DMS Sync.';
        }
        if (blank($report->slack_bot_token)) {
            $problems[] = 'Paste the Slack bot token first.';

            return $problems;
        }

        try {
            $bot = new SlackBot($report->slack_bot_token, $report->channelId());
            $scopes = $bot->whoAmI()['scopes'];

            $missing = $scopes === null ? [] : array_diff_key(SlackBot::SCOPES, array_flip($scopes));
            // Only needed to tell whether the Mac has posted.
            if (! $report->wait_for_mac) {
                unset($missing['channels:history']);
            }
            foreach ($missing as $scope => $why) {
                $problems[] = "The Slack app needs the {$scope} permission to {$why}. Add it on the app's "
                    .'"OAuth & Permissions" page, then press "Reinstall to Workspace".';
            }
            if ($report->wait_for_mac && $missing === []) {
                $bot->historySince(now()->subHour());
            }
        } catch (SlackBotException $e) {
            $problems[] = $e->getMessage();
        }

        return $problems;
    }

    /** @return array<string, mixed> */
    private function payload(DmsStatusReport $report): array
    {
        return [
            'enabled' => (bool) $report->enabled,
            'has_token' => filled($report->getRawOriginal('slack_bot_token')),
            'slack_channel_id' => $report->channelId(),
            'wait_for_mac' => (bool) $report->wait_for_mac,
            'slots' => DmsStatusReport::SLOTS,
            'timezone' => $report->company->timezoneName(),
            'runs' => $report->runs()->orderByDesc('slot_at')->limit(14)
                ->get(['id', 'slot_at', 'manual', 'status', 'attempts', 'next_attempt_at', 'finished_at', 'scanned', 'counts', 'note']),
        ];
    }
}

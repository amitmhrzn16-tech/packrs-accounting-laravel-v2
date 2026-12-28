<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\MoneyCheckGap;
use App\Models\MoneyCheckSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The nightly money check: its switch, its list, and a person's word on a difference. */
class MoneyCheckController extends Controller
{
    /** The most rows a page is sent. Beyond it the totals still count everything. */
    private const LONGEST_LIST = 500;

    /** GET …/money-check */
    public function index(string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        $setting = MoneyCheckSetting::for($companyId);
        $open = MoneyCheckGap::where('company_id', $companyId)->open()->whereNull('explained_at');

        // Apart for each check: a rider's short cash and a payment made twice do not add up to anything.
        $byKind = (clone $open)->selectRaw('kind, count(*) as n, min(date) as oldest,'
            .' sum(case when difference < 0 then -difference else 0 end) as missing,'
            .' sum(case when difference > 0 then difference else 0 end) as extra')->groupBy('kind')->get()->keyBy('kind');

        return response()->json([
            'settings' => $this->present($setting),
            'feeds' => MoneyFeedController::present($companyId),
            'checks' => collect($setting->last_result ?? [])->map(fn (array $c, string $name) => [
                'name' => $name,
                'open' => (int) ($byKind[$name]->n ?? 0),
                'missing' => round((float) ($byKind[$name]->missing ?? 0), 2),
                'extra' => round((float) ($byKind[$name]->extra ?? 0), 2),
            ] + $c)->values(),
            'open' => (int) $byKind->sum('n'),
            'oldest' => $byKind->isEmpty() ? null : substr((string) $byKind->min('oldest'), 0, 10),
            'gaps' => (clone $open)->with('staff:id,position')->orderBy('date')->orderBy('subject')->limit(self::LONGEST_LIST)->get()->map(fn ($g) => $this->gap($g)),
            'explained' => MoneyCheckGap::where('company_id', $companyId)->open()->whereNotNull('explained_at')
                ->with(['explainer:id,name', 'staff:id,position'])->orderByDesc('explained_at')->limit(100)->get()->map(fn ($g) => $this->gap($g)),
        ]);
    }

    /** PUT …/money-check/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        abort_unless($request->user()->administers($companyId), 403, 'Only an admin can change this.');
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $setting = MoneyCheckSetting::for($companyId);
        $setting->fill(['enabled' => $enabled, 'note' => null, 'requested_at' => null]);
        if ($enabled) {
            $setting->fill(['enabled_by' => $request->user()->id, 'requested_at' => now()]);
        }
        $setting->save();

        return response()->json($this->present($setting));
    }

    /** POST …/money-check/run: within a minute, by the scheduler. */
    public function run(string $companyId): JsonResponse
    {
        $setting = MoneyCheckSetting::where('company_id', $companyId)->where('enabled', true)->first();
        if (! $setting) {
            return response()->json(['message' => 'Switch it on first.'], 422);
        }
        $setting->update(['requested_at' => now()]);

        return response()->json($this->present($setting), 202);
    }

    /** PUT …/money-check/gaps/{id}: why it is all right, or take that back. The entry itself is not touched. */
    public function explain(Request $request, string $companyId, string $id): JsonResponse
    {
        $gap = MoneyCheckGap::where('company_id', $companyId)->open()->findOrFail($id);
        $why = trim((string) ($request->validate(['explanation' => ['present', 'nullable', 'string', 'max:500']])['explanation'] ?? ''));

        $gap->update($why === ''
            ? ['explanation' => null, 'explained_at' => null, 'explained_by' => null]
            : ['explanation' => $why, 'explained_at' => now(), 'explained_by' => $request->user()->id]);

        return response()->json($this->gap($gap->load('explainer:id,name')));
    }

    /** @return array<string, mixed> */
    private function gap(MoneyCheckGap $g): array
    {
        return [
            'id' => $g->id, 'kind' => $g->kind, 'what' => $g->what, 'subject' => $g->subject, 'staff_id' => $g->staff_id, 'position' => $g->staff?->position,
            'date' => $g->date->toDateString(), 'expected' => $g->expected, 'found' => $g->found, 'difference' => $g->difference,
            'detail' => (object) ($g->detail ?? []), 'first_seen_at' => $g->first_seen_at->toIso8601String(),
        ] + ($g->explained_at === null ? [] : [
            'explanation' => $g->explanation, 'explained_at' => $g->explained_at->toIso8601String(), 'explained_by' => $g->explainer?->name,
        ]);
    }

    /** @return array<string, mixed> */
    private function present(MoneyCheckSetting $s): array
    {
        return [
            'enabled' => $s->enabled,
            'checking' => $s->requested_at !== null,
            'last_run_at' => $s->last_run_at?->toIso8601String(),
            'note' => $s->note,
        ];
    }
}

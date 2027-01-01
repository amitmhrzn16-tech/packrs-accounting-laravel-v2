<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderLink;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\Staff;
use App\Services\Dms\DmsRiderAssignmentSyncService;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderCodMonth;
use App\Services\Dms\RiderDay;
use App\Services\Dms\RiderParcelTally;
use App\Services\Dms\RiderSettlementService;
use App\Services\Dms\RiderStaffMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Rider assignments from the DMS and each rider's day.
 *
 * Reads come from stored rows and never touch the DMS. `run` fetches, for a
 * person who wants today's figures without waiting for the hourly job.
 */
class DmsRiderController extends Controller
{
    /** Each rider's day: delivered COD, handed in, the difference, the entry. */
    public function settlements(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'rider' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([
                DmsRiderSettlement::STATUS_MATCHED,
                DmsRiderSettlement::STATUS_SHORT,
                DmsRiderSettlement::STATUS_OVER,
                DmsRiderSettlement::STATUS_NOT_HANDED_IN,
                DmsRiderSettlement::STATUS_UNKNOWN_RIDER,
            ])],
            'posting_status' => ['nullable', 'string', 'max:30'],
        ]);

        $to = $filters['to'] ?? now()->toDateString();
        $from = $filters['from'] ?? $to;

        $rows = DmsRiderSettlement::where('company_id', $companyId)
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to)
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->where('rider_name', 'like', '%'.$r.'%'))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['posting_status'] ?? null, fn ($q, $s) => $q->where('posting_status', $s))
            ->orderBy('date', 'desc')
            ->orderBy('rider_name')
            ->get();

        $matcher = RiderStaffMatcher::forCompany((string) $companyId);
        $links = DmsRiderLink::where('company_id', $companyId)->pluck('staff_id', 'rider_key');

        // How each row's person was found, and for one nobody fits, who might
        // be meant, so the page can offer the link.
        $staffNames = Staff::where('company_id', $companyId)
            ->whereIn('id', $rows->pluck('staff_id')->filter()->unique()->values())
            ->pluck('name', 'id');

        $tally = new RiderParcelTally((string) $companyId, $from, $to, $matcher);
        $rows->each(function (DmsRiderSettlement $row) use ($matcher, $links, $staffNames, $tally) {
            foreach ($tally->of($row->staff_id, $row->rider_key, $row->date->toDateString()) as $name => $value) {
                $row->setAttribute($name, $value);
            }
            $match = $matcher->match($row->rider_name);
            $row->setAttribute('staff_name', $row->staff_id ? ($staffNames[$row->staff_id] ?? null) : null);
            $row->setAttribute('linked', $links->has($row->rider_key));
            $row->setAttribute('match_how', $row->staff_id ? $match['how'] : null);
            $row->setAttribute('candidates', $row->staff_id ? [] : $match['candidates']);
        });

        $activeStaff = Staff::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'position']);
        $isRider = fn ($s) => mb_strtolower(trim((string) $s->position)) === 'rider';

        // Every active rider, on a day's view: one with no parcels and no
        // handover still belongs on the list, so a missing day is seen.
        $settledStaff = $rows->pluck('staff_id')->filter()->map(fn ($id) => (string) $id)->all();
        $ridersWithoutRow = $from === $to
            ? $activeStaff->filter($isRider)
                ->reject(fn ($s) => in_array((string) $s->id, $settledStaff, true))
                ->map(fn ($s) => ['staff_id' => (string) $s->id, 'name' => $s->name])
                ->values()
            : collect();

        [$groupsByPerson, $others, $groupTotals] = $this->groups((string) $companyId, $from, $to, $rows, $matcher, $staffNames);

        return response()->json([
            'match_from' => RiderDay::matchFrom((string) $companyId),
            'from' => $from,
            'to' => $to,
            'group_labels' => RiderCodGroup::LABELS,
            'day_groups' => RiderCodGroup::DAY_GROUPS,
            'open_groups' => RiderCodGroup::OPEN_GROUPS,
            // Riders with no cash for the day but parcels in one of the
            // groups below: Cancelled or Online Pay only, or still holding
            // Postponed parcels and the like.
            'others' => $others,
            'riders_without_row' => $ridersWithoutRow,
            'staff_choices' => $activeStaff
                ->sortBy(fn ($s) => ($isRider($s) ? '0' : '1').mb_strtolower($s->name))
                ->map(fn ($s) => ['id' => (string) $s->id, 'name' => $s->name, 'is_rider' => $isRider($s)])
                ->values(),
            'totals' => [
                'riders' => $rows->count(),
                'delivered_count' => (int) $rows->sum('delivered_count'),
                'delivered_cod' => round((float) $rows->sum('delivered_cod'), 2),
                'handed_total' => round((float) $rows->sum('handed_total'), 2),
                'difference' => round((float) $rows->sum('difference'), 2),
                'short' => $rows->where('status', DmsRiderSettlement::STATUS_SHORT)->count(),
                'not_handed_in' => $rows->where('status', DmsRiderSettlement::STATUS_NOT_HANDED_IN)->count(),
                'unknown_rider' => $rows->where('status', DmsRiderSettlement::STATUS_UNKNOWN_RIDER)->count(),
                'riders_without_row' => $ridersWithoutRow->count(),
                'submitted' => (int) $rows->sum(fn ($r) => $r->submitted['total'] ?? 0),
                'parcels_total' => (int) $rows->sum('parcels_total'),
                'lowered' => $rows->filter(fn ($r) => $r->lowered !== [])->count(),
                'drafts_waiting' => $rows->where('posting_status', DmsRiderSettlement::POSTING_DRAFT)->count(),
                'needs_review' => $rows->where('posting_status', DmsRiderSettlement::POSTING_NEEDS_REVIEW)->count(),
                'groups' => $groupTotals,
            ],
            'data' => $rows,
        ]);
    }

    /** PUT …/dms-sync/collection-match: riders' collections have to match the DMS, from today on, or not. */
    public function collectionMatch(Request $request, $companyId)
    {
        $company = Company::findOrFail($companyId);
        abort_unless($request->user()->administers((string) $companyId), 403, 'Only an admin can change this.');
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        $config = DmsSyncConfig::where('company_id', $companyId)->first();
        abort_if($config === null, 422, 'Connect the DMS first.');
        // From today: a day handed in before the check began has no parcels
        // marked as handed in, so it could not be told from one that was not.
        $config->update(['collection_match_from' => $on ? ($config->collection_match_from?->toDateString() ?? $company->now()->toDateString()) : null]);

        return response()->json(['match_from' => $config->collection_match_from?->toDateString()]);
    }

    /**
     * The parcels shown apart from the rider's cash, per person.
     *
     * Cancelled, Online Pay and Online Pay (Vendor) for the days asked, by
     * delivery day. Ready to Deliver, Postponed, Call Not Received and
     * Location Change by the day the DMS last changed them, and only while
     * they still have that status: once somebody changes it they leave. Parcels counted as
     * delivered on one of the days and since moved back are listed too.
     * Each settlement row gets its person's groups; anyone with groups and
     * no settlement row comes back in $others.
     *
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: array<string, array{count: int, amount: float}>}
     */
    private function groups(string $companyId, string $from, string $to, $rows, RiderStaffMatcher $matcher, $staffNames): array
    {
        $parcels = DmsRiderAssignment::where('company_id', $companyId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('cod_group', array_merge(RiderCodGroup::DAY_GROUPS, RiderCodGroup::OPEN_GROUPS))
                    ->whereDateFrom('assigned_date', $from)
                    ->whereDateUpTo('assigned_date', $to))
                ->orWhere(fn ($q) => $q->whereNotNull('taken_back_on')
                    ->whereDateFrom('taken_back_on', $from)
                    ->whereDateUpTo('taken_back_on', $to)))
            ->get(['package_number', 'rider_name', 'rider_key', 'status', 'cod_group', 'cod_amount', 'assigned_date', 'taken_back_on']);

        // The person each DMS name is now, the same way the settlements are
        // built, so a link set since applies here too.
        $staffFor = [];
        foreach ($parcels->unique('rider_key') as $p) {
            $staffFor[$p->rider_key] = $matcher->staffIdFor($p->rider_name);
        }
        $person = fn ($key, $staffId) => $staffId ? 'staff:'.$staffId : 'name:'.$key;

        $empty = fn () => array_fill_keys(
            array_merge(RiderCodGroup::DAY_GROUPS, RiderCodGroup::OPEN_GROUPS),
            ['count' => 0, 'amount' => 0.0],
        );
        $totals = $empty();
        $byPerson = [];

        foreach ($parcels as $p) {
            $k = $person($p->rider_key, $staffFor[$p->rider_key]);
            $byPerson[$k] ??= [
                'rider_name' => $p->rider_name,
                'rider_key' => $p->rider_key,
                'staff_id' => $staffFor[$p->rider_key],
                'groups' => $empty(),
                'taken_back' => [],
            ];

            $inRange = $p->taken_back_on
                && $p->taken_back_on->toDateString() >= $from
                && $p->taken_back_on->toDateString() <= $to;
            if ($inRange) {
                $byPerson[$k]['taken_back'][] = [
                    'package_number' => $p->package_number,
                    'status' => $p->status,
                    'cod_amount' => round((float) $p->cod_amount, 2),
                    'delivered_on' => $p->taken_back_on->toDateString(),
                ];
            }

            $onTheDays = in_array($p->cod_group, array_merge(RiderCodGroup::DAY_GROUPS, RiderCodGroup::OPEN_GROUPS), true)
                && $p->assigned_date
                && $p->assigned_date->toDateString() >= $from
                && $p->assigned_date->toDateString() <= $to;
            if ($onTheDays) {
                $amount = (float) $p->cod_amount;
                $byPerson[$k]['groups'][$p->cod_group]['count']++;
                $byPerson[$k]['groups'][$p->cod_group]['amount'] += $amount;
                $totals[$p->cod_group]['count']++;
                $totals[$p->cod_group]['amount'] += $amount;
            }
        }

        $round = fn (array $groups) => array_map(
            fn ($g) => ['count' => $g['count'], 'amount' => round($g['amount'], 2)],
            $groups,
        );

        $claimed = [];
        foreach ($rows as $row) {
            $k = $person($row->rider_key, $row->staff_id);
            $mine = $byPerson[$k] ?? null;
            // A settlement keyed one way can still be the person another DMS
            // spelling's parcels belong to.
            if (! $mine && ! $row->staff_id) {
                $mine = $byPerson['name:'.$row->rider_key] ?? null;
                $k = 'name:'.$row->rider_key;
            }
            $row->setAttribute('groups', $round($mine['groups'] ?? $empty()));
            $row->setAttribute('taken_back', $mine['taken_back'] ?? []);
            if ($mine) {
                $claimed[$k] = true;
            }
        }

        $extraNames = Staff::where('company_id', $companyId)
            ->whereIn('id', collect($byPerson)->pluck('staff_id')->filter()->unique()->values())
            ->pluck('name', 'id');

        $others = collect($byPerson)
            ->reject(fn ($v, $k) => isset($claimed[$k]))
            ->map(fn ($v) => $v + ['staff_name' => $v['staff_id'] ? ($staffNames[$v['staff_id']] ?? $extraNames[$v['staff_id']] ?? null) : null])
            ->map(fn ($v) => array_merge($v, ['groups' => $round($v['groups'])]))
            ->sortBy(fn ($v) => mb_strtolower($v['staff_name'] ?? $v['rider_name']))
            ->values()
            ->all();

        return [$byPerson, $others, $round($totals)];
    }

    /** The parcels behind a rider's day, or every assignment for a day. */
    public function assignments(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'rider' => ['nullable', 'string', 'max:255'],
            // The settlement's own key, so a rider the DMS spells two ways is
            // still one list.
            'rider_key' => ['nullable', 'string', 'max:255'],
            // A person settled under more than one DMS spelling.
            'staff_id' => ['nullable', 'string', 'max:64'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        // A day's list is that day's parcels only. A parcel still out sits on
        // the day it was put into its status; one whose open status somebody
        // has since changed is not shown.
        $query = DmsRiderAssignment::where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhereNotIn('cod_group', [RiderCodGroup::MOVED_ON, RiderCodGroup::PREPAID]))
            ->when($filters['date'] ?? null, fn ($q, $d) => $q->whereDateOn('assigned_date', $d))
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->where('rider_name', $r))
            ->when(
                $filters['staff_id'] ?? null,
                fn ($q, $id) => $q->where('staff_id', $id),
                fn ($q) => $q->when($filters['rider_key'] ?? null, fn ($q, $k) => $q->where('rider_key', $k)),
            )
            ->orderBy('assigned_date', 'desc')
            ->orderBy('rider_name')
            ->orderBy('package_number');

        $page = $query->paginate($filters['per_page'] ?? 50);
        $page->getCollection()->each(fn (DmsRiderAssignment $a) => $a->setAttribute(
            'group_label',
            RiderCodGroup::LABELS[$a->cod_group ?? RiderCodGroup::CASH] ?? $a->status,
        ));

        return response()->json($page);
    }

    /**
     * Tie a DMS rider name to a staff member, or untie it.
     *
     * Every day that rider has parcels on in the last 90 days is rebuilt, so
     * the link shows at once on each of them.
     */
    public function link(Request $request, $companyId, RiderSettlementService $settlements)
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'rider_name' => ['required', 'string', 'max:255'],
            'staff_id' => ['nullable', 'string', 'max:64'],
        ]);

        $key = RiderStaffMatcher::key($validated['rider_name']);
        if ($key === '') {
            return response()->json(['message' => 'Name the DMS rider to link.'], 422);
        }

        if (filled($validated['staff_id'] ?? null)) {
            $staff = Staff::where('company_id', $companyId)->find($validated['staff_id']);
            if (! $staff) {
                return response()->json(['message' => 'That staff member is not in this company.'], 422);
            }

            DmsRiderLink::updateOrCreate(
                ['company_id' => $companyId, 'rider_key' => $key],
                ['rider_name' => trim($validated['rider_name']), 'staff_id' => $staff->id, 'created_by' => $request->user()?->id],
            );
        } else {
            DmsRiderLink::where('company_id', $companyId)->where('rider_key', $key)->delete();
        }

        $config = DmsSyncConfig::where('company_id', $companyId)->first();
        $dates = collect();

        if ($config) {
            $since = now()->subDays(90)->toDateString();

            $dates = DmsRiderAssignment::where('company_id', $companyId)
                ->where('rider_key', DmsRiderAssignmentSyncService::riderKey($validated['rider_name']))
                ->whereDateFrom('assigned_date', $since)
                ->pluck('assigned_date')
                ->merge(DmsRiderSettlement::where('company_id', $companyId)
                    ->where('rider_key', $key)
                    ->whereDateFrom('date', $since)
                    ->pluck('date'))
                ->map(fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : substr((string) $d, 0, 10))
                ->unique()
                ->sort()
                ->values();

            foreach ($dates as $date) {
                $settlements->rebuild($config, $date);
            }
        }

        return response()->json([
            'linked' => filled($validated['staff_id'] ?? null),
            'rider_key' => $key,
            'days_rebuilt' => $dates->count(),
        ]);
    }

    /**
     * Ask for a day, or up to a week, to be read from the DMS.
     *
     * Reading a day means one search per rider, a few seconds each, which is
     * minutes in all: longer than a web request may run. So this records the
     * range and the scheduler's every-minute `dms:sync-riders --requested`
     * reads it. The page is told it is under way, not that it is done.
     */
    public function run(Request $request, $companyId)
    {
        Company::findOrFail($companyId);

        $config = DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json(['message' => 'DMS sync is not configured for this company.'], 422);
        }

        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is switched off (DMS_LIVE_SYNC_ENABLED). Nothing was fetched.',
            ], 422);
        }

        if ($config->isVendorSide()) {
            return response()->json(['message' => 'A vendor shop connection has no riders to settle.'], 422);
        }

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $to = CarbonImmutable::parse($validated['to'] ?? now()->toDateString());
        $from = CarbonImmutable::parse($validated['from'] ?? $to->toDateString());

        if ($from->gt($to) || $from->diffInDays($to) > 6) {
            return response()->json([
                'message' => 'Pick a range of up to 7 days, with the start on or before the end. '
                    .'For more, run `php artisan dms:sync-riders --days=N` on the server.',
            ], 422);
        }

        $config->forceFill([
            // Asked for by name, so these days count like any other again.
            'riders_counted_from' => $config->riders_counted_from === null ? null
                : min($config->riders_counted_from->toDateString(), $from->toDateString()),
            'riders_requested_from' => $from->toDateString(),
            'riders_requested_to' => $to->toDateString(),
            'riders_requested_at' => now(),
        ])->save();

        return response()->json([
            'queued' => true,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'message' => 'Asked the DMS for these days. It takes a few minutes; refresh the page then.',
        ], 202);
    }

    /** GET …/dms-sync/rider-settlements/month?month= : each rider's month, from stored rows. */
    public function month(Request $request, $companyId, RiderCodMonth $month)
    {
        $company = Company::findOrFail($companyId);
        $asked = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];

        return response()->json($month->for($company, $asked));
    }

    /**
     * POST …/dms-sync/riders/run-month: have every day of a month read.
     *
     * The scheduler's every-minute run takes one day at a time, so a month is
     * read over an hour or more with no long request and no lost place. The
     * days are for looking at: see riders_counted_from.
     */
    public function runMonth(Request $request, $companyId)
    {
        $company = Company::findOrFail($companyId);
        $asked = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];

        $config = DmsSyncConfig::where('company_id', $companyId)->first();
        if (! $config || $config->isVendorSide()) {
            return response()->json(['message' => 'DMS sync is not configured for this company\'s riders.'], 422);
        }
        if (! config('services.dms.live_sync')) {
            return response()->json([
                'message' => 'DMS live sync is switched off (DMS_LIVE_SYNC_ENABLED). Nothing was fetched.',
            ], 422);
        }
        if ($config->riders_history_next !== null) {
            return response()->json([
                'message' => 'A month is being read already. It is at '.$config->riders_history_next->format('j M Y').'.',
            ], 422);
        }

        $start = CarbonImmutable::createFromFormat('!Y-m', $asked);
        $today = $company->today()->toDateString();
        $from = $start->toDateString();
        if ($from > $today || $start->lt(CarbonImmutable::parse($today)->startOfMonth()->subMonths(12))) {
            return response()->json(['message' => 'Pick a month in the last year.'], 422);
        }
        $to = min($start->endOfMonth()->toDateString(), $today);

        $first = DmsRiderSettlement::where('company_id', $companyId)->min('date');
        $first = $first ? substr((string) $first, 0, 10) : $today;

        $config->forceFill([
            'riders_history_next' => $from,
            'riders_history_to' => $to,
            'riders_counted_from' => $config->riders_counted_from ?? ($from < $first ? $first : null),
        ])->save();

        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;

        return response()->json([
            'queued' => true, 'from' => $from, 'to' => $to,
            'message' => "Asked the DMS for {$days} day(s). They are read one by one in the background, which can take an hour or more.",
        ], 202);
    }
}

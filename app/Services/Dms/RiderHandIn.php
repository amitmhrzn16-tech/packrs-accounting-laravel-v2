<?php

namespace App\Services\Dms;

use App\Models\Attendance;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\RiderDmsCheck;
use App\Models\Staff;
use App\Services\MoneyCheck\RiderHandovers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What one rider delivered against what they handed in: the days with money and
 * no submission, and a period's totals.
 *
 * A rider often hands two days in together, or dates an entry a day off. Going
 * by the date alone would call such a day missed and have the rider send the
 * same money twice, so the days are matched the way Money Check matches them
 * ({@see RiderHandovers}), and only a day nothing answers for is missed.
 *
 * Read live and not from dms_rider_settlements, which are not rebuilt when a
 * rider hands an older day in.
 */
final class RiderHandIn
{
    /** The DMS shows this day's money and nothing was handed in for it. */
    public const MISSED = 'missed';

    /** Yesterday. Riders hand in on the day after, so it is not late yet. */
    public const DUE = 'due';

    /** The DMS was not read after the day ended, so its figures may be too low. */
    public const UNREAD = 'unread';

    /** How far back the dashboard's list goes. */
    public const LOOK_BACK = 60;

    /** How far back a rider can have the DMS read again. */
    public const CAN_READ = 7;

    /** Days read on both sides of a period, so a handover across its edge is still matched. */
    private const LEAD = 6;

    /** An entry this many days off may hold a missed day's money. */
    private const CLOSE_BY = 3;

    private string $today;

    private string $yesterday;

    private string|false|null $firstRead = false;

    public function __construct(private readonly Staff $staff)
    {
        $this->today = $staff->company->today()->toDateString();
        $this->yesterday = $this->shift($this->today, -1);
    }

    /** The first day the app has riders' parcels for. No day before it can be judged. */
    public function countedFrom(): ?string
    {
        if ($this->firstRead === false) {
            $first = DmsRiderSettlement::where('company_id', $this->staff->company_id)->where('delivered_count', '>', 0)->min('date');
            $this->firstRead = $first ? max(substr((string) $first, 0, 10), (string) $this->heldFrom()) : null;
        }

        return $this->firstRead;
    }

    /** Older days were read only for the office to look at, and riders are not asked for them. */
    private function heldFrom(): ?string
    {
        return DmsSyncConfig::where('company_id', $this->staff->company_id)->first()?->riders_counted_from?->toDateString();
    }

    /**
     * Days with money and no submission, up to yesterday, newest first.
     *
     * @return list<array{date: string, status: string, amount: ?float, delivered: ?int, returned: ?int, more_after_entry: bool, rejected: ?array{amount: float, comment: ?string}, maybe_in: ?array{date: string, amount: float}, read_at: ?string, can_read: bool}>
     */
    public function days(?string $from = null, ?string $to = null): array
    {
        $start = $this->countedFrom();
        $from = max($from ?? $this->shift($this->today, -self::LOOK_BACK), $start ?? '');
        $to = min($to ?? $this->yesterday, $this->yesterday);
        if ($start === null || $from > $to) {
            return [];
        }

        $first = $this->shift($from, -self::LEAD);
        $last = $this->shift($to, self::LEAD);
        $parcels = $this->parcels($first, $last);
        $entries = $this->entries($first, $last);
        $rejected = $this->rejected($from, $to)->groupBy('date');

        // Parcels handed in by name are settled, with a reason or without one.
        $named = $parcels->pluck('daily_collection_id')->filter()->unique();
        $loose = $entries->reject(fn ($e) => $named->contains($e['id']))->values();
        $found = collect((new RiderHandovers)->match(
            $parcels->whereNull('daily_collection_id')->groupBy(fn ($p) => $p->assigned_date->toDateString())
                ->map(fn ($some) => (float) $some->sum(fn ($p) => RiderDay::cash($p)))->all(),
            $loose->map(fn ($e) => ['id' => $e['id'], 'date' => $e['date'], 'amount' => $e['amount']])->all(),
        ));
        $over = $found->filter(fn ($f) => $f['entry_dates'] !== [] && $f['difference'] > 0);

        $days = [];
        foreach ($found->where('what', 'no_entry') as $f) {
            $date = $f['dates'][0];
            // An entry of that same date answers for it, whatever its amount:
            // the office looks at the difference, the rider does not send it twice.
            if ($date < $from || $date > $to || $loose->contains('date', $date)) {
                continue;
            }
            $day = new RiderDay($this->staff, $date);
            $figures = $day->collection();
            $days[$date] = [
                'status' => match (true) {
                    ! $this->readWhole($date) => self::UNREAD,
                    $date === $this->yesterday => self::DUE,
                    default => self::MISSED,
                },
                'amount' => $figures['cod_amount'],
                'delivered' => $figures['delivery_count'],
                'returned' => $figures['return_count'],
                'more_after_entry' => $entries->contains('date', $date),
                'maybe_in' => $this->maybeIn($over, $date, $figures['cod_amount']),
            ];
        }

        foreach ($this->workedAndNeverRead($from, $to, $parcels, $entries) as $date) {
            $days[$date] ??= [
                'status' => self::UNREAD, 'amount' => null, 'delivered' => null, 'returned' => null,
                'more_after_entry' => false, 'maybe_in' => null,
            ];
        }
        krsort($days);

        $list = [];
        foreach ($days as $date => $d) {
            $sent = $rejected->get($date);
            $list[] = ['date' => $date] + $d + [
                'rejected' => $sent === null ? null : ['amount' => round($sent->sum('amount'), 2), 'comment' => $sent->last()['comment']],
                'read_at' => (new RiderDay($this->staff, $date))->readAt(),
                'can_read' => $date >= $this->shift($this->today, -self::CAN_READ),
            ];
        }

        return $list;
    }

    /** One day of that list, or null when there is nothing to hand in for it. */
    public function day(string $date): ?array
    {
        return $this->days($date, $date)[0] ?? null;
    }

    /**
     * A period's totals.
     *
     * Transferred follows Rider COD Check: a submission waiting for approval
     * counts, because the rider has given the money already, and a rejected one
     * does not. Cash the office typed in for the rider counts too.
     *
     * @return array<string, mixed>
     */
    public function totals(string $from, string $to): array
    {
        $entries = $this->entries($from, $to);
        $rejected = $this->rejected($from, $to);
        $delivered = $this->parcels(max($from, (string) $this->heldFrom()), $to);
        $days = collect($this->days($from, $to));
        $missed = $days->where('status', self::MISSED);
        $start = $this->countedFrom();

        return [
            'transferred' => round($entries->sum('amount'), 2),
            'transferred_waiting' => round($entries->where('status', 'pending')->sum('amount'), 2),
            'rejected' => round($rejected->sum('amount'), 2),
            'rejected_count' => $rejected->count(),
            'rejected_open' => $days->whereNotNull('rejected')->count(),
            'delivered_count' => $delivered->count(),
            'delivered_prepaid' => $delivered->where('cod_group', RiderCodGroup::PREPAID)->count(),
            'dms_collection' => round($delivered->sum(fn ($p) => RiderDay::cash($p)), 2),
            'missed' => round((float) $missed->sum('amount'), 2),
            'missed_days' => $missed->count(),
            'due' => round((float) $days->where('status', self::DUE)->sum('amount'), 2),
            'unread_days' => $days->where('status', self::UNREAD)->count(),
            // Set when the DMS figures start part of the way into the period.
            'counted_from' => $start !== null && $start > $from ? $start : null,
        ];
    }

    /** Was the DMS read for the rider's day after that day was over? */
    public function readWhole(string $date): bool
    {
        $over = $this->end($date);

        return RiderDmsCheck::where('staff_id', $this->staff->id)->whereDateOn('date', $date)
            ->whereNull('error')->where('finished_at', '>=', $over)->exists()
            // Only parcels read with their day. One still out is read again
            // every hour, whatever its date, and says nothing about the rest.
            || $this->readWithTheirDay()->where('staff_id', $this->staff->id)
                ->whereDateOn('assigned_date', $date)->where('last_seen_at', '>=', $over)->exists();
    }

    /** Parcels the rider delivered in the period, prepaid ones too. */
    private function parcels(string $from, string $to): Collection
    {
        return DmsRiderAssignment::where('company_id', $this->staff->company_id)->where('staff_id', $this->staff->id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', '!=', RiderCodGroup::MOVED_ON))
            ->whereDateFrom('assigned_date', $from)->whereDateUpTo('assigned_date', $to)
            ->get(['id', 'assigned_date', 'cod_amount', 'cod_group', 'status', 'daily_collection_id'])
            ->filter(fn ($p) => RiderDay::isDelivered($p))->values()->toBase();
    }

    /** Money handed in: the rider's own submissions, and COD the office typed as daily cash for them. */
    private function entries(string $from, string $to): Collection
    {
        $own = DailyCollection::where('company_id', $this->staff->company_id)->where('staff_id', $this->staff->id)
            ->where('status', '!=', 'rejected')->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->get();
        // Approving a submission writes daily cash as well. That one is counted already.
        $office = DailyCashPayment::where('company_id', $this->staff->company_id)->where('staff_id', $this->staff->id)
            ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)
            ->whereNotIn('id', DailyCollection::where('staff_id', $this->staff->id)->whereNotNull('daily_cash_payment_id')->select('daily_cash_payment_id'))
            ->get();

        return $own->toBase()->map(fn (DailyCollection $c) => [
            'id' => (string) $c->id, 'date' => $c->date->toDateString(), 'amount' => $c->totalIn(), 'status' => $c->status,
        ])->concat($office->toBase()->map(fn (DailyCashPayment $c) => [
            'id' => (string) $c->id, 'date' => $c->date->toDateString(), 'amount' => (float) $c->amount, 'status' => $c->status,
        ]))->values();
    }

    private function rejected(string $from, string $to): Collection
    {
        return DailyCollection::where('company_id', $this->staff->company_id)->where('staff_id', $this->staff->id)
            ->where('status', 'rejected')->whereDateFrom('date', $from)->whereDateUpTo('date', $to)
            ->orderBy('date')->orderBy('created_at')->get()->toBase()
            ->map(fn (DailyCollection $c) => ['date' => $c->date->toDateString(), 'amount' => $c->totalIn(), 'comment' => $c->review_comment]);
    }

    /**
     * An entry close by that is over by at least half of the day's money may
     * have held it. Shown to the rider, who knows, before they send it again.
     *
     * @return ?array{date: string, amount: float}
     */
    private function maybeIn(Collection $over, string $date, float $amount): ?array
    {
        $near = $over->filter(fn ($f) => $f['difference'] >= $amount / 2 && $this->apart($f['entry_dates'][0], $date) <= self::CLOSE_BY)
            ->sortBy(fn ($f) => $this->apart($f['entry_dates'][0], $date))->first();

        return $near === null ? null : ['date' => $near['entry_dates'][0], 'amount' => $near['difference']];
    }

    /**
     * Days the rider was present, handed nothing in, and the DMS was never read
     * for anybody. There is nothing to fill in until the office reads them.
     *
     * @return list<string>
     */
    private function workedAndNeverRead(string $from, string $to, Collection $parcels, Collection $entries): array
    {
        $read = $this->readWithTheirDay()->whereDateFrom('assigned_date', $from)->whereDateUpTo('assigned_date', $to)
            ->distinct()->pluck('assigned_date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString());
        $known = $read->concat($entries->pluck('date'))->concat($parcels->map(fn ($p) => $p->assigned_date->toDateString()));

        return Attendance::where('company_id', $this->staff->company_id)->where('staff_id', $this->staff->id)
            ->whereDateFrom('date', $from)->whereDateUpTo('date', $to)
            ->whereIn('status', ['present', 'half_day'])->get()->toBase()
            ->map(fn ($a) => CarbonImmutable::parse($a->date)->toDateString())->unique()->diff($known)->values()->all();
    }

    /** The rows that come with a day's own reading: cash, cancelled and paid online. */
    private function readWithTheirDay()
    {
        return DmsRiderAssignment::where('company_id', $this->staff->company_id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhereIn('cod_group', [RiderCodGroup::CASH, ...RiderCodGroup::DAY_GROUPS]));
    }

    /** The moment a day is over on the company's clock, as it is stored. */
    private function end(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, $this->staff->company->timezoneName())->addDay()->utc();
    }

    private function shift(string $date, int $days): string
    {
        return CarbonImmutable::parse($date)->addDays($days)->toDateString();
    }

    private function apart(string $a, string $b): int
    {
        return (int) abs(CarbonImmutable::parse($a)->diffInDays(CarbonImmutable::parse($b)));
    }
}

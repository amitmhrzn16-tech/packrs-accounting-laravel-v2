<?php

namespace App\Services\Dms\Forecast;

use App\Models\Attendance;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\LeaveRequest;
use App\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * How many riders will be out on a coming day.
 *
 * Who was out on a past day is read from what each rider handed in, from the
 * parcels the DMS shows as theirs, and from HR: checked in, or their finger on
 * the office device. Any one of them will do, since none has everybody. So a
 * coming Sunday gets the riders of the last Sundays, less those HR says are
 * away: on approved leave, on their own day off, or marked absent that day.
 */
final class RiderSupply
{
    /** Weeks looked back. */
    private const WEEKS = 8;

    /** One parcel dropped on the way home is not a day's work. */
    private const A_DAYS_WORK = 5;

    /**
     * @param  array<int, float>  $usual  weekday => riders out, the middle of the last weeks
     * @param  array<int, array<string, float>>  $chance  weekday => rider => how often they were out
     * @param  list<array{staff_id: string, from: string, to: string, half: bool}>  $leave
     * @param  array<int, list<string>>  $off  weekday => riders whose own day off it is
     * @param  float|null  $each  parcels a rider usually gets on a day
     */
    private function __construct(
        private readonly array $usual, private readonly array $chance, private readonly array $leave, private readonly array $off, public readonly ?float $each,
    ) {}

    /** @param array<string, int> $toRiders day => parcels set ready for valley riders */
    public static function forCompany(string $companyId, string $today, FestivalCalendar $calendar, array $toRiders = []): self
    {
        // Yesterday's cash is handed in today, so yesterday is not all there yet.
        $until = FestivalCalendar::add($today, -1);
        $from = CarbonImmutable::parse($today)->subWeeks(self::WEEKS)->toDateString();
        $gone = Staff::where('company_id', $companyId)->where(fn ($q) => $q->where('is_active', false)->orWhere('left_on', '<', $today))->pluck('id')->flip();

        $parcels = [];
        foreach (DailyCollection::where('company_id', $companyId)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)->where('date', '<', $until)->get(['staff_id', 'date', 'total_parcels']) as $c) {
            $day = $c->date->toDateString();
            $parcels[$day][$c->staff_id] = ($parcels[$day][$c->staff_id] ?? 0) + (int) $c->total_parcels;
        }
        $delivered = DmsRiderAssignment::where('company_id', $companyId)->where('is_delivered', true)->whereNotNull('staff_id')
            ->whereDateFrom('delivery_date', $from)->where('delivery_date', '<', $until)
            ->groupBy('staff_id', 'delivery_date')->selectRaw('staff_id, delivery_date, count(*) as parcels')->toBase()->get();
        foreach ($delivered as $d) {
            $day = substr((string) $d->delivery_date, 0, 10);
            $parcels[$day][$d->staff_id] = max($parcels[$day][$d->staff_id] ?? 0, (int) $d->parcels);
        }
        foreach (self::cameIn($companyId, $from, $until) as [$id, $day]) {
            $parcels[$day][$id] = max($parcels[$day][$id] ?? 0, self::A_DAYS_WORK);
        }

        $counts = $times = $each = [];
        foreach ($parcels as $day => $riders) {
            if (! $calendar->isPlain($day)) {
                continue;
            }
            $w = FestivalCalendar::weekday($day);
            $out = array_keys(array_filter($riders, fn ($n) => $n >= self::A_DAYS_WORK));
            $counts[$w][] = count(array_filter($out, fn ($id) => ! isset($gone[$id])));
            if ($out !== [] && ($toRiders[$day] ?? 0) > 0) {
                $each[] = $toRiders[$day] / count($out);
            }
            foreach ($out as $id) {
                $times[$w][$id] = ($times[$w][$id] ?? 0) + 1;
            }
        }
        $chance = [];
        foreach ($times as $w => $riders) {
            $chance[$w] = array_map(fn ($n) => $n / count($counts[$w]), $riders);
        }

        $leave = LeaveRequest::where('company_id', $companyId)->where('status', 'approved')->whereDateFrom('end_date', $today)
            ->get(['staff_id', 'start_date', 'end_date', 'is_half_day'])
            ->map(fn ($l) => ['staff_id' => (string) $l->staff_id, 'from' => $l->start_date->toDateString(),
                'to' => $l->end_date->toDateString(), 'half' => (bool) $l->is_half_day])->values()->all();

        // Marked away for a day still to come, or today, without a leave request.
        $marked = Attendance::where('company_id', $companyId)->whereDateFrom('date', $today)->whereIn('status', ['absent', 'leave'])
            ->whereNull('checked_in_at')->get(['staff_id', 'date']);
        foreach ($marked as $m) {
            $leave[] = ['staff_id' => (string) $m->staff_id, 'from' => $m->date->toDateString(), 'to' => $m->date->toDateString(), 'half' => false];
        }

        $off = [];
        foreach (self::riders($companyId)->where('is_active', true)->whereNotNull('weekly_off_days')->get(['id', 'weekly_off_days']) as $r) {
            foreach (is_array($r->weekly_off_days) ? $r->weekly_off_days : [] as $iso) {
                // Theirs are Monday 1 to Sunday 7. Ours are Sunday 0 to Saturday 6.
                $off[(int) $iso % 7][] = (string) $r->id;
            }
        }

        return new self(array_map(ParcelForecaster::median(...), $counts), $chance, $leave, $off, $each === [] ? null : ParcelForecaster::median($each));
    }

    /** @return array{riders: ?int, on_leave: int, day_off: int} riders null when nothing says who works that weekday */
    public function on(string $day): array
    {
        $w = FestivalCalendar::weekday($day);
        $dayOff = $this->off[$w] ?? [];
        if (! isset($this->usual[$w])) {
            return ['riders' => null, 'on_leave' => 0, 'day_off' => count($dayOff)];
        }

        $missing = 0.0;
        $away = array_fill_keys($dayOff, true);
        foreach ($dayOff as $id) {
            $missing += $this->chance[$w][$id] ?? 0;
        }
        $onLeave = 0;
        foreach ($this->leave as $l) {
            if ($day >= $l['from'] && $day <= $l['to'] && isset($this->chance[$w][$l['staff_id']]) && ! isset($away[$l['staff_id']])) {
                $away[$l['staff_id']] = true;
                $onLeave++;
                $missing += $this->chance[$w][$l['staff_id']] * ($l['half'] ? 0.5 : 1);
            }
        }

        return ['riders' => max(0, (int) round($this->usual[$w] - $missing)), 'on_leave' => $onLeave, 'day_off' => count($dayOff)];
    }

    /** Riders HR has as in on one day. */
    public static function checkedIn(string $companyId, string $day): int
    {
        return count(self::cameIn($companyId, $day, FestivalCalendar::add($day, 1)));
    }

    /** @return list<array{0: string, 1: string}> rider and day, for the days from one up to before another */
    private static function cameIn(string $companyId, string $from, string $until): array
    {
        return Attendance::where('company_id', $companyId)->whereIn('staff_id', self::riders($companyId)->select('id'))
            ->whereIn('status', ['present', 'half_day'])->whereDateFrom('date', $from)->where('date', '<', $until)
            ->get(['staff_id', 'date'])->map(fn ($a) => [(string) $a->staff_id, $a->date->toDateString()])->all();
    }

    private static function riders(string $companyId)
    {
        return Staff::where('company_id', $companyId)->whereRaw('lower(position) like ?', ['%rider%']);
    }
}

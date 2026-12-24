<?php

namespace App\Services\Dms\Forecast;

use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\LeaveRequest;
use App\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * How many riders will be out on a coming day.
 *
 * Attendance does not say it: riders seldom check in. Who delivered does, from
 * what each handed in and from the parcels the DMS shows as theirs. So a coming
 * Sunday gets the riders of the last Sundays, less those on approved leave.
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
     */
    private function __construct(private readonly array $usual, private readonly array $chance, private readonly array $leave, public readonly int $days) {}

    public static function forCompany(string $companyId, string $today, FestivalCalendar $calendar): self
    {
        $from = CarbonImmutable::parse($today)->subWeeks(self::WEEKS)->toDateString();
        $gone = Staff::where('company_id', $companyId)->where(fn ($q) => $q->where('is_active', false)->orWhere('left_on', '<', $today))->pluck('id')->flip();

        $parcels = [];
        foreach (DailyCollection::where('company_id', $companyId)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)->where('date', '<', $today)->get(['staff_id', 'date', 'total_parcels']) as $c) {
            $day = $c->date->toDateString();
            $parcels[$day][$c->staff_id] = ($parcels[$day][$c->staff_id] ?? 0) + (int) $c->total_parcels;
        }
        $delivered = DmsRiderAssignment::where('company_id', $companyId)->where('is_delivered', true)->whereNotNull('staff_id')
            ->whereDateFrom('delivery_date', $from)->where('delivery_date', '<', $today)
            ->groupBy('staff_id', 'delivery_date')->selectRaw('staff_id, delivery_date, count(*) as parcels')->toBase()->get();
        foreach ($delivered as $d) {
            $day = substr((string) $d->delivery_date, 0, 10);
            $parcels[$day][$d->staff_id] = max($parcels[$day][$d->staff_id] ?? 0, (int) $d->parcels);
        }

        $counts = $times = [];
        foreach ($parcels as $day => $riders) {
            if (! $calendar->isPlain($day)) {
                continue;
            }
            $w = FestivalCalendar::weekday($day);
            $out = array_keys(array_filter($riders, fn ($n) => $n >= self::A_DAYS_WORK));
            $counts[$w][] = count(array_filter($out, fn ($id) => ! isset($gone[$id])));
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
                'to' => $l->end_date->toDateString(), 'half' => (bool) $l->is_half_day])->all();

        return new self(array_map(ParcelForecaster::median(...), $counts), $chance, $leave, count($parcels));
    }

    /** @return array{riders: ?int, on_leave: int} riders null when nothing says who works that weekday */
    public function on(string $day): array
    {
        $w = FestivalCalendar::weekday($day);
        if (! isset($this->usual[$w])) {
            return ['riders' => null, 'on_leave' => 0];
        }

        $missing = 0.0;
        $away = [];
        foreach ($this->leave as $l) {
            if ($day >= $l['from'] && $day <= $l['to'] && isset($this->chance[$w][$l['staff_id']]) && ! isset($away[$l['staff_id']])) {
                $away[$l['staff_id']] = true;
                $missing += $this->chance[$w][$l['staff_id']] * ($l['half'] ? 0.5 : 1);
            }
        }

        return ['riders' => max(0, (int) round($this->usual[$w] - $missing)), 'on_leave' => count($away)];
    }
}

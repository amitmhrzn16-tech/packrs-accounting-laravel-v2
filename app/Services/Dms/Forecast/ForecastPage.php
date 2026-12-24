<?php

namespace App\Services\Dms\Forecast;

use App\Models\Company;
use App\Models\ParcelForecastSetting;
use App\Models\ParcelSortingSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The Busy Days page: the coming days, the riders for them, and how far to trust it. */
final class ForecastPage
{
    /** Days shown ahead. */
    public const AHEAD = 56;

    /** Too little to know a week by. */
    private const ENOUGH_DAYS = 60;

    /** @return array<string, mixed> */
    public static function forCompany(Company $company): array
    {
        $today = $company->now()->toDateString();
        $setting = ParcelForecastSetting::for($company->id);
        $counts = DB::table('dms_day_counts')->where('company_id', $company->id)
            ->selectRaw('count(*) as days, min(day) as first_day, max(day) as last_day, max(read_at) as read_at')->first();

        $page = [
            'enabled' => $setting->enabled, 'note' => $setting->note, 'today' => $today,
            'days_read' => (int) $counts->days, 'of_days' => ForecastReader::DAYS,
            'read_from' => $counts->first_day === null ? null : substr((string) $counts->first_day, 0, 10),
            'per_rider' => ParcelSortingSetting::for($company->id)->max_per_rider,
        ];
        if ($page['days_read'] < self::ENOUGH_DAYS) {
            return $page + ['days' => [], 'past' => [], 'festivals' => [], 'trust' => null, 'calendar_until' => config('nepali_festivals.known_until')];
        }

        // A year of the past is worked through for the test. Once an hour is
        // as often as the counts change.
        $worked = Cache::remember("parcel-forecast:{$company->id}:{$today}:{$counts->read_at}:{$counts->days}", 3600,
            fn () => self::work($company->id, $today));

        $supply = RiderSupply::forCompany($company->id, $today, self::calendar());
        $worked['days'] = array_map(function (array $d) use ($supply, $page) {
            $riders = $supply->on($d['day']);
            $needed = (int) ceil($d['to_riders'] / max(1, $page['per_rider']));

            return $d + [
                'needed' => $needed, 'needed_high' => (int) ceil($d['to_riders_high'] / max(1, $page['per_rider'])),
                'riders' => $riders['riders'], 'on_leave' => $riders['on_leave'],
                'short' => $riders['riders'] === null ? null : max(0, $needed - $riders['riders']),
            ];
        }, $worked['days']);

        return $page + $worked;
    }

    public static function calendar(): FestivalCalendar
    {
        return new FestivalCalendar(config('nepali_festivals'));
    }

    /** @return array<string, mixed> */
    private static function work(string $companyId, string $today): array
    {
        $rows = DB::table('dms_day_counts')->where('company_id', $companyId)->orderBy('day')->get(['day', 'booked', 'to_riders']);
        $booked = $toRiders = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->day, 0, 10);
            $booked[$day] = (int) $r->booked;
            $toRiders[$day] = (int) $r->to_riders;
        }

        $calendar = self::calendar();
        $test = ForecastTest::run($booked, $calendar, $today);
        $riderDays = array_column((new ParcelForecaster($toRiders, $calendar))->from($today, self::AHEAD), 'expected', 'day');

        $days = [];
        foreach ((new ParcelForecaster($booked, $calendar))->from($today, self::AHEAD) as $i => $f) {
            $near = $calendar->near($f['day'])[0] ?? null;
            [$low, $high] = $test->range($f['expected'], $i, $near['moves'] ?? false);
            $out = $riderDays[$f['day']] ?? 0.0;
            $days[] = [
                'day' => $f['day'],
                'expected' => (int) round($f['expected']), 'low' => (int) floor($low), 'high' => (int) ceil($high),
                'to_riders' => (int) round($out),
                'to_riders_high' => (int) ceil($f['expected'] > 0 ? $out * $high / $f['expected'] : $out),
                'on' => $calendar->on($f['day']),
                // What moved it off an ordinary day of that weekday, and how many years say so.
                'festival' => $f['festival'] === null ? null : $calendar->name($f['festival']),
                'change' => round($f['factor'] - 1, 2), 'years' => $f['years'],
            ];
        }

        $past = [];
        for ($i = 28; $i >= 1; $i--) {
            $day = FestivalCalendar::add($today, -$i);
            if (isset($booked[$day])) {
                $past[] = ['day' => $day, 'booked' => $booked[$day]];
            }
        }

        return [
            'days' => $days, 'past' => $past, 'today_so_far' => $booked[$today] ?? null,
            'trust' => ['week' => $test->score(0, 6), 'month' => $test->score(7, 27), 'later' => $test->score(28, 55), 'festivals' => $test->score(0, 27, true)],
            'calendar_until' => $calendar->knownUntil,
        ];
    }
}

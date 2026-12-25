<?php

namespace App\Services\Dms\Forecast;

use App\Models\Company;
use App\Models\ParcelForecastSetting;
use App\Models\ParcelSortingSetting;
use Carbon\CarbonImmutable;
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

        $supply = RiderSupply::forCompany($company->id, $today, self::calendar(), $worked['to_riders']);
        unset($worked['to_riders']);
        $worked['days'] = array_map(function (array $d) use ($supply, $page) {
            $riders = $supply->on($d['day']);
            $needed = (int) ceil($d['to_riders'] / max(1, $page['per_rider']));

            return $d + [
                'needed' => $needed, 'needed_high' => (int) ceil($d['to_riders_high'] / max(1, $page['per_rider'])),
                'riders' => $riders['riders'], 'on_leave' => $riders['on_leave'], 'day_off' => $riders['day_off'],
                'short' => $riders['riders'] === null ? null : max(0, $needed - $riders['riders']),
            ];
        }, $worked['days']);

        return $page + ['each' => $supply->each === null ? null : (int) round($supply->each)] + $worked;
    }

    /** At least this much over an ordinary day of that weekday is a busy one. */
    private const BUSY = 0.2;

    /**
     * The day's prediction in short, for the morning message: today, tomorrow,
     * the next busy day, and yesterday beside what came. Counts only.
     *
     * @return array<string, mixed>
     */
    public static function daily(Company $company): array
    {
        $page = self::forCompany($company);
        $today = $page['today'];
        $yesterday = FestivalCalendar::add($today, -1);
        $out = [
            'date' => $today, 'worked_out_at' => $company->now()->format('Y-m-d H:i'), 'reading_switched_on' => $page['enabled'],
            'days_read' => $page['days_read'], 'last_problem' => $page['note'],
            'yesterday_read_whole' => self::readWhole($company, $yesterday),
        ];
        if ($page['days'] === []) {
            return ['ready' => false, 'why' => $page['enabled'] ? 'Too few past days have been read. They are read between 9 PM and 6 AM.'
                : 'Nobody has pressed Start reading the DMS on Busy Days.'] + $out;
        }

        $days = array_map(fn (array $d) => self::short($d, $page['each']), $page['days']);
        $busy = fn (array $d) => ($d['riders_short'] ?? 0) > 0 || $d['against_an_ordinary_day'] >= self::BUSY;

        return ['ready' => true] + $out + [
            'parcels_a_rider' => ['limit' => $page['per_rider'], 'usual' => $page['each']],
            'today' => $days[0] + ['booked_so_far' => $page['today_so_far'], 'riders_checked_in' => RiderSupply::checkedIn($company->id, $today)],
            'tomorrow' => $days[1],
            'next_busy_day' => array_values(array_filter(array_slice($days, 2), $busy))[0] ?? null,
            'yesterday' => $page['yesterday'] === null ? null
                : $page['yesterday'] + ['riders_checked_in' => RiderSupply::checkedIn($company->id, $yesterday)],
            'next_two_weeks' => array_slice($days, 0, 14),
            'busiest_hours' => DispatchHours::busiest($company),
            'off_by_in_the_past_year' => ['up_to_a_week_ahead' => $page['trust']['week']['miss'], 'a_plain_average' => $page['trust']['week']['simple_miss']],
            'festivals_known_until' => $page['calendar_until'],
        ];
    }

    /** One coming day, in words a reader of the message needs no key for. */
    private static function short(array $d, ?int $each): array
    {
        return [
            'date' => $d['day'], 'weekday' => date('l', strtotime($d['day'])),
            'festivals' => array_map(fn ($f) => "{$f['name']} ({$f['nepali']})", $d['on']),
            'parcels' => $d['expected'], 'parcels_low' => $d['low'], 'parcels_high' => $d['high'],
            'valley' => $d['to_riders'], 'outside' => max(0, $d['expected'] - $d['to_riders']),
            'riders_needed' => $d['needed'], 'riders_expected' => $d['riders'], 'riders_short' => $d['short'],
            'riders_on_leave' => $d['on_leave'], 'riders_day_off' => $d['day_off'],
            'parcels_each_if_all_come' => ($d['riders'] ?? 0) > 0 ? (int) round($d['to_riders'] / $d['riders']) : null,
            'against_an_ordinary_day' => $d['change'],
        ];
    }

    /** Whether a day was read after it was over, so its count is the last word. */
    private static function readWhole(Company $company, string $day): bool
    {
        $at = DB::table('dms_day_counts')->where('company_id', $company->id)->where('day', $day)->value('read_at');

        return $at !== null && CarbonImmutable::parse($at, 'UTC')->setTimezone($company->timezoneName())->toDateString() > $day;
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

        // What yesterday morning's answer was: nothing of yesterday is known to it.
        $before = FestivalCalendar::add($today, -1);
        $said = isset($booked[$before]) ? ((new ParcelForecaster($booked, $calendar))->from($before, 1)[0] ?? null) : null;
        if ($said !== null) {
            [$low, $high] = $test->range($said['expected'], 0, $calendar->near($before)[0]['moves'] ?? false);
            $said = ['date' => $before, 'parcels' => (int) round($said['expected']), 'parcels_low' => (int) floor($low),
                'parcels_high' => (int) ceil($high), 'came' => $booked[$before], 'came_for_valley_riders' => $toRiders[$before]];
        }

        return [
            'yesterday' => $said, 'to_riders' => $toRiders,
            'days' => $days, 'past' => $past, 'today_so_far' => $booked[$today] ?? null,
            'trust' => ['week' => $test->score(0, 6), 'month' => $test->score(7, 27), 'later' => $test->score(28, 55), 'festivals' => $test->score(0, 27, true)],
            'calendar_until' => $calendar->knownUntil,
        ];
    }
}

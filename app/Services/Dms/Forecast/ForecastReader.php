<?php

namespace App\Services\Dms\Forecast;

use App\Models\DeliveryArea;
use App\Models\DmsStatusReport;
use App\Models\DmsSyncConfig;
use App\Models\ParcelForecastSetting;
use App\Services\Dms\Sorting\PlaceFinder;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads what the forecast learns from: how many parcels each past day had, and
 * at what hours a night's sample of them moved.
 *
 * A day's count is one small answer from the DMS, about two seconds, so three
 * years take under an hour. They are read at night, newest first. By day only
 * yesterday and today are read again, once an hour.
 */
class ForecastReader
{
    /** Three Dashains and Tihars, and the weeks before the first. */
    public const DAYS = 1200;

    /** Parcels a night whose hours are read, a page each. */
    public const SAMPLE = 80;

    /** Booked this long ago, a parcel has had time to be delivered. */
    private const SAMPLE_AGE = 3;

    private const FROM = '21:00';

    private const UNTIL = '06:00';

    /** Then the next five-minute run carries on. */
    private const WORK_SECONDS = 240;

    /** The panel's words for the steps we count, as StatusReportParser::key writes them. */
    public const STEPS = [
        'receive' => 'received', 'ready to deliver' => 'given', 'delivered' => 'delivered',
    ];

    public function __construct(private readonly StatusReportReader $reader) {}

    /** @return list<string> what was read, a line for each company */
    public function work(CarbonImmutable $now): array
    {
        $done = [];
        $stopAt = microtime(true) + self::WORK_SECONDS;

        foreach (ParcelForecastSetting::with('company')->where('enabled', true)->get() as $setting) {
            $local = $now->setTimezone($setting->company->timezoneName());
            $time = $local->format('H:i');
            $night = $time >= self::FROM || $time < self::UNTIL;
            $days = 0;

            try {
                foreach ($this->daysToRead($setting->company_id, $local, $night) as $day) {
                    if (microtime(true) > $stopAt) {
                        break;
                    }
                    $this->count($setting->company_id, $day, $now);
                    $days++;
                }
                if ($days === 0 && $night && $this->sample($setting->company_id, $local)) {
                    $done[] = 'The hours of a day read.';
                }
                $setting->update(['note' => null]);
            } catch (\Throwable $e) {
                Log::warning('Reading parcels for the forecast failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
                $setting->update(['note' => mb_substr($e->getMessage(), 0, 500)]);
            }
            if ($days > 0) {
                $done[] = "{$days} days counted.";
            }
        }

        return $done;
    }

    /** @return list<CarbonImmutable> the newest first */
    private function daysToRead(string $companyId, CarbonImmutable $local, bool $night): array
    {
        $read = DB::table('dms_day_counts')->where('company_id', $companyId)->pluck('read_at', 'day')
            ->mapWithKeys(fn ($at, $day) => [substr((string) $day, 0, 10) => CarbonImmutable::parse($at, 'UTC')]);
        $today = $local->startOfDay();

        $todo = [];
        for ($i = 0; $i <= ($night ? self::DAYS : 1); $i++) {
            $day = $today->subDays($i);
            $at = $read[$day->toDateString()] ?? null;
            // A day is not over until it is: read again each hour, and once after.
            $stale = $at !== null && $at->lt($day->addDay()) && $at->lt($local->subMinutes(55));
            if ($at === null || $stale) {
                $todo[] = $day;
            }
        }

        return $todo;
    }

    private function count(string $companyId, CarbonImmutable $day, CarbonImmutable $now): void
    {
        DB::table('dms_day_counts')->upsert(
            [['company_id' => $companyId, 'day' => $day->toDateString(), 'read_at' => $now->utc()->toDateTimeString()]
                + $this->reader->dayCounts($this->config($companyId), $day)],
            ['company_id', 'day'], ['booked', 'to_riders', 'read_at'],
        );
    }

    /** The hours of one day's parcels, once a night. */
    private function sample(string $companyId, CarbonImmutable $local): bool
    {
        // The night runs past midnight; it is one night all the same.
        $day = $local->subHours(6)->startOfDay()->subDays(self::SAMPLE_AGE);
        $table = fn () => DB::table('dispatch_hour_counts')->where('company_id', $companyId)->where('day', $day->toDateString());
        if ($table()->exists()) {
            return false;
        }

        $packages = $this->reader->bookedOn($this->config($companyId), $day);
        shuffle($packages);
        $packages = array_slice($packages, 0, self::SAMPLE);
        $logs = $this->reader->logs($packages);
        $finder = PlaceFinder::forAreas(DeliveryArea::where('company_id', $companyId)->get(['places']));

        $counts = [];
        foreach ($packages as $p) {
            $place = $finder->find($p->address) ?? '';
            foreach (self::hours($logs[$p->tracking] ?? []) as $step => $hour) {
                $key = "{$step}|{$hour}|{$place}";
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $rows = [['company_id' => $companyId, 'day' => $day->toDateString(), 'step' => '', 'hour' => 0, 'place' => '', 'parcels' => count($logs)]];
        foreach ($counts as $key => $n) {
            [$step, $hour, $place] = explode('|', $key, 3);
            $rows[] = ['company_id' => $companyId, 'day' => $day->toDateString(), 'step' => $step, 'hour' => (int) $hour, 'place' => $place, 'parcels' => $n];
        }
        DB::table('dispatch_hour_counts')->insert($rows);

        return true;
    }

    /**
     * The hour each step was first reached. The log is newest first.
     *
     * @param  list<array{status: string, at: string}>  $log
     * @return array<string, int>
     */
    public static function hours(array $log): array
    {
        $hours = [];
        foreach ($log as $entry) {
            $step = self::STEPS[StatusReportParser::key($entry['status'])] ?? null;
            $at = strtotime($entry['at'].' UTC');
            if ($step !== null && $at !== false) {
                $hours[$step] = (int) gmdate('G', $at);
            }
        }

        return $hours;
    }

    private function config(string $companyId): DmsSyncConfig
    {
        return (new DmsStatusReport(['company_id' => $companyId]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');
    }
}

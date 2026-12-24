<?php

namespace App\Services\Dms\Sorting;

use App\Models\DeliveryArea;
use App\Models\DmsStatusReport;
use App\Models\ParcelSortingSetting;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Counts a year of parcels by place, a few days at a time, at night.
 *
 * The DMS lists about 330 parcels for a day and takes a minute or so over it,
 * so a year is a night or two. The office is not using the panel then.
 */
class PlaceCounter
{
    public const DAYS = 365;

    private const FROM = '21:00';

    private const UNTIL = '06:00';

    /** Then the next five-minute run carries on. */
    private const WORK_SECONDS = 240;

    public function __construct(private readonly StatusReportReader $reader) {}

    /** @return list<string> what was done, a line for each company */
    public function work(CarbonImmutable $now): array
    {
        $done = [];
        $stopAt = microtime(true) + self::WORK_SECONDS;

        foreach (ParcelSortingSetting::with('company')->where('count_year', true)->get() as $setting) {
            $local = $now->setTimezone($setting->company->timezoneName());
            $time = $local->format('H:i');
            if ($time >= self::UNTIL && $time < self::FROM) {
                continue;
            }

            $days = 0;
            try {
                foreach ($this->missing($setting->company_id, $local) as $day) {
                    if (microtime(true) > $stopAt) {
                        break;
                    }
                    $this->count($setting->company_id, $day);
                    $days++;
                }
                $setting->update(['count_note' => null]);
            } catch (\Throwable $e) {
                Log::warning('Counting parcels by place failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
                $setting->update(['count_note' => mb_substr($e->getMessage(), 0, 500)]);
            }
            if ($days > 0) {
                $done[] = "{$days} days counted.";
            }
        }

        return $done;
    }

    /** Days of the last year not counted yet, the newest first. @return list<CarbonImmutable> */
    private function missing(string $companyId, CarbonImmutable $local): array
    {
        $have = DB::table('delivery_place_days')->where('company_id', $companyId)->where('place', '')
            ->pluck('day')->map(fn ($d) => substr((string) $d, 0, 10))->flip();

        $missing = [];
        for ($i = 1; $i <= self::DAYS; $i++) {
            $day = $local->startOfDay()->subDays($i);
            if (! isset($have[$day->toDateString()])) {
                $missing[] = $day;
            }
        }

        return $missing;
    }

    private function count(string $companyId, CarbonImmutable $day): void
    {
        $config = (new DmsStatusReport(['company_id' => $companyId]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');
        $packages = $this->reader->bookedOn($config, $day);
        $finder = PlaceFinder::forAreas(DeliveryArea::where('company_id', $companyId)->get(['places']));

        $rows = ['' => [0, 0.0]];
        foreach ($packages as $p) {
            $place = $finder->find($p->address) ?? '';
            $rows[$place] ??= [0, 0.0];
            $rows[$place][0]++;
            $rows[$place][1] += self::amount($p);
        }

        DB::transaction(function () use ($companyId, $day, $rows) {
            DB::table('delivery_place_days')->where('company_id', $companyId)->where('day', $day->toDateString())->delete();
            DB::table('delivery_place_days')->insert(array_map(fn ($place, $r) => [
                'company_id' => $companyId, 'day' => $day->toDateString(), 'place' => (string) $place,
                'parcels' => $r[0], 'amount' => round($r[1], 2),
            ], array_keys($rows), $rows));
        });
    }

    private static function amount(StatusReportPackage $p): float
    {
        return preg_match('/\d[\d,]*(\.\d+)?/', $p->amount, $n) ? (float) str_replace(',', '', $n[0]) : 0.0;
    }
}

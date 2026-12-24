<?php

namespace App\Services\Dms\Sorting;

use App\Models\DmsStatusReport;
use App\Models\DmsSyncConfig;
use App\Models\ParcelSortingSetting;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderStaffMatcher;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads past inside-valley parcels, rider by rider, for the sorter to learn from.
 *
 * The DMS list names no rider, but can be searched by one. Two months are
 * about an hour of reading, done a rider and half a month at a time, at night.
 */
class RiderLessons
{
    private const FROM = '21:00';

    private const UNTIL = '06:00';

    /** Then the next five-minute run carries on. */
    private const WORK_SECONDS = 240;

    /** Handed over to the receiver, however it was paid. */
    private const DELIVERED = [RiderCodGroup::CASH, RiderCodGroup::ONLINE_PAY, RiderCodGroup::ONLINE_PAY_VENDOR];

    public function __construct(private readonly StatusReportReader $reader) {}

    /** @return list<string> what was read, a line for each company */
    public function work(CarbonImmutable $now): array
    {
        $done = [];
        $stopAt = microtime(true) + self::WORK_SECONDS;

        foreach (ParcelSortingSetting::with('company')->whereNotNull('learn_from')->get() as $setting) {
            $local = $now->setTimezone($setting->company->timezoneName());
            $time = $local->format('H:i');
            if ($time >= self::UNTIL && $time < self::FROM) {
                continue;
            }
            $this->forget($setting->company_id, $local);

            try {
                if ($read = $this->read($setting, $local, $stopAt)) {
                    $done[] = "{$read} parts of past parcels read.";
                }
            } catch (\Throwable $e) {
                Log::warning('Reading past rider parcels failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
                $setting->update(['learn_note' => mb_substr('Stopped, and tries again: '.$e->getMessage(), 0, 500)]);
            }
        }

        return $done;
    }

    /** @return array{parcels: int, riders: int, from: ?string, to: ?string} */
    public static function known(string $companyId): array
    {
        $row = DB::table('rider_lessons')->where('company_id', $companyId)
            ->selectRaw('count(*) as parcels, count(distinct staff_id) as riders, min(day) as first_day, max(day) as last_day')->first();

        return [
            'parcels' => (int) $row->parcels, 'riders' => (int) $row->riders,
            'from' => $row->first_day ? substr((string) $row->first_day, 0, 10) : null,
            'to' => $row->last_day ? substr((string) $row->last_day, 0, 10) : null,
        ];
    }

    private function read(ParcelSortingSetting $setting, CarbonImmutable $local, float $stopAt): int
    {
        $company = (string) $setting->company_id;
        $parts = self::parts($setting->learn_from->toDateString(), $setting->learn_to->toDateString());
        $have = DB::table('rider_lesson_reads')->where('company_id', $company)->get()
            ->mapWithKeys(fn ($r) => [self::key($r->dms_rider, substr((string) $r->from_date, 0, 10), substr((string) $r->to_date, 0, 10)) => true]);

        // Everything read: nothing is asked of the DMS, not even who its riders are.
        if ($setting->learn_note === self::finished($setting)) {
            return 0;
        }

        $config = (new DmsStatusReport(['company_id' => $company]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');
        $staff = RiderStaffMatcher::forCompany($company);
        $riders = array_filter(array_map(
            fn (string $name) => $staff->staffIdFor($name), $this->reader->riders($config, $local),
        ));

        $todo = [];
        // The newest first: they count the most.
        foreach (array_reverse($parts) as [$from, $to]) {
            foreach ($riders as $dmsRider => $staffId) {
                if (! isset($have[self::key((string) $dmsRider, $from, $to)])) {
                    $todo[] = [(string) $dmsRider, $staffId, $from, $to];
                }
            }
        }

        $read = 0;
        foreach ($todo as $part) {
            if (microtime(true) > $stopAt) {
                break;
            }
            $this->keep($config, $company, $part, $local);
            $read++;
        }

        $left = count($todo) - $read;
        $setting->update(['learn_note' => $left === 0 ? self::finished($setting) : "{$left} parts still to read, at night."]);

        return $read;
    }

    /** @param array{0: string, 1: string, 2: string, 3: string} $part */
    private function keep(DmsSyncConfig $config, string $company, array $part, CarbonImmutable $local): void
    {
        [$dmsRider, $staffId, $from, $to] = $part;
        $zone = $local->getTimezone();
        $parcels = $this->reader->takenBy($config, $dmsRider, new CarbonImmutable($from, $zone), new CarbonImmutable($to, $zone));

        $rows = [];
        foreach ($parcels as $p) {
            if (trim($p->address) === '' || $p->createdAt === null
                || ! in_array(RiderCodGroup::forStatus($p->status), self::DELIVERED, true)) {
                continue;
            }
            $rows[$p->tracking] = [
                'company_id' => $company, 'tracking' => $p->tracking, 'staff_id' => $staffId,
                'address' => mb_substr($p->address, 0, 500), 'day' => $p->createdAt->format('Y-m-d'),
            ];
        }

        DB::transaction(function () use ($company, $dmsRider, $from, $to, $rows) {
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                DB::table('rider_lessons')->upsert($chunk, ['company_id', 'tracking'], ['staff_id', 'address', 'day']);
            }
            DB::table('rider_lesson_reads')->insert([
                'company_id' => $company, 'dms_rider' => $dmsRider, 'from_date' => $from, 'to_date' => $to,
            ]);
        });
    }

    /** Too old to be learned from, so there is no reason to hold the address. */
    private function forget(string $companyId, CarbonImmutable $local): void
    {
        DB::table('rider_lessons')->where('company_id', $companyId)
            ->where('day', '<', $local->subDays(AreaHistory::DAYS)->toDateString())->delete();
    }

    /**
     * The days in half months, so that asking again later reads only what is new.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function parts(string $from, string $to): array
    {
        $parts = [];
        $day = CarbonImmutable::parse($from);
        $last = CarbonImmutable::parse($to);
        while ($day->lte($last)) {
            $end = $day->day <= 15 ? $day->setDay(15) : $day->endOfMonth()->startOfDay();
            $end = $end->min($last);
            $parts[] = [$day->toDateString(), $end->toDateString()];
            $day = $end->addDay();
        }

        return $parts;
    }

    private static function finished(ParcelSortingSetting $setting): string
    {
        return "Read: {$setting->learn_from->toDateString()} to {$setting->learn_to->toDateString()}.";
    }

    private static function key(string $dmsRider, string $from, string $to): string
    {
        return "{$dmsRider}|{$from}|{$to}";
    }
}

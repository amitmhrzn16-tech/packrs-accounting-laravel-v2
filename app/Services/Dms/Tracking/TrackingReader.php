<?php

namespace App\Services\Dms\Tracking;

use App\Models\DmsSyncConfig;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Services\Dms\LabelEntry\SameParcel;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportPageException;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\StatusReport\StatusReportReader;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Keeps tracked_parcels as fresh as the DMS allows, and only ever reads it.
 *
 * The DMS can list the parcels changed on one day, so each hour reads today:
 * a few pages, one at a time. The days before the link was made fill in a few
 * an hour, newest first.
 */
class TrackingReader
{
    /** How far back the first hours go. */
    private const BACK_DAYS = 21;

    private const BACK_DAYS_A_RUN = 3;

    /**
     * Parcels whose own page is opened in one run, one at a time. The rest wait
     * for the next hour and show the steps seen so far.
     */
    private const LOGS_A_RUN = 150;

    private const LOG_SECONDS = 600;

    /** A parcel nothing has happened to for this long is not worth showing. */
    private const KEEP_DAYS = 45;

    public function __construct(private readonly StatusReportReader $dms) {}

    /** @return int how many parcels were read */
    public function work(ParcelTrackingLink $link, CarbonImmutable $now): int
    {
        $config = DmsSyncConfig::where('company_id', $link->company_id)->first();
        if ($config === null || ! $config->sync_enabled || blank($config->dms_base_url)) {
            throw new RuntimeException('Set up DMS Sync first: the parcels are read with its login.');
        }

        $today = $now->startOfDay();
        $days = [$today];
        // What changed late last evening, after the last read of that day.
        if ($link->read_at && $link->read_at->setTimezone($now->getTimezone())->lt($today)) {
            $days[] = $today->subDay();
        }

        $read = 0;
        foreach ($days as $day) {
            $read += $this->readDay($link, $config, $day);
        }
        $link->forceFill(['read_at' => now(), 'problem' => null, 'read_back_to' => $link->read_back_to ?? $today])->save();

        $oldest = $today->subDays(self::BACK_DAYS)->format('Y-m-d');
        for ($i = 0; $i < self::BACK_DAYS_A_RUN && $link->read_back_to->format('Y-m-d') > $oldest; $i++) {
            $day = CarbonImmutable::parse($link->read_back_to->format('Y-m-d'), $now->getTimezone())->subDay();
            $read += $this->readDay($link, $config, $day);
            $link->forceFill(['read_back_to' => $day->format('Y-m-d')])->save();
        }

        TrackedParcel::where('company_id', $link->company_id)
            ->where('changed_on', '<', $today->subDays(self::KEEP_DAYS)->format('Y-m-d'))->delete();

        $this->readLogs($link->company_id, $today);

        return $read;
    }

    /**
     * When each step happened and why a parcel is late: only the parcel's own
     * page says. Open parcels first, then the newest changes.
     */
    private function readLogs(string $companyId, CarbonImmutable $today): void
    {
        $due = TrackedParcel::where('company_id', $companyId)->where('log_due', true)->whereNotNull('dms_id')
            ->orderByRaw("CASE WHEN status LIKE 'Delivered%' THEN 1 ELSE 0 END")->orderByDesc('changed_on')
            ->limit(self::LOGS_A_RUN * 2)->get()->unique('package_number')->take(self::LOGS_A_RUN);

        $parser = new StatusReportParser($today->getTimezone());
        $stop = microtime(true) + self::LOG_SECONDS;
        $failed = 0;
        foreach ($due as $p) {
            if (microtime(true) > $stop || $failed === 3) {
                break;
            }
            $steps = null;
            try {
                $log = $this->dms->logs([new StatusReportPackage($p->package_number, $p->status, url: '/dmsadmin/package/view/'.$p->dms_id)]);
                $steps = isset($log[$p->package_number]) ? Journey::fromLog($log[$p->package_number], $parser) : null;
                $failed = 0;
            } catch (StatusReportPageException $e) {
                // Not worth the hour's reading: the steps seen so far stand.
                $failed++;
                report($e);
            }

            $new = ['log_due' => false];
            if ($steps) {
                if (! ParcelStep::same(end($steps)['status'], $p->status)) {
                    $steps = Journey::add($steps, $p->status, $p->since?->format('Y-m-d'));
                }
                $new += [
                    'journey' => json_encode($steps),
                    'log_read_on' => $today->format('Y-m-d'),
                    'since' => end($steps)['at'] ? substr(end($steps)['at'], 0, 10) : null,
                ];
            }
            TrackedParcel::where('company_id', $companyId)->where('package_number', $p->package_number)->update($new);
        }
    }

    private function readDay(ParcelTrackingLink $link, DmsSyncConfig $config, CarbonImmutable $day): int
    {
        $parcels = $this->dms->changedOn($config, $day);
        foreach (array_chunk($parcels, 200) as $some) {
            $this->store($link->company_id, $some, $day->format('Y-m-d'));
        }

        return count($parcels);
    }

    /** @param StatusReportPackage[] $parcels */
    private function store(string $companyId, array $parcels, string $day): void
    {
        $parcels = collect($parcels)->keyBy(fn ($p) => $p->tracking);

        DB::transaction(function () use ($companyId, $parcels, $day) {
            $mine = fn () => TrackedParcel::where('company_id', $companyId);
            $known = $mine()->whereIn('package_number', $parcels->keys())->get()->keyBy('package_number');

            // A parcel moved on while the older days were being read: what is known is newer.
            $parcels = $parcels->reject(fn ($p) => isset($known[$p->tracking])
                && $known[$p->tracking]->changed_on->format('Y-m-d') > $day);

            $rows = [];
            foreach ($parcels as $p) {
                $was = $known->get($p->tracking);
                $since = match (true) {
                    $was !== null && ParcelStep::same($was->status, $p->status) => $was->since?->format('Y-m-d'),
                    $was === null && ParcelStep::isPaperwork($p->status) => null,
                    default => $day,
                };
                $step = ParcelStep::of($p->status);
                $moved = $was === null || ! ParcelStep::same($was->status, $p->status);
                // The day is enough for the office's paperwork on a parcel already seen delivered.
                $filed = $was !== null && $step === ParcelStep::DELIVERED && ParcelStep::of($was->status) === $step;
                foreach (SameParcel::phones($p) as $phone) {
                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'company_id' => $companyId,
                        'package_number' => mb_substr($p->tracking, 0, 64),
                        'phone' => $phone,
                        'shop' => mb_substr(VendorName::withoutBranch($p->vendor), 0, 255),
                        'status' => mb_substr($p->status, 0, 100),
                        'changed_on' => $day,
                        'since' => $since,
                        'booked_on' => $p->createdAt?->format('Y-m-d'),
                        'journey' => json_encode($moved ? Journey::add($was->journey ?? [], $p->status, $since) : ($was->journey ?? [])),
                        'dms_id' => preg_match('#/view/(\d{1,20})$#', $p->url, $m) ? $m[1] : null,
                        // Once per change, and once a day for a parcel that is late:
                        // a second call without an answer leaves the status as it was.
                        'log_due' => ($was?->log_due ?? false)
                            || ($moved && ! $filed && ! ($was === null && $step === ParcelStep::DELIVERED))
                            || (ParcelStep::isDelay($step) && $was?->log_read_on?->format('Y-m-d') < $day),
                        'log_read_on' => $was?->log_read_on?->format('Y-m-d'),
                    ];
                }
            }

            // Written anew, so a phone corrected in the DMS no longer finds the parcel.
            $mine()->whereIn('package_number', $parcels->keys())->delete();
            TrackedParcel::insert($rows);
        });
    }
}

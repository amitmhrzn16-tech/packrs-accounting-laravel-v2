<?php

namespace App\Services\VendorMessages;

use App\Models\DmsSyncConfig;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\VendorMessageSettings;
use App\Models\VendorParcel;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The figures for the vendors' evening report, counted once a day.
 *
 * Each parcel is counted as new once and as delivered once, on the first
 * evening it is seen so. What happens after the count goes into the next one,
 * so the reports add up and nothing falls between two days.
 *
 * Delivered means one of three things. The DMS has a delivery date: a rider
 * brought it. The DMS says Verified or Invoiced for a parcel that was open
 * before: Nepal Can Move brought it, and the DMS writes no date for those. Or
 * NCM's own record says so and the DMS is behind.
 */
class EveningCount
{
    /** The same status for this many days is late. */
    public const LATE_DAYS = 2;

    /** Parcels made before this are for the office to sort out. */
    public const OPEN_DAYS = 14;

    /** Without a count for longer than this, start again from nothing. */
    private const GAP_DAYS = 3;

    private const FORGET_DAYS = 45;

    /** NCM is read hourly. Older than this and its deliveries would be missing. */
    private const NCM_FRESH_HOURS = 3;

    /** More of NCM's COD deliveries than this without a vendor, and somebody's money would be short. */
    private const UNPLACED_SHARE = 0.05;

    private const UNPLACED_ALLOWED = 2;

    public const DELIVERED = 'Delivered';

    public const COMING_BACK = 'Coming back';

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    public function run(VendorMessageSettings $s): void
    {
        $config = DmsSyncConfig::where('company_id', $s->company_id)->first();
        if ($config === null || blank($config->dms_base_url)) {
            throw new RuntimeException('The DMS connection is not set up.');
        }
        $ncmRead = NcmConfig::where('company_id', $s->company_id)->first()?->last_sync_at;
        if ($ncmRead !== null && now()->subHours(self::NCM_FRESH_HOURS)->gt($ncmRead)) {
            throw new RuntimeException('NCM was not read in the last '.self::NCM_FRESH_HOURS.' hours.');
        }

        $today = $s->company->now()->toDateString();
        $before = $s->counted_on?->toDateString();
        $starting = $before === null || $before < self::daysBefore($today, self::GAP_DAYS);
        $from = $starting ? $today : $before;

        $dms = $this->panel->fetchForVendors($config, $from, $today, self::daysBefore($today, self::OPEN_DAYS));
        // An empty list is a page that didn't work, not a courier with nothing to deliver.
        if ($dms['open'] === []) {
            throw new RuntimeException('The DMS showed no open parcels.');
        }

        $known = $starting ? collect() : VendorParcel::where('company_id', $s->company_id)->get()->keyBy('package_number');
        $rows = $known->map(fn (VendorParcel $p) => [
            'vendor_key' => $p->vendor_key, 'status' => $p->status, 'since' => $p->since->toDateString(), 'is_open' => false,
            'new_on' => $p->new_on?->toDateString(), 'delivered_on' => $p->delivered_on?->toDateString(), 'cod' => $p->cod,
        ])->all();

        $see = function (DmsPackageRecord $p) use (&$rows, $today): ?string {
            $number = $p->packageNumber;
            $vendor = VendorName::key($p->vendorName);
            if ($number === '' || $vendor === '') {
                return null;
            }
            $rows[$number] = ['vendor_key' => $vendor] + ($rows[$number] ?? [
                'status' => $p->statusText(), 'since' => $today, 'is_open' => false, 'new_on' => null, 'delivered_on' => null, 'cod' => 0.0,
            ]);

            return $number;
        };

        foreach ($dms['created'] as $p) {
            $isKnown = isset($rows[$p->packageNumber]);
            if (($number = $see($p)) !== null && ! $isKnown) {
                $rows[$number]['new_on'] = $today;
            }
        }
        $open = [];
        foreach ($dms['open'] as $p) {
            if (($number = $see($p)) !== null) {
                $open[$number] = $p->statusText();
            }
        }

        // Asked for every parcel not yet delivered, because the DMS can be hours behind NCM.
        $ncm = $this->ncm($s->company_id, array_keys(array_filter($rows, fn ($r) => $r['delivered_on'] === null)));
        $deliver = function (string|int $number, float $cod) use (&$rows, $today): void {
            if ($rows[$number]['delivered_on'] === null) {
                $rows[$number] = ['status' => self::DELIVERED, 'since' => $today, 'is_open' => false, 'delivered_on' => $today, 'cod' => $cod] + $rows[$number];
            }
        };
        foreach ($dms['delivered'] as $p) {
            $group = RiderCodGroup::forStatus($p->status);
            if (in_array($group, [RiderCodGroup::CASH, RiderCodGroup::ONLINE_PAY, RiderCodGroup::ONLINE_PAY_VENDOR], true) && ($number = $see($p)) !== null) {
                // Online payments went to the vendor or to our account, never through the rider.
                $deliver($number, $group === RiderCodGroup::CASH ? $p->codAmount : 0.0);
            }
        }
        foreach ($ncm as $number => $n) {
            if ($n['status'] === self::DELIVERED) {
                $deliver($number, $n['cod']);
            }
        }
        foreach ($dms['verified'] as $p) {
            // One we never saw open may have been delivered weeks ago and only invoiced now.
            $number = $p->packageNumber;
            if (isset($rows[$number]) && ($ncm[$number]['status'] ?? '') !== self::COMING_BACK) {
                $deliver($number, $ncm[$number]['cod'] ?? $p->codAmount);
            }
        }

        foreach ($open as $number => $status) {
            if ($rows[$number]['delivered_on'] !== null) {
                continue;
            }
            $status = mb_substr(self::inTransit($status) ? ($ncm[$number]['status'] ?? $status) : $status, 0, 100);
            $rows[$number] = ['status' => $status, 'is_open' => true, 'since' => $rows[$number]['status'] === $status ? $rows[$number]['since'] : $today] + $rows[$number];
        }

        $problem = $starting ? null : $this->unplaced($s->company_id, $from, $today, $rows);
        DB::transaction(function () use ($s, $rows, $today, $before, $starting, $problem) {
            VendorParcel::where('company_id', $s->company_id)->delete();
            $forget = self::daysBefore($today, self::FORGET_DAYS);
            foreach (array_chunk(array_filter($rows, fn ($r) => $r['since'] >= $forget), 200, true) as $some) {
                VendorParcel::insert(array_map(fn ($number, $r) => $r + [
                    'id' => (new VendorParcel)->newUniqueId(), 'company_id' => $s->company_id, 'package_number' => (string) $number,
                    'created_at' => now(), 'updated_at' => now(),
                ], array_keys($some), $some));
            }
            $s->update([
                'count_first_on' => $starting ? $today : $s->count_first_on, 'count_before_on' => $starting ? null : $before,
                'counted_on' => $today, 'counted_at' => now(), 'count_problem' => $problem,
            ]);
        });
    }

    /** Is there a count of this day that a report may be made from? */
    public static function ready(VendorMessageSettings $s, string $day): bool
    {
        return $s->counted_on?->toDateString() === $day && $s->count_before_on !== null && $s->count_problem === null;
    }

    /**
     * What NCM says of these parcels. NCM keeps our parcel number as its reference.
     *
     * @param  array<int, string|int>  $numbers
     * @return array<string, array{status: string, cod: float}> a parcel NCM doesn't know is left out
     */
    public function ncm(string $companyId, array $numbers): array
    {
        $found = [];
        foreach (array_chunk(array_map(strval(...), $numbers), 500) as $some) {
            $orders = NcmOrder::where('company_id', $companyId)->whereIn('vendor_order_ref', $some)->orderBy('created_at')
                ->get(['ncm_order_id', 'vendor_order_ref', 'ncm_status', 'payment_bucket', 'cod_amount']);
            foreach ($orders->groupBy('vendor_order_ref') as $number => $same) {
                $found[$number] = $this->ncmStatus($same);
            }
        }

        return array_filter($found);
    }

    public static function inTransit(?string $status): bool
    {
        return in_array(mb_strtolower(trim(explode('#', (string) $status)[0])), ['in transit', 'dispatched'], true);
    }

    public static function daysBefore(string $day, int $days): string
    {
        return Carbon::parse($day)->subDays($days)->toDateString();
    }

    /**
     * One parcel can have two orders: the plain number, and "-RTV" once it is on its way back.
     *
     * @return array{status: string, cod: float}|null
     */
    private function ncmStatus(Collection $orders): ?array
    {
        // A cancelled order says nothing of where the parcel is, and a stopped return is no return.
        $orders = $orders->reject(fn (NcmOrder $o) => preg_match('/cancel|return stopped/i', (string) $o->ncm_status));
        if ($orders->isEmpty()) {
            return null;
        }
        $back = $orders->contains(fn (NcmOrder $o) => preg_match('/-RTV$/i', $o->ncm_order_id)
            || preg_match('/return|sent to vendor/i', (string) $o->ncm_status));
        $done = $orders->first(fn (NcmOrder $o) => in_array($o->payment_bucket, [NcmOrder::BUCKET_COD_PENDING, NcmOrder::BUCKET_RELEASED], true));

        return match (true) {
            $back => ['status' => self::COMING_BACK, 'cod' => 0.0],
            $done !== null => ['status' => self::DELIVERED, 'cod' => (float) $done->cod_amount],
            blank($orders->last()->ncm_status) => null,
            default => ['status' => trim((string) $orders->last()->ncm_status), 'cod' => (float) $orders->last()->cod_amount],
        };
    }

    /** NCM collected COD on these days for parcels that are no vendor's here. Then some report would be short. */
    private function unplaced(string $companyId, string $from, string $today, array $rows): ?string
    {
        $days = [];
        for ($day = Carbon::parse($from); $day->toDateString() <= $today; $day->addDay()) {
            array_push($days, 'Delivered '.$day->format('d/m/Y'), 'Delivered '.$day->format('j/n/Y'));
        }
        $orders = NcmOrder::where('company_id', $companyId)->whereIn('ncm_status', array_unique($days))
            ->whereIn('payment_bucket', [NcmOrder::BUCKET_COD_PENDING, NcmOrder::BUCKET_RELEASED])
            ->where('cod_amount', '>', 0)->pluck('vendor_order_ref');
        $lost = $orders->reject(fn ($ref) => filled($ref) && isset($rows[$ref]))->count();

        return $lost > max(self::UNPLACED_ALLOWED, $orders->count() * self::UNPLACED_SHARE)
            ? "{$lost} of the {$orders->count()} COD parcels NCM delivered belong to no vendor in the DMS list, so no report goes out."
            : null;
    }
}

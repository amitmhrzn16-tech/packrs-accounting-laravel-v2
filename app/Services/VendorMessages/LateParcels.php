<?php

namespace App\Services\VendorMessages;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\VendorMessageSettings;
use App\Models\VendorOpenParcel;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Parcels that haven't moved for two days.
 *
 * Once an evening the DMS is asked what is open right now. A parcel that is no
 * longer in the answer has moved on. One that is, in the same status as two
 * evenings ago, is late.
 *
 * The DMS goes on saying "In Transit" for a parcel that Nepal Can Move carries,
 * also after NCM has delivered it. So NCM's own word is used for those, and
 * without it the parcel is not called late.
 */
class LateParcels
{
    /** The same status for this many days. */
    public const DAYS = 2;

    /** Parcels made before this are for the office to sort out. */
    private const MADE_WITHIN_DAYS = 14;

    /** NCM is read hourly. Older than this and a parcel may have been delivered since. */
    private const NCM_FRESH_HOURS = 3;

    public const DELIVERED = 'Delivered';

    public const COMING_BACK = 'Coming back';

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    /** @return int how many parcels are open */
    public function read(VendorMessageSettings $s): int
    {
        $config = DmsSyncConfig::where('company_id', $s->company_id)->first();
        if ($config === null || blank($config->dms_base_url)) {
            throw new RuntimeException('The DMS connection is not set up.');
        }
        $today = $s->company->now()->toDateString();
        $packages = collect($this->panel->fetchOpenPackages($config, self::daysBefore($today, self::MADE_WITHIN_DAYS), $today))
            ->filter(fn ($p) => $p->packageNumber !== '' && VendorName::key($p->vendorName) !== '')->keyBy('packageNumber');
        // An empty list is a page that didn't work, not a courier with nothing to deliver.
        if ($packages->isEmpty()) {
            throw new RuntimeException('The DMS showed no open parcels.');
        }

        // Going on without NCM would forget since when its parcels have stood still.
        $ncmRead = NcmConfig::where('company_id', $s->company_id)->first()?->last_sync_at;
        if ($ncmRead !== null && now()->subHours(self::NCM_FRESH_HOURS)->gt($ncmRead)) {
            throw new RuntimeException('NCM was not read in the last '.self::NCM_FRESH_HOURS.' hours.');
        }
        $ncm = $this->ncm($s->company_id, $packages->filter(fn ($p) => self::inTransit($p->status))->keys()->all());
        $before = VendorOpenParcel::where('company_id', $s->company_id)->get()->keyBy('package_number');

        $rows = [];
        foreach ($packages as $number => $p) {
            $status = self::inTransit($p->status) ? ($ncm[$number] ?? null) : $p->statusText();
            if ($status === null || $status === '' || $status === self::DELIVERED || $status === self::COMING_BACK) {
                continue;
            }
            $status = mb_substr($status, 0, 100);
            $was = $before->get($number);
            $rows[] = [
                'company_id' => $s->company_id, 'package_number' => (string) $number, 'vendor_key' => VendorName::key($p->vendorName),
                'status' => $status, 'since' => $was?->status === $status ? $was->since->toDateString() : $today,
            ];
        }

        DB::transaction(function () use ($s, $rows, $today) {
            VendorOpenParcel::where('company_id', $s->company_id)->delete();
            foreach ($rows as $row) {
                VendorOpenParcel::create($row);
            }
            // After a gap the days in between are unknown, so counting starts again.
            $kept = $s->open_read_on !== null && $s->open_read_on->toDateString() >= self::daysBefore($today, self::DAYS);
            $s->update(['open_read_on' => $today, 'open_first_on' => $kept ? $s->open_first_on : $today]);
        });

        return count($rows);
    }

    /** @return Collection<int, array{number: string, status: string, since: string}>|null longest first; null when today's list is not known */
    public function of(DmsVendorAccount $vendor, string $today): ?Collection
    {
        return $this->known($vendor->company_id, $today)
            ? $this->late($vendor->company_id, $today)->where('vendor_key', VendorName::key($vendor->vendor_name))
                ->orderBy('since')->orderBy('package_number')->get()
                ->map(fn (VendorOpenParcel $p) => ['number' => $p->package_number, 'status' => $p->status, 'since' => $p->since->toDateString()])
            : null;
    }

    /** @return Collection<int, string> the vendors with a parcel that became late today */
    public function newlyLateVendors(string $companyId, string $today): Collection
    {
        return $this->known($companyId, $today)
            ? $this->late($companyId, $today)->whereDateOn('since', self::daysBefore($today, self::DAYS))->distinct()->pluck('vendor_key')
            : collect();
    }

    /** Did this parcel become late today? The next evening it is no news. */
    public static function isNew(array $parcel, string $today): bool
    {
        return $parcel['since'] === self::daysBefore($today, self::DAYS);
    }

    /**
     * What NCM says of parcels the DMS calls "In Transit".
     *
     * @param  list<string|int>  $numbers
     * @return array<string, string> number => status; a parcel NCM doesn't know is left out
     */
    public function ncm(string $companyId, array $numbers): array
    {
        $found = [];
        foreach (array_chunk(array_map(strval(...), $numbers), 500) as $some) {
            foreach (NcmOrder::where('company_id', $companyId)->whereIn('vendor_order_ref', $some)->orderBy('created_at')->get()->groupBy('vendor_order_ref') as $number => $orders) {
                $found[$number] = $this->ncmStatus($orders);
            }
        }

        return array_filter($found, filled(...));
    }

    public static function inTransit(?string $status): bool
    {
        return in_array(mb_strtolower(trim(explode('#', (string) $status)[0])), ['in transit', 'dispatched'], true);
    }

    /** One parcel can have two orders: the plain number, and "-RTV" once it is on its way back. */
    private function ncmStatus(Collection $orders): ?string
    {
        // A cancelled order says nothing of where the parcel is, and a stopped return is no return.
        $orders = $orders->reject(fn (NcmOrder $o) => preg_match('/cancel|return stopped/i', (string) $o->ncm_status));
        if ($orders->isEmpty()) {
            return null;
        }
        $back = $orders->contains(fn (NcmOrder $o) => preg_match('/-RTV$/i', $o->ncm_order_id)
            || preg_match('/return|sent to vendor/i', (string) $o->ncm_status));
        if ($back) {
            return self::COMING_BACK;
        }
        if ($orders->contains(fn (NcmOrder $o) => in_array($o->payment_bucket, [NcmOrder::BUCKET_COD_PENDING, NcmOrder::BUCKET_RELEASED], true))) {
            return self::DELIVERED;
        }

        return trim((string) $orders->last()->ncm_status);
    }

    private function known(string $companyId, string $today): bool
    {
        return VendorMessageSettings::where('company_id', $companyId)->whereDateOn('open_read_on', $today)
            ->whereDateUpTo('open_first_on', self::daysBefore($today, self::DAYS))->exists();
    }

    private function late(string $companyId, string $today)
    {
        return VendorOpenParcel::where('company_id', $companyId)->whereDateUpTo('since', self::daysBefore($today, self::DAYS));
    }

    private static function daysBefore(string $day, int $days): string
    {
        return Carbon::parse($day)->subDays($days)->toDateString();
    }
}

<?php

namespace App\Console\Commands;

use App\Models\DmsParcelStatus;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\DmsPackageRecord;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Where every parcel of the followed shops is, prepaid and returned ones too.
 *
 * dms_packages has COD parcels only, because it feeds the books. This writes
 * its own table and nothing else: no ledger, no posting, no webhooks. A shop
 * is followed when it is ticked under DMS Sync.
 */
class FollowDmsParcels extends Command
{
    /** Long enough for a parcel to arrive, come back and be invoiced. */
    private const DAYS = 45;

    protected $signature = 'dms:follow-parcels';

    protected $description = 'Read every parcel of the followed shops from the DMS, prepaid ones included';

    public function handle(DmsClientFactory $clients): int
    {
        if (! config('services.dms.live_sync')) {
            $this->warn('DMS live sync is off (DMS_LIVE_SYNC_ENABLED=false).');

            return self::SUCCESS;
        }

        $failed = false;
        $shops = DmsVendorAccount::with(['config', 'company'])->where('track_parcels', true)->where('is_active', true)->get();
        foreach ($shops as $shop) {
            $config = $shop->config ?? DmsSyncConfig::where('company_id', $shop->company_id)->first();
            if ($config === null || ! $config->sync_enabled || blank($config->dms_base_url)) {
                continue;
            }
            try {
                $client = $clients->for($config);
                if (! $client instanceof ScrapingDmsClient) {
                    throw new RuntimeException('Only the DMS admin panel can be read this way.');
                }
                $this->info("{$shop->id}: {$this->follow($client, $config, $shop)} parcel(s).");
            } catch (\Throwable $e) {
                // One shop must not stop the next, and what was read before stays.
                report($e);
                $this->error("{$shop->id}: {$e->getMessage()}");
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function follow(ScrapingDmsClient $client, DmsSyncConfig $config, DmsVendorAccount $shop): int
    {
        $today = $shop->company->now();
        $parcels = $client->fetchVendorParcels($config, $shop, $today->copy()->subDays(self::DAYS)->toDateString(), $today->toDateString());
        // An empty list is a page that didn't work far sooner than a shop that sent nothing for weeks.
        if ($parcels === []) {
            throw new RuntimeException('The DMS showed no parcels for this shop.');
        }

        $readAt = now();
        $rows = collect($parcels)->keyBy(fn (DmsPackageRecord $p) => $p->packageNumber)->map(fn (DmsPackageRecord $p) => [
            'id' => (string) Str::uuid7(),
            'company_id' => $shop->company_id,
            'dms_vendor_account_id' => $shop->id,
            'package_number' => $p->packageNumber,
            'vendor_name' => $shop->vendor_name,
            'vendor_key' => VendorName::key($shop->vendor_name),
            'customer_name' => $p->customerName,
            // Digits only, so that a phone typed with dashes is still found. A slash keeps two apart.
            'customer_phone' => preg_replace('~[^\d/,]~', '', (string) $p->customerPhone) ?: null,
            'status' => mb_substr($p->statusText(), 0, 100),
            'invoice_no' => $p->invoiceNumber(),
            'package_type' => $p->packageType,
            'amount' => $p->codAmount,
            'created_date' => $p->createdDate,
            'read_at' => $readAt,
        ])->values();

        // All of it anew: a parcel deleted in the DMS goes, and so does one grown too old.
        DB::transaction(function () use ($shop, $rows) {
            DmsParcelStatus::where('company_id', $shop->company_id)
                ->where(fn ($q) => $q->where('dms_vendor_account_id', $shop->id)->orWhereIn('package_number', $rows->pluck('package_number')))
                ->delete();
            foreach ($rows->chunk(200) as $some) {
                DmsParcelStatus::insert($some->all());
            }
        });

        return $rows->count();
    }
}

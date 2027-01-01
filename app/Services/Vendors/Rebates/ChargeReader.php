<?php

namespace App\Services\Vendors\Rebates;

use App\Models\VendorChargeMonth;
use App\Models\VendorRebate;
use App\Models\VendorRebateParcel;
use App\Models\VendorRebateSetting;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\InvoiceReader;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A month's DMS invoices, added up for each vendor.
 *
 * A parcel counts in the month its invoice was made, once, and only when it was
 * delivered: cancelled and returned parcels have invoices of their own, which
 * are not read. The pickup charge is not a delivery charge and is left out.
 */
class ChargeReader
{
    private const READ_EVERY_HOURS = 12;

    private const TRY_AGAIN_MINUTES = 60;

    public function __construct(private readonly InvoiceReader $invoices) {}

    /** @return list<string> the months to read now: those asked for, this one and the last */
    public function due(VendorRebateSetting $s): array
    {
        $now = $s->company->today()->toImmutable()->startOfMonth();
        $ago = fn (?string $at, int $minutes) => $at === null || CarbonImmutable::parse($at)->lte(now()->subMinutes($minutes));
        $asked = array_keys(array_filter($s->readings ?? [], fn (array $r) => ($r['wanted_at'] ?? null) !== null));
        $usual = array_filter([$now->format('Y-m'), $now->subMonth()->format('Y-m')],
            fn (string $m) => $ago($s->reading($m)['read_at'], self::READ_EVERY_HOURS * 60) && $ago($s->reading($m)['tried_at'], self::TRY_AGAIN_MINUTES));

        return array_values(array_unique([...$asked, ...$usual]));
    }

    public function read(VendorRebateSetting $s, string $month): bool
    {
        // Taken off first, so one press is one reading even when it fails.
        $s->note($month, ['wanted_at' => null, 'tried_at' => now()->toIso8601String()]);
        try {
            $config = CashoutsFromInvoices::courierConfig($s->company_id) ?? throw new RuntimeException('This company has no DMS connection to read invoices from.');
            $first = CarbonImmutable::parse("{$month}-01");
            $to = min($first->endOfMonth()->toDateString(), $s->company->today()->toDateString());
            // Read first and write after, so a slow panel holds no transaction open.
            $found = $this->invoices->between($config, $first->toDateString(), $to);
            $had = VendorChargeMonth::where('company_id', $s->company_id)->whereDateOn('month', $first->toDateString())->exists();
            if ($found === [] && $had) {
                throw new RuntimeException('The DMS showed no invoices for this month, so the figures from before stay.');
            }
            DB::transaction(fn () => $this->keep($s->company_id, $first, $found));
            $s->note($month, ['read_at' => now()->toIso8601String(), 'problem' => null]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            $s->note($month, ['problem' => mb_substr($e::class === RuntimeException::class ? $e->getMessage() : 'The DMS invoices could not be read.', 0, 500)]);

            return false;
        }
    }

    /** @param  list<array<string, mixed>>  $found */
    private function keep(string $companyId, CarbonImmutable $month, array $found): void
    {
        VendorChargeMonth::where('company_id', $companyId)->whereDateOn('month', $month->toDateString())->delete();
        foreach (collect($found)->groupBy(fn (array $i) => VendorName::key($i['vendor_name'])) as $key => $all) {
            if ((string) $key === '') {
                continue;
            }
            VendorChargeMonth::create([
                'company_id' => $companyId, 'month' => $month->toDateString(), 'vendor_key' => (string) $key, 'vendor_name' => VendorName::withoutBranch($all->last()['vendor_name']),
                'parcels' => $all->sum('parcels'), 'inside_charge' => round($all->sum('inside_charge'), 2), 'outside_charge' => round($all->sum('outside_charge'), 2),
                'invoices' => $all->sortBy('issued_on')->map(fn (array $i) => ['number' => $i['number'], 'issued_on' => $i['issued_on'], 'parcels' => $i['parcels'],
                    'inside' => $i['inside_charge'], 'outside' => $i['outside_charge'], 'paid' => $i['paid_in_dms']])->values()->all(),
            ]);
        }
        $this->parcels($companyId, $month, $found);
    }

    /** Parcels whose invoice is gone go too, and a page that could not be read gets another chance. An approved month stays as it is. */
    private function parcels(string $companyId, CarbonImmutable $month, array $found): void
    {
        $kept = VendorRebate::where('company_id', $companyId)->whereDateOn('month', $month->toDateString())->pluck('vendor_key');
        $open = fn () => VendorRebateParcel::where('company_id', $companyId)->whereDateOn('month', $month->toDateString())->whereNotIn('vendor_key', $kept);
        $open()->whereNotIn('invoice', array_column($found, 'number'))->delete();
        $open()->whereNull('read_at')->update(['tries' => 0]);
    }
}

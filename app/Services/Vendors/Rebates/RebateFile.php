<?php

namespace App\Services\Vendors\Rebates;

use App\Models\Company;
use App\Models\VendorRebateParcel;
use App\Support\SheetFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A month's rebates as an Excel file: each vendor, its invoices, and every
 * parcel with its charge, its rebate, the customer and the invoice. The rebates
 * of a vendor's parcels add up to what the page shows for it.
 */
class RebateFile
{
    private const HOW = ['inside' => 'Inside valley', 'branch' => 'NCM branch', 'home' => 'NCM home', VendorRebateParcel::OUTSIDE => 'Outside valley'];

    public function __construct(private readonly RebateBook $book) {}

    public function name(string $month, ?string $vendor): string
    {
        return 'vendor-rebates-'.($vendor ? Str::slug($vendor).'-' : '').$month.'.xlsx';
    }

    /** @return string where the file is */
    public function make(Company $company, string $month, ?string $vendor = null): string
    {
        $rows = collect($this->book->month($company, $month)['rows'])->when($vendor, fn (Collection $r) => $r->where('key', $vendor))->sortBy('vendor')->keyBy('key');
        $file = new SheetFile;

        $file->add('Vendors', ['Vendor' => 28, 'Month' => 10, 'Parcels needed a month' => 14, 'Delivered parcels' => 12, 'Inside valley parcels' => 12, 'Inside valley rate' => 12, 'Inside valley rebate' => 14,
            'NCM branch parcels' => 12, 'NCM branch rate' => 12, 'NCM branch rebate' => 14, 'NCM home parcels' => 12, 'NCM home rate' => 12, 'NCM home rebate' => 14,
            'Rate is' => 22, 'Delivery charges' => 15, 'Rebate' => 14, 'Charges after rebate' => 15, 'State' => 24, 'Approved by' => 20, 'Given on' => 12],
            $rows->map(fn (array $r) => [$r['vendor'], $month, $r['minimum'], $r['parcels'],
                ...collect($r['split'])->flatMap(fn (array $s) => [$s['parcels'], (float) $s['rate'], (float) $s['rebate']])->all(),
                $r['unit'] === RebateRule::PERCENT ? '% of the charge' : 'Rs a parcel', (float) $r['charges'], (float) $r['rebate'], (float) $r['kept'], $this->state($r), $r['approved_by'], $r['given_on']])->values()->all());

        $sums = VendorRebateParcel::where('company_id', $company->id)->whereDateOn('month', "{$month}-01")
            ->selectRaw("vendor_key, invoice, count(*) as found, sum(case when delivered = 1 then 1 else 0 end) as delivered, sum(case when kind = 'inside' then charge else 0 end) as inside, sum(case when kind <> 'inside' then charge else 0 end) as outside")
            ->groupBy('vendor_key', 'invoice')->toBase()->get()->keyBy(fn ($i) => "{$i->vendor_key}|{$i->invoice}");
        $file->add('Invoices', ['Vendor' => 28, 'Invoice' => 12, 'Invoice date' => 13, 'Paid in the DMS' => 12, 'Parcels on the invoice' => 12, 'Parcels found' => 12, 'Delivered' => 11, 'Inside valley charge' => 14, 'Outside valley charge' => 14,
            'Charge in total' => 14, 'Charges of its parcels' => 14, 'Adds up' => 10],
            $rows->flatMap(fn (array $r) => array_map(function (array $i) use ($r, $sums) {
                $of = $sums->get("{$r['key']}|{$i['number']}");
                $parcels = (float) ($of->inside ?? 0) + (float) ($of->outside ?? 0);
                $total = (float) ($i['inside'] + $i['outside']);

                // A charge shared by three parcels loses a paisa.
                return [$r['vendor'], (string) $i['number'], $i['issued_on'], $i['paid'], $i['parcels'], (int) ($of->found ?? 0), (int) ($of->delivered ?? 0), (float) $i['inside'], (float) $i['outside'], $total, $parcels, abs($parcels - $total) < 1];
            }, $r['invoices']))->all());

        $file->add('Parcels', ['Vendor' => 28, 'Parcel' => 13, 'Delivery' => 15, 'Town' => 18, 'Counts for the rebate' => 12, 'Charge invoiced' => 12, 'Charge from' => 20, 'Rebate rate' => 11, 'Rate is' => 17, 'Rebate' => 11,
            'Customer' => 26, 'Phone' => 16, 'Address' => 38, 'COD' => 12, 'Weight kg' => 10, 'Made on' => 12, 'Delivered on' => 18, 'Invoice' => 12, 'Invoice date' => 13, 'Paid in the DMS' => 12],
            $this->parcels($company, $month, $rows));

        return $file->save();
    }

    private function parcels(Company $company, string $month, Collection $rows): \Generator
    {
        $paid = $rows->map(fn (array $r) => array_column($r['invoices'], 'paid', 'number'));
        foreach (VendorRebateParcel::where('company_id', $company->id)->whereDateOn('month', "{$month}-01")->whereIn('vendor_key', $rows->keys()->map('strval'))
            ->orderBy('vendor_key')->orderBy('invoiced_on')->orderBy('number')->cursor() as $p) {
            $r = $rows[$p->vendor_key];
            $counts = $r['ready'] && $p->delivered && $p->read_at !== null && $p->charge !== null;
            $rate = $counts ? (float) $r['split'][$p->kind]['rate'] : null;

            yield [$r['vendor'], $p->number, self::HOW[$p->kind], $p->town, $p->read_at === null ? 'Not read yet' : $counts, $p->charge, $p->charge === null ? null : ($p->charge_shared ? 'Equal part of invoice' : 'The parcel itself'),
                $rate, $r['unit'] === RebateRule::PERCENT ? '% of the charge' : 'Rs a parcel', $counts ? RebateRule::each($r['unit'], $rate, $p->charge) : 0.0,
                $p->customer, $p->phone, $p->address, $p->cod, $p->weight, $p->created_on?->toDateString(), $p->delivered_at?->setTimezone($company->timezoneName())->format('Y-m-d H:i'),
                $p->invoice, $p->invoiced_on->toDateString(), $paid[$p->vendor_key][$p->invoice] ?? null];
        }
    }

    private function state(array $r): string
    {
        return match (true) {
            ! $r['ready'] => "Read {$r['reading']['read']} of {$r['reading']['of']} parcels so far",
            $r['state'] !== 'open' => ucfirst($r['state']),
            ! $r['active'] => 'Too few parcels',
            default => 'Not approved yet',
        };
    }
}

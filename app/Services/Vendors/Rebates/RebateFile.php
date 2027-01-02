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
 *
 * Reading a big vendor's parcels takes hours, and the file can be made before
 * that is done. What isn't known yet says so: an empty cell looks like a fault.
 */
class RebateFile
{
    private const UNREAD = 'Not read yet';

    private const HOW = ['inside' => 'Inside valley', 'branch' => 'NCM branch', 'home' => 'NCM home', VendorRebateParcel::OUTSIDE => 'Outside valley'];

    public function __construct(private readonly RebateBook $book) {}

    /** Whether the file made last has vendors whose parcels are still being read. */
    private bool $partly = false;

    /** After make(): a file made while parcels are still being read says so in its name. */
    public function name(string $month, ?string $vendor): string
    {
        return 'vendor-rebates-'.($vendor ? Str::slug($vendor).'-' : '').$month.($this->partly ? '-so-far' : '').'.xlsx';
    }

    /** @return string where the file is */
    public function make(Company $company, string $month, ?string $vendor = null): string
    {
        $book = $this->book->month($company, $month);
        $rows = collect($book['rows'])->when($vendor, fn (Collection $r) => $r->where('key', $vendor))->sortBy('vendor')->keyBy('key')
            ->map(fn (array $r) => $r + ['rates' => $this->rates($r, $book['setting']['steps'])]);
        $this->partly = $rows->contains('ready', false);
        $file = new SheetFile;

        $file->add('Vendors', ['Vendor' => 28, 'Month' => 10, 'Parcels needed a month' => 14, 'Delivered parcels' => 12, 'Inside valley parcels' => 12, 'Inside valley rate' => 12, 'Inside valley rebate' => 14,
            'NCM branch parcels' => 12, 'NCM branch rate' => 12, 'NCM branch rebate' => 14, 'NCM home parcels' => 12, 'NCM home rate' => 12, 'NCM home rebate' => 14,
            'Rate is' => 22, 'Delivery charges' => 15, 'Rebate' => 14, 'Charges after rebate' => 15, 'State' => 24, 'Approved by' => 20, 'Given on' => 12],
            $rows->map(function (array $r) use ($month) {
                $known = fn (int|float $n) => $r['ready'] ? $n : self::UNREAD;

                return [$r['vendor'], $month, $r['minimum'], $known($r['parcels']),
                    ...collect($r['split'])->flatMap(fn (array $s, string $kind) => [$known($s['parcels']), $r['rates'][$kind] ?? 'None set', $known((float) $s['rebate'])])->all(),
                    $this->unit($r), $known((float) $r['charges']), $known((float) $r['rebate']), $known((float) $r['kept']), $this->state($r), $r['approved_by'], $r['given_on']];
            })->values()->all());

        $sums = VendorRebateParcel::where('company_id', $company->id)->whereDateOn('month', "{$month}-01")
            ->selectRaw("vendor_key, invoice, count(*) as found, sum(case when delivered = 1 then 1 else 0 end) as delivered, sum(case when read_at is null then 1 else 0 end) as unread, sum(case when kind = 'inside' then charge else 0 end) as inside, sum(case when kind <> 'inside' then charge else 0 end) as outside")
            ->groupBy('vendor_key', 'invoice')->toBase()->get()->keyBy(fn ($i) => "{$i->vendor_key}|{$i->invoice}");
        $file->add('Invoices', ['Vendor' => 28, 'Invoice' => 12, 'Invoice date' => 13, 'Paid in the DMS' => 12, 'Parcels on the invoice' => 12, 'Parcels found' => 12, 'Delivered' => 11, 'Inside valley charge' => 14, 'Outside valley charge' => 14,
            'Charge in total' => 14, 'Charges of its parcels' => 14, 'Adds up' => 10],
            $rows->flatMap(fn (array $r) => array_map(function (array $i) use ($r, $sums) {
                $of = $sums->get("{$r['key']}|{$i['number']}");
                $parcels = (float) ($of->inside ?? 0) + (float) ($of->outside ?? 0);
                $total = (float) ($i['inside'] + $i['outside']);

                // A charge shared by three parcels loses a paisa.
                return [$r['vendor'], (string) $i['number'], $i['issued_on'], $i['paid'], $i['parcels'], (int) ($of->found ?? 0), (int) ($of->delivered ?? 0), (float) $i['inside'], (float) $i['outside'], $total, $parcels, abs($parcels - $total) < 1 ?: (($of->unread ?? 0) > 0 ? self::UNREAD : false)];
            }, $r['invoices']))->all());

        $file->add('Parcels', ['Vendor' => 28, 'Parcel' => 13, 'Delivery' => 15, 'Charge rate invoiced' => 13, 'Rebate rate' => 13, 'Rebate rate is' => 19, 'Rebate' => 13, 'About the rebate' => 36, 'Counts for the rebate' => 13,
            'Charge from' => 20, 'Town' => 18, 'Customer' => 26, 'Phone' => 16, 'Address' => 38, 'COD' => 12, 'Weight kg' => 10, 'Made on' => 12, 'Delivered on' => 18, 'Invoice' => 12, 'Invoice date' => 13, 'Paid in the DMS' => 12],
            $this->parcels($company, $month, $rows));

        return $file->save();
    }

    private function parcels(Company $company, string $month, Collection $rows): \Generator
    {
        $paid = $rows->map(fn (array $r) => array_column($r['invoices'], 'paid', 'number'));
        foreach (VendorRebateParcel::where('company_id', $company->id)->whereDateOn('month', "{$month}-01")->whereIn('vendor_key', $rows->keys()->map('strval'))
            ->orderBy('vendor_key')->orderBy('invoiced_on')->orderBy('number')->cursor() as $p) {
            $r = $rows[$p->vendor_key];
            $read = $p->read_at !== null;
            $known = $p->charge !== null;
            $counts = $r['ready'] && $r['active'] && $read && $p->delivered && $known;
            $rate = $this->rate($r['rates'], $p->kind);

            yield [$r['vendor'], $p->number, self::HOW[$p->kind], $known ? $p->charge : self::UNREAD, $rate, $this->unit($r),
                $counts ? RebateRule::each($r['unit'], (float) $rate, $p->charge) : ($r['ready'] || ($read && ! $p->delivered) ? 0.0 : 'Not yet'), $this->about($r, $p), $read ? $p->delivered : self::UNREAD,
                $known ? ($p->charge_shared ? 'Equal part of invoice' : 'The parcel itself') : null, $p->town,
                $p->customer, $p->phone, $p->address, $p->cod, $p->weight, $p->created_on?->toDateString(), $p->delivered_at?->setTimezone($company->timezoneName())->format('Y-m-d H:i'),
                $p->invoice, $p->invoiced_on->toDateString(), $paid[$p->vendor_key][$p->invoice] ?? null];
        }
    }

    /** Why a parcel has this rebate, or none. */
    private function about(array $r, VendorRebateParcel $p): string
    {
        return match (true) {
            $p->read_at === null && $p->tries >= VendorRebateParcel::TRIES => 'Its DMS page could not be read',
            $p->read_at === null => 'Not read from the DMS yet',
            ! $p->delivered => 'Came back, so no rebate',
            $p->charge === null => 'Its charge is not known yet',
            $r['rates'] === [] => 'No rebate rate is set',
            ! $r['ready'] => 'Waits until all parcels are read',
            ! $r['active'] => 'Too few parcels this month',
            $r['unit'] === RebateRule::FIXED && ! ($r['rates'][$p->kind] > 0) => 'No fixed rate for this delivery',
            $r['unit'] === RebateRule::FIXED && $p->charge <= $r['rates'][$p->kind] => 'Not charged above the fixed rate',
            default => 'Counted',
        };
    }

    /**
     * The rates that count for a vendor's month. Too small a month shows those it would need the parcels for,
     * and one still being read those for as many parcels as its invoices have.
     *
     * @return array<string, float> by kind of delivery, or nothing when none is set
     */
    private function rates(array $r, array $standard): array
    {
        if ($r['ready'] && $r['active']) {
            return array_map(fn (array $s) => (float) $s['rate'], $r['split']);
        }
        $steps = $r['own']['steps'] ?? $standard;
        $count = $r['ready'] ? $r['parcels'] : $r['reading']['of'];
        $step = collect($steps)->last(fn (array $s) => $s['from'] <= $count) ?? $steps[0] ?? null;

        return $step === null ? [] : RebateRule::rates($step);
    }

    /** Outside the valley, a parcel that isn't read yet may have gone either way. */
    private function rate(array $rates, string $kind): float|string
    {
        return match (true) {
            $rates === [] => 'None set',
            $kind !== VendorRebateParcel::OUTSIDE => $rates[$kind],
            $rates['branch'] === $rates['home'] => $rates['home'],
            default => self::UNREAD,
        };
    }

    private function unit(array $r): string
    {
        return [RebateRule::PARCEL => 'Rs a parcel', RebateRule::PERCENT => '% of the charge', RebateRule::FIXED => 'Fixed delivery rate'][$r['unit']];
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

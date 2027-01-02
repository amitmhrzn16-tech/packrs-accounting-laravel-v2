<?php

namespace App\Services\Vendors\Rebates;

use App\Models\VendorChargeMonth;
use App\Models\VendorRebate;
use App\Models\VendorRebateParcel;
use App\Models\VendorRebateRate;
use App\Models\VendorRebateSetting;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\LabelEntry\DmsForm;
use App\Services\Dms\LabelEntry\Verdict;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The parcels behind the chosen vendors' invoices, one by one. Reads only.
 *
 * An invoice says how many parcels and what they cost together. Whether one went
 * to NCM's branch or to the door is only on its own page, so each is opened once.
 * That is slow, so a run stops after a while and the next one goes on from there.
 *
 * The DMS keeps the charge of a parcel outside the valley in its log ("1 170" is
 * 1 kg and Rs 170). Inside the valley it keeps it for the invoice only, so its
 * parcels share that equally.
 */
class ParcelReader
{
    private const SECONDS = 50;

    /** A parcel can be made long before it is invoiced, so it looks a month further back, up to this often, while some are missing. */
    private const MONTHS_BEFORE = 4;

    private const PAGES = 100;

    private const FAILURES = 3;

    public function __construct(private readonly DmsForm $dms) {}

    /** @return int how many parcels were read */
    public function run(VendorRebateSetting $s): int
    {
        $open = $this->open($s->company_id);
        if ($open->isEmpty()) {
            return 0;
        }
        $until = now()->addSeconds(self::SECONDS);
        $zone = $s->company->timezoneName();
        $month = $open->first()->month->format('Y-m');
        try {
            $this->dms->open(CashoutsFromInvoices::courierConfig($s->company_id) ?? throw new RuntimeException('This company has no DMS connection to read parcels from.'));
            if (($unlisted = $open->filter(fn (VendorChargeMonth $m) => $this->short($m)))->isNotEmpty()) {
                $vendors = $this->dms->lists()['vendors'];
                foreach ($unlisted as $m) {
                    $month = $m->month->format('Y-m');
                    $this->list($m, $vendors, $zone);
                    if (now()->gte($until)) {
                        return 0;
                    }
                }
            }
        } catch (RuntimeException $e) {
            report($e);
            $s->note($month, ['problem' => mb_substr($e->getMessage(), 0, 500)]);

            return 0;
        }

        // Inside the valley a charge needs no parcel's page, so it shows from the start.
        $open->each(fn (VendorChargeMonth $m) => $this->share($m));
        $read = 0;
        $failed = [];
        foreach ($open as $m) {
            // One that failed goes to the back, so it never holds up the others.
            foreach ($this->unread($m)->orderBy('updated_at')->orderBy('number')->get() as $parcel) {
                if (now()->gte($until) || count($failed) >= self::FAILURES) {
                    break 2;
                }
                try {
                    $this->look($parcel, $zone);
                    $read++;
                } catch (RuntimeException $e) {
                    report($e);
                    $parcel->touch();
                    $failed[] = $parcel;
                }
            }
            $this->share($m);
        }
        // With the DMS itself down none was read, and that is no parcel's fault.
        if ($failed !== [] && ($read > 0 || $this->answers())) {
            array_map(fn (VendorRebateParcel $p) => $p->increment('tries'), $failed);
        }

        return $read;
    }

    private function answers(): bool
    {
        try {
            return $this->dms->lists()['vendors'] !== [];
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return Collection<int, VendorChargeMonth> the chosen vendors' months with something left to read, the month to settle first */
    private function open(string $companyId): Collection
    {
        $kept = VendorRebate::where('company_id', $companyId)->get(['month', 'vendor_key'])->map(fn (VendorRebate $r) => $r->month->toDateString().$r->vendor_key)->all();

        return VendorChargeMonth::where('company_id', $companyId)->where('parcels', '>', 0)
            ->whereIn('vendor_key', VendorRebateRate::where('company_id', $companyId)->pluck('vendor_key'))
            ->orderBy('month')->orderBy('vendor_key')->get()
            ->reject(fn (VendorChargeMonth $m) => in_array($m->month->toDateString().$m->vendor_key, $kept, true))
            ->filter(fn (VendorChargeMonth $m) => $this->short($m) || $this->unread($m)->exists() || $this->unshared($m))->values();
    }

    private function of(VendorChargeMonth $m)
    {
        return VendorRebateParcel::where('company_id', $m->company_id)->whereDateOn('month', $m->month->toDateString())->where('vendor_key', $m->vendor_key);
    }

    private function unread(VendorChargeMonth $m)
    {
        return $this->of($m)->whereNull('read_at')->where('tries', '<', VendorRebateParcel::TRIES);
    }

    /** Nothing is left to read, and the run ended before the charges were worked out. */
    private function unshared(VendorChargeMonth $m): bool
    {
        return $this->of($m)->whereNotNull('read_at')->whereNull('charge')->exists() && ! $this->unread($m)->exists();
    }

    /** Not all of its invoices' parcels are known, and the list wasn't asked since the invoices were read. */
    private function short(VendorChargeMonth $m): bool
    {
        return $m->listed_at === null && $this->of($m)->count() < $m->parcels;
    }

    /** @param  array<string, string>  $vendors  the DMS's, id => name */
    private function list(VendorChargeMonth $m, array $vendors, string $zone): void
    {
        $invoices = collect($m->invoices)->keyBy('number');
        // One shop can have an account in two branches.
        $ids = array_keys(array_filter($vendors, fn (string $name) => VendorName::key($name) === $m->vendor_key));
        $from = CarbonImmutable::parse($invoices->min('issued_on'), $zone);
        $to = CarbonImmutable::parse($invoices->max('issued_on'), $zone);
        for ($n = 1; $n <= self::MONTHS_BEFORE && $this->short($m); $n++) {
            [$from, $until] = [$from->subDays(30), $n === 1 ? $to : $from->subDay()];
            $this->take($m, $ids, $invoices, $from, $until);
        }
        $m->update(['listed_at' => now()]);
    }

    private function take(VendorChargeMonth $m, array $ids, Collection $invoices, CarbonImmutable $from, CarbonImmutable $to): void
    {
        foreach ($ids as $id) {
            foreach ($this->dms->parcelsOf((string) $id, $from, $to, self::PAGES) as $p) {
                $invoice = preg_match('/^invoiced\s*#\s*(\d+)$/i', trim($p->status), $found) ? $invoices->get($found[1]) : null;
                if ($invoice === null || ! preg_match('#/view/(\d+)$#', $p->url, $page)) {
                    continue;
                }
                VendorRebateParcel::firstOrCreate(['company_id' => $m->company_id, 'month' => $m->month->toDateString(), 'number' => $p->tracking], [
                    'vendor_key' => $m->vendor_key, 'page' => $page[1], 'invoice' => $found[1], 'invoiced_on' => $invoice['issued_on'],
                    'kind' => str_contains(strtolower($p->area), 'inside') ? 'inside' : VendorRebateParcel::OUTSIDE,
                    'customer' => mb_substr($p->customer, 0, 255), 'phone' => mb_substr($p->phone, 0, 40), 'address' => mb_substr($p->address, 0, 500),
                    'cod' => round((float) str_replace([',', ' '], '', $p->amount), 2), 'created_on' => $p->createdAt?->format('Y-m-d'),
                ]);
            }
        }
    }

    /** What only the parcel's own pages say. */
    private function look(VendorRebateParcel $parcel, string $zone): void
    {
        $at = new StatusReportPackage(tracking: $parcel->number, status: '', url: "/dmsadmin/package/view/{$parcel->page}");
        $html = $this->dms->pageOf($at);
        $parser = new StatusReportParser(new \DateTimeZone($zone));
        $log = $parser->log($html);
        if ($log === null || ! str_contains($html, $parcel->number)) {
            throw new RuntimeException("The DMS page of parcel {$parcel->number} has no log, so it may have changed.");
        }

        $delivered = $day = $charge = $weight = null;
        // The newest entry is first. What happened last decides: a parcel that came back after it was delivered doesn't count.
        foreach ($log as $entry) {
            $status = StatusReportParser::key($entry['status']);
            $done = in_array($status, ['delivered', 'verified', 'invoiced'], true);
            if ($delivered === null && $status !== 'invoiced' && $status !== 'verified') {
                $delivered = ! preg_match('/return|cancel/', $status);
            }
            if ($status === 'delivered' || ($status === 'verified' && $day === null)) {
                $day = $parser->date($entry['at']);
            }
            if ($done && $charge === null && preg_match('/^([\d.]+)\s+([\d,]+(?:\.\d+)?)$/', trim($entry['remark']), $n)) {
                [$weight, $charge] = [(float) $n[1], (float) str_replace(',', '', $n[2])];
            }
            if ($status === 'delivered') {
                break;
            }
        }
        $also = [];
        if ($parcel->kind !== 'inside') {
            $how = $this->dms->howItGoes($at);
            if (($how['delivery_type'] ?? '') === '') {
                throw new RuntimeException("The DMS doesn't say how parcel {$parcel->number} went.");
            }
            $also = ['town' => mb_substr($how['town'], 0, 255) ?: null, 'kind' => $how['delivery_type'] === Verdict::DELIVERY['home'] ? 'home' : 'branch', 'charge' => $charge];
        }
        $weight ??= preg_match('/Package Weight:?\s*([\d.]+)/i', (string) preg_replace('/\s+/', ' ', strip_tags($html)), $n) ? (float) $n[1] : null;
        $parcel->update($also + ['delivered' => $delivered ?? true, 'delivered_at' => $day ? CarbonImmutable::instance($day)->setTimezone(config('app.timezone')) : null, 'weight' => $weight, 'read_at' => now()]);
    }

    /**
     * Parcels with no charge of their own share what their invoice has left, inside and outside the valley apart.
     * One whose page could not be read has its part too, so the others on its invoice still count.
     */
    private function share(VendorChargeMonth $m): void
    {
        foreach ($m->invoices as $invoice) {
            $all = $this->of($m)->where('invoice', $invoice['number'])->get(['id', 'kind', 'charge', 'charge_shared', 'delivered', 'read_at', 'tries']);
            // What came back is on a return invoice, which can have the same number and has charges of its own.
            if ($all->count() > (int) $invoice['parcels']) {
                $all = $all->reject(fn ($p) => $p->read_at !== null && ! $p->delivered);
            }
            foreach ([$all->where('kind', 'inside'), $all->where('kind', '!=', 'inside')] as $n => $some) {
                // One that is still to be read may have its own. Inside the valley none has, so there it is enough to know them all.
                if ($some->contains(fn ($p) => $p->read_at === null && $p->tries < VendorRebateParcel::TRIES) && ! ($n === 0 && $all->count() === (int) $invoice['parcels'])) {
                    continue;
                }
                $without = $some->filter(fn ($p) => $p->charge === null || $p->charge_shared);
                if ($without->isNotEmpty()) {
                    $left = ($n === 0 ? $invoice['inside'] : $invoice['outside']) - $some->diff($without)->sum('charge');
                    $each = round(max(0, $left) / $without->count(), 2);
                    VendorRebateParcel::whereIn('id', $without->filter(fn ($p) => $p->charge !== $each)->pluck('id'))->update(['charge' => $each, 'charge_shared' => true]);
                }
            }
        }
    }
}

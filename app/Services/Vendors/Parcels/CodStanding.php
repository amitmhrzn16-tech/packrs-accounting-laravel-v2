<?php

namespace App\Services\Vendors\Parcels;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsInvoice;
use App\Models\VendorFigures;
use App\Services\Dms\Invoices\InvoiceNumbers;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Which COD a vendor has got and which it still waits for. Reads only.
 *
 * Two systems say "paid": the cashout here, and a mark on the DMS's invoice. The
 * cashout decides, because it is what the team completes when the money goes,
 * and the DMS's marks are set late or not at all. Where the two differ, the line
 * says so. An invoice without a cashout has only the DMS's word, and says that.
 */
final class CodStanding
{
    public const DAYS_BACK = 180;

    public const PAID = 'paid';

    public const UNPAID = 'unpaid';

    /** Collected and not on an invoice yet, still on its way, or nothing to collect. */
    public const NO_INVOICE = 'no_invoice';

    public const ON_THE_WAY = 'on_the_way';

    public const NONE = 'none';

    /**
     * @param  list<string>  $vendors  names
     * @return array{since: string, lines: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function of(Company $company, array $vendors): array
    {
        $since = $company->today()->subDays(self::DAYS_BACK)->toDateString();
        $keys = array_flip(array_map(VendorName::key(...), $vendors));
        $mine = fn ($row) => isset($keys[VendorName::key($row->vendor_name)]);
        $cashouts = CodCashout::where('company_id', $company->id)->where('status', '!=', 'cancelled')->whereDateFrom('date', $since)->with('company')->orderByDesc('date')->get()->filter($mine);
        $invoices = DmsInvoice::where('company_id', $company->id)->whereNull('gone_at')->whereDateFrom('issued_on', $since)->get()->toBase()->filter($mine)->keyBy('number');

        $lines = [];
        $used = [];
        foreach ($cashouts as $c) {
            $numbers = InvoiceNumbers::in($c->reference_no);
            array_push($used, ...$numbers);
            $lines[] = $this->fromCashout($c, $numbers, $invoices->only($numbers)->values());
        }
        foreach ($invoices->except($used) as $i) {
            // A cashout under another spelling of the name pays it too.
            $c = $i->cod_cashout_id ? CodCashout::find($i->cod_cashout_id) : null;
            if ($c !== null && $c->status !== 'cancelled') {
                $lines[] = $this->fromCashout($c, [$i->number], collect([$i]));
            } elseif ($i->cod > 0) {
                $lines[] = $this->fromInvoice($i);
            }
        }
        usort($lines, fn (array $a, array $b) => [$b['day'], $b['invoices'][0] ?? ''] <=> [$a['day'], $a['invoices'][0] ?? '']);
        $sum = function (string $state) use ($lines): array {
            $some = array_filter($lines, fn (array $l) => $l['state'] === $state);

            return ['count' => count($some), 'cod' => round(array_sum(array_column($some, 'cod')), 2), 'net' => round(array_sum(array_column($some, 'net')), 2)];
        };

        return ['since' => $since, 'lines' => $lines, 'totals' => ['paid' => $sum(self::PAID), 'unpaid' => $sum(self::UNPAID)] + $this->stillOut($company, $keys)];
    }

    /**
     * The COD of one parcel, by the status the DMS's list gives it.
     *
     * @return array{state: string, amount: float, invoice: ?string, paid_on: ?string, note: ?string}
     */
    public function ofParcel(Company $company, string $status, float $amount, string $vendor, ?bool $cameBack = null): array
    {
        $invoiced = preg_match('/^invoiced\s*#\s*(\d+)$/i', trim($status), $m) === 1;
        // One without COD is on the shop's invoice too, for its delivery charge.
        $none = ['state' => self::NONE, 'amount' => $amount, 'invoice' => $invoiced ? $m[1] : null, 'paid_on' => null, 'note' => null];
        $key = StatusReportParser::key($status);
        if ($amount <= 0) {
            return ['note' => 'Nothing to collect on it.'] + $none;
        }
        if ($cameBack || preg_match('/return|cancel/', $key)) {
            return ['note' => 'It came back or was cancelled, so no COD was collected.'] + $none;
        }
        if (! $invoiced) {
            return ['state' => preg_match('/^(delivered|verified|invoiced|online pay)/', $key) ? self::NO_INVOICE : self::ON_THE_WAY] + $none;
        }

        return ['amount' => $amount] + ($this->ofInvoices($company, [$m[1]], $vendor)[$m[1]] ?? ['state' => 'unknown', 'invoice' => $m[1], 'paid_on' => null,
            'note' => 'Accounting has no cashout for this invoice, and its DMS mark was not read.']);
    }

    /**
     * Where some invoices of one vendor stand. Return invoices are numbered apart in the DMS and their numbers
     * overlap, so a number alone is never enough: the vendor has to be the same.
     *
     * @param  list<string>  $numbers
     * @return array<string, array{state: string, invoice: string, paid_on: ?string, note: ?string}>
     */
    public function ofInvoices(Company $company, array $numbers, string $vendor): array
    {
        if ($numbers === []) {
            return [];
        }
        $read = DmsInvoice::where('company_id', $company->id)->whereIn('number', $numbers)->whereNull('gone_at')->get()
            ->filter(fn (DmsInvoice $i) => VendorName::same($i->vendor_name, $vendor))->keyBy('number');
        $paying = [];
        $wanted = array_flip(array_map('strval', $numbers));
        CodCashout::where('company_id', $company->id)->where('status', '!=', 'cancelled')->where(function ($q) use ($numbers, $read) {
            foreach ($numbers as $n) {
                $q->orWhere('reference_no', 'like', "%{$n}%");
            }
            $q->orWhereIn('id', $read->pluck('cod_cashout_id')->filter()->all());
        })->get()->each(function (CodCashout $c) use (&$paying, $wanted, $vendor, $read) {
            foreach (InvoiceNumbers::in($c->reference_no) as $n) {
                // Under another spelling only when the reading tied the two together.
                if (isset($wanted[$n]) && (VendorName::same($c->vendor_name, $vendor) || $read->get($n)?->cod_cashout_id === $c->id)) {
                    $paying[$n] = $c;
                }
            }
        });
        $found = [];
        foreach ($numbers as $n) {
            $line = isset($paying[$n]) ? $this->fromCashout($paying[$n], [$n], collect([$read->get($n)])->filter()->values()) : ($read->has($n) ? $this->fromInvoice($read->get($n)) : null);
            if ($line !== null) {
                $found[$n] = ['state' => $line['state'], 'invoice' => (string) $n, 'paid_on' => $line['paid_on'], 'note' => $line['note']];
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $numbers
     * @param  Collection<int, DmsInvoice>  $invoices
     */
    private function fromCashout(CodCashout $c, array $numbers, Collection $invoices): array
    {
        $paid = $c->status === 'completed';
        $on = $paid ? ($c->approved_at ? Carbon::parse($c->approved_at)->setTimezone($c->company->timezoneName())->toDateString() : null) : null;
        $note = null;
        if (! $paid && $invoices->contains(fn (DmsInvoice $i) => $i->paid_in_dms)) {
            $note = 'The DMS says paid, and the cashout in accounting still waits.';
            // Its mark was read after the cashout was completed, so it is not just old.
        } elseif ($paid && $c->approved_at && $invoices->contains(fn (DmsInvoice $i) => ! $i->paid_in_dms && $i->read_at?->gt($c->approved_at))) {
            $note = 'Paid in accounting, and the DMS still says unpaid.';
        }
        $collected = (float) $c->total_cod_payment ?: (float) $c->collection_amount;

        return [
            'state' => $paid ? self::PAID : self::UNPAID, 'invoices' => $numbers, 'day' => $c->date->toDateString(), 'parcels' => $invoices->isEmpty() ? null : $invoices->sum('parcels'),
            'cod' => round($collected, 2), 'net' => $c->net_payable, 'paid_on' => $on, 'from' => 'cashout', 'note' => $note,
        ];
    }

    private function fromInvoice(DmsInvoice $i): array
    {
        return [
            'state' => $i->paid_in_dms ? self::PAID : self::UNPAID, 'invoices' => [$i->number], 'day' => $i->issued_on->toDateString(), 'parcels' => $i->parcels,
            'cod' => $i->cod, 'net' => max(0, $i->total()), 'paid_on' => null, 'from' => 'dms',
            'note' => $i->paid_in_dms ? 'Only the DMS says so: accounting has no cashout for it.' : 'No cashout in accounting yet.',
        ];
    }

    /** What is on no invoice yet, from the COD report's last month. Null when nobody reads it. @param array<string, int> $keys */
    private function stillOut(Company $company, array $keys): array
    {
        $kept = VendorFigures::where('company_id', $company->id)->first();
        $mine = array_filter($kept?->lines ?? [], fn (array $l) => isset($keys[VendorName::key($l['name'])]));

        return ['no_invoice' => $mine === [] || ! isset(reset($mine)['cod_ready']) ? null : round(array_sum(array_column($mine, 'cod_ready')), 2),
            'on_the_way' => $mine === [] ? null : round(array_sum(array_column($mine, 'cod_on_the_way')), 2), 'figures_read_at' => $mine === [] ? null : $kept->read_at?->toIso8601String()];
    }
}

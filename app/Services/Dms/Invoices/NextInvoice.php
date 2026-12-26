<?php

namespace App\Services\Dms\Invoices;

use App\Models\Company;
use App\Models\DmsInvoice;
use App\Models\Vendor;
use App\Models\VendorInvoiceDay;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;

/**
 * When each vendor's next DMS invoice is due.
 *
 * The first of its usual days after its last invoice. Days a person set win
 * over the learnt ones. A vendor with no usual day is likely due when as many
 * days have passed as usually do. That is only a rough guess, so it is never
 * called late, and one that was hardly ever invoiced has no due day at all.
 */
class NextInvoice
{
    private CarbonImmutable $today;

    /** @var array<string, list<string>> vendor => weekdays a person set */
    private array $set = [];

    /** @var array<string, VendorInvoiceDay> */
    private array $learnt = [];

    /** @var list<string> the weekdays invoices are made on at all, so nothing is guessed for a Saturday */
    private array $working = [];

    /** @var array<string, string> vendor => the day of its last invoice */
    private array $last = [];

    public function __construct(Company $company, private readonly \Closure $nameOf)
    {
        $this->today = $company->today()->toImmutable();
        foreach (Vendor::where('company_id', $company->id)->get() as $v) {
            if ($v->payment_days_list !== []) {
                $this->set[VendorName::key($v->name)] = $v->payment_days_list;
            }
        }
        foreach (VendorInvoiceDay::where('company_id', $company->id)->get() as $u) {
            $this->learnt[VendorName::key($u->vendor_name)] = $u;
            $this->last[VendorName::key($u->vendor_name)] = $u->last_issued_on->toDateString();
            $this->working = array_values(array_unique([...$this->working, ...array_keys($u->days)]));
        }
        // Nobody has a usual day: any day will do.
        $this->working = $this->working ?: ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        foreach (DmsInvoice::where('company_id', $company->id)->whereNull('gone_at')->get(['vendor_name', 'issued_on']) as $i) {
            $key = VendorName::key(($this->nameOf)($i->vendor_name));
            $this->last[$key] = max($this->last[$key] ?? '', $i->issued_on->toDateString());
        }
    }

    /**
     * @return array{state: 'late'|'today'|'likely'|'later'|'none', on: ?string, last: ?string, days: list<string>, every: ?int}
     */
    public function of(string $vendor): array
    {
        $key = VendorName::key(($this->nameOf)($vendor));
        $habit = $this->learnt[$key] ?? null;
        $days = $this->set[$key] ?? array_keys($habit->days ?? []);
        $every = $days === [] ? $habit?->every_days : null;
        $last = $this->last[$key] ?? null;

        $on = match (true) {
            // Never invoiced here before, so from today on.
            $days !== [] => $this->firstOf($days, $last ? CarbonImmutable::parse($last)->addDay() : $this->today),
            $every !== null && $last !== null => $this->firstOf($this->working, CarbonImmutable::parse($last)->addDays(max(1, $every))),
            default => null,
        };
        $date = $on?->toDateString();

        return [
            'state' => match (true) {
                $date === null => 'none',
                $date > $this->today->toDateString() => 'later',
                $days === [] => 'likely',
                $date < $this->today->toDateString() => 'late',
                default => 'today',
            },
            'on' => $date, 'last' => $last, 'days' => array_values($days), 'every' => $every,
        ];
    }

    /** @param  list<string>  $days */
    private function firstOf(array $days, CarbonImmutable $from): ?CarbonImmutable
    {
        foreach (range(0, 6) as $n) {
            if (in_array($from->addDays($n)->format('l'), $days, true)) {
                return $from->addDays($n);
            }
        }

        return null;
    }
}

<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\VendorInvoiceDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * On which weekdays each vendor is paid, learnt from the DMS.
 *
 * A vendor is paid on its invoice, so the days its invoices were made over the
 * last six months are its payment days. Learnt again every week, so a vendor
 * moved from Monday to Tuesday moves here too. A vendor without a habit gets no
 * day, only the number of days that usually pass between two of its invoices.
 */
class UsualInvoiceDays
{
    private const WEEKS = 26;

    private const LEARN_EVERY_DAYS = 7;

    /**
     * How often a weekday must have had an invoice to count, and how many
     * times at the least. Held against 26 Nov to 25 Dec 2026, knowing only
     * what came before: four of five days it expected had the invoice.
     */
    private const SHARE = 0.6;

    private const TIMES = 3;

    /** A habit not seen on any of the last three such weekdays has ended. */
    private const RECENT = 3;

    /** Invoices needed before the days between them say anything. */
    private const GAPS = 4;

    /** Fewer invoices than this in a day is not a day of invoicing, as on a holiday. */
    private const WORKING_DAY = 5;

    public function __construct(private readonly InvoiceReader $reader, private readonly CashoutsFromInvoices $filler) {}

    public function due(CashoutInvoiceSetting $s): bool
    {
        return ! $s->days_tried_at?->isSameDay(now())
            && ($s->days_learnt_at === null || $s->days_learnt_at->lte(now()->subDays(self::LEARN_EVERY_DAYS)));
    }

    /** @return int how many vendors have usual days */
    public function learn(CashoutInvoiceSetting $setting): int
    {
        // Tried once a day, so a panel that is down is not asked every minute.
        $setting->update(['days_tried_at' => now()]);
        $company = $setting->company;
        $config = CashoutsFromInvoices::courierConfig($company->id)
            ?? throw new RuntimeException('This company has no DMS connection to read invoices from.');

        // Up to yesterday, because today's invoices are still being made.
        $to = $company->today()->toImmutable()->subDay();
        $read = $this->reader->inParts($config, $to->subWeeks(self::WEEKS)->addDay()->toDateString(), $to->toDateString());
        if ($read === []) {
            // Nothing to learn from. What was learnt before stays, and tomorrow it asks again.
            return 0;
        }

        $found = $this->habits($read);
        $nameOf = $this->filler->namer($company->id);
        DB::transaction(function () use ($company, $found, $nameOf) {
            VendorInvoiceDay::where('company_id', $company->id)->delete();
            foreach ($found as $dmsName => $habit) {
                VendorInvoiceDay::updateOrCreate(['company_id' => $company->id, 'vendor_name' => $nameOf($dmsName)], $habit);
            }
        });
        $setting->update(['days_learnt_at' => now()]);

        return count(array_filter($found, fn (array $h) => $h['days'] !== []));
    }

    /**
     * @param  list<array<string, mixed>>  $invoices
     * @return array<string, array{days: array<string, array{int, int}>, invoices: int, last_issued_on: string, every_days: ?int}>
     */
    public function habits(array $invoices): array
    {
        $all = collect($invoices);
        // On a small panel a day of two invoices is a working day too.
        $perDay = $all->countBy('issued_on');
        $enough = min(self::WORKING_DAY, max(1, (int) ceil($perDay->median() / 4)));
        $working = $perDay->filter(fn (int $n) => $n >= $enough)->keys()->sort()->values()
            ->groupBy(fn (string $day) => CarbonImmutable::parse($day)->format('l'));

        $habits = [];
        foreach ($all->groupBy('vendor_name') as $vendor => $rows) {
            $had = $rows->pluck('issued_on')->unique()->sort()->values();
            $days = [];
            foreach ($working as $weekday => $dates) {
                // Counted from the vendor's first invoice, so a new one is not held to weeks before it came.
                $could = $dates->filter(fn (string $d) => $d >= $had->first())->values();
                $did = $could->intersect($had);
                if ($did->count() >= self::TIMES && $did->count() / $could->count() >= self::SHARE
                    && $could->take(-self::RECENT)->intersect($had)->isNotEmpty()) {
                    $days[$weekday] = [$did->count(), $could->count()];
                }
            }
            $habits[$vendor] = [
                'days' => $days, 'invoices' => $rows->count(), 'last_issued_on' => $had->last(),
                'every_days' => $days === [] ? $this->every($had) : null,
            ];
        }

        return $habits;
    }

    /**
     * The middle one of a vendor's last gaps, once there are enough to tell.
     * A rough guess: it is a reason to look at the vendor, not a day it is owed.
     *
     * @param  Collection<int, string>  $had
     */
    private function every(Collection $had): ?int
    {
        if ($had->count() < self::GAPS) {
            return null;
        }
        $last = $had->take(-9)->values();

        return (int) round($last->skip(1)->values()->map(fn (string $day, int $i) => CarbonImmutable::parse($last[$i])->diffInDays($day))->median());
    }
}

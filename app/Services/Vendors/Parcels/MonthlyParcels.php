<?php

namespace App\Services\Vendors\Parcels;

use App\Models\Company;
use App\Models\VendorActivity;
use App\Models\VendorMonth;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * How many parcels each vendor made in each of the last months, for the client
 * pages of the marketing site.
 *
 * The DMS's COD report counts any stretch of days, all vendors on one page, so a
 * month is one request. Past months are read once. One month is read in a run,
 * and only while the marketing site asks for vendors' activity. Reads only.
 */
class MonthlyParcels
{
    public const MONTHS = 13;

    /** Every vendor on one page: the panel adds them all up again for each page. */
    private const PAGE = 2000;

    /** A month that is running, or has just ended, still changes. */
    private const AGAIN_HOURS = 20;

    /** The DMS is left alone at night. */
    private const OPEN = [8, 22];

    private const SETTLES_DAYS = 10;

    private const TRY_AGAIN_MINUTES = 60;

    private const FORGET_AFTER_DAYS = 2;

    /**
     * @param  list<string>  $vendors  names
     * @return array{months: list<array{month: string, parcels: ?int, cancelled: ?int, charges: ?float, whole: bool}>, read_at: ?string} the oldest first. Null where the month was not read yet
     */
    public function answer(Company $company, array $vendors): array
    {
        $keys = array_unique(array_map(VendorName::key(...), $vendors));
        $read = VendorMonth::where('company_id', $company->id)->get()->keyBy(fn (VendorMonth $m) => $m->month->format('Y-m'));
        $now = $company->today()->format('Y-m');
        $months = [];
        foreach ($this->months($company) as $month) {
            $lines = $read->get($month)?->lines;
            $sum = fn (int $i) => array_sum(array_map(fn (string $k) => $lines[$k][$i] ?? 0, $keys));
            $months[] = ['month' => $month, 'parcels' => $lines === null ? null : (int) $sum(0), 'cancelled' => $lines === null ? null : (int) $sum(1),
                'charges' => $lines === null ? null : round($sum(2), 2), 'whole' => $month !== $now];
        }

        return ['months' => $months, 'read_at' => $read->get($now)?->read_at?->toIso8601String()];
    }

    /** One month a run: the running one first, then the newest that is missing. */
    public function read(VendorActivity $asked): bool
    {
        if ($asked->asked_at->lte(now()->subDays(self::FORGET_AFTER_DAYS))) {
            return false;
        }
        $company = $asked->company;
        $hour = now($company->timezoneName())->hour;
        if ($hour < self::OPEN[0] || $hour >= self::OPEN[1]) {
            return false;
        }
        $had = VendorMonth::where('company_id', $company->id)->get()->keyBy(fn (VendorMonth $m) => $m->month->format('Y-m'));
        foreach (array_reverse($this->months($company)) as $month) {
            if ($this->due($company, $month, $had->get($month))) {
                return $this->readMonth($company, $month);
            }
        }

        return false;
    }

    private function due(Company $company, string $month, ?VendorMonth $had): bool
    {
        if ($had?->tried_at?->gt(now()->subMinutes(self::TRY_AGAIN_MINUTES)) && $had->problem !== null) {
            return false;
        }
        if ($had?->read_at === null) {
            return true;
        }
        $settled = CarbonImmutable::parse("{$month}-01", $company->timezoneName())->addMonth()->addDays(self::SETTLES_DAYS);

        return $had->read_at->lt($settled) && $had->read_at->lte(now()->subHours(self::AGAIN_HOURS));
    }

    private function readMonth(Company $company, string $month): bool
    {
        $first = CarbonImmutable::parse("{$month}-01");
        $kept = VendorMonth::where('company_id', $company->id)->whereDateOn('month', $first->toDateString())->first() ?? new VendorMonth(['company_id' => $company->id, 'month' => $first->toDateString()]);
        $kept->fill(['tried_at' => now()])->save();
        try {
            $config = CashoutsFromInvoices::courierConfig($company->id);
            $client = $config ? app(DmsClientFactory::class)->for($config) : null;
            if (! $client instanceof ScrapingDmsClient) {
                throw new RuntimeException('The DMS connection is not set up in accounting.');
            }
            $to = min($first->endOfMonth()->toDateString(), $company->today()->toDateString());
            $lines = $this->lines($client->fetchCodReport($config, $first->toDateString(), $to, null, self::PAGE)['rows']);
            // On the first morning of a month nobody may have sent one yet. A past month without any is a fault.
            if ($lines === [] && $month !== $company->today()->format('Y-m')) {
                throw new RuntimeException('The DMS showed no vendors in its COD report.');
            }
            $kept->update(['lines' => $lines, 'read_at' => now(), 'problem' => null]);

            return true;
        } catch (\Throwable $e) {
            $kept->update(['problem' => mb_substr($e->getMessage(), 0, 500)]);
            report($e);

            return false;
        }
    }

    /** @param list<array<string, mixed>> $rows @return array<string, array{int, int, float}> parcels, cancelled, delivery charges. Two accounts of one name are one shop */
    private function lines(array $rows): array
    {
        $n = fn (array $r, string $k): float => (float) str_replace(',', '', (string) ($r[$k] ?? 0));
        $lines = [];
        foreach ($rows as $r) {
            $key = VendorName::key((string) $r['vendor_name']);
            $had = $lines[$key] ?? [0, 0, 0.0];
            $lines[$key] = [$had[0] + (int) $n($r, 'total_packages'), $had[1] + (int) $n($r, 'total_cancelled_packages'),
                round($had[2] + $n($r, 'total_delivery_charges_earned') + $n($r, 'total_pending_delivery_charges'), 2)];
        }

        return $lines;
    }

    /** @return list<string> the oldest first, the running one last */
    private function months(Company $company): array
    {
        $now = $company->today()->toImmutable()->startOfMonth();

        return array_map(fn (int $n) => $now->subMonths($n)->format('Y-m'), range(self::MONTHS - 1, 0));
    }
}

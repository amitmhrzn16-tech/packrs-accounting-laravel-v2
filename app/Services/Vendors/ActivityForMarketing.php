<?php

namespace App\Services\Vendors;

use App\Models\Company;
use App\Models\DmsVendorAccount;
use App\Models\VendorActivity;
use App\Services\Dms\DmsClientFactory;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * When each vendor last sent a parcel, and how many lately against before, for
 * the marketing site to see who stopped and who sends less.
 *
 * It asks the DMS's COD report for four stretches of days. The report counts
 * the parcels made in them, so a day that our own daily reading missed is no
 * gap here. It leaves out a vendor without a parcel, which is why the whole past
 * is asked for too. Reads only, and only while the marketing site keeps asking.
 */
class ActivityForMarketing
{
    /** Long before the DMS's first parcel. */
    private const SINCE = '2020-01-01';

    /** Every vendor on one page: the panel adds them all up again for each page. */
    private const PAGE = 2000;

    /** [first day, last day] counted back from today, and the hours after which it is read again. */
    private const STRETCHES = ['month' => [29, 0, 3], 'ever' => [null, 0, 20], 'before' => [59, 30, 20], 'week' => [6, 0, 1]];

    /** When parcels are entered. At other times nothing changes that is worth asking for. */
    private const OPEN = [8, 22];

    private const TRY_AGAIN_MINUTES = 60;

    /** Marketing asks every hour. Two days of silence means it was switched off there. */
    private const FORGET_AFTER_DAYS = 2;

    public function __construct(private readonly FiguresForMarketing $figures) {}

    /** @return array{read_at: ?string, to: ?string, problem: ?string, vendors: list<array<string, mixed>>} */
    public function answer(Company $company): array
    {
        $kept = VendorActivity::updateOrCreate(['company_id' => $company->id], ['asked_at' => now()]);
        $read = $kept->stretches ?? [];
        // Until all four are here, a vendor would look as if it had stopped or fallen.
        $ready = array_diff_key(self::STRETCHES, $read) === [];

        return [
            'read_at' => $ready ? min(array_column($read, 'read_at')) : null,
            'live_at' => $ready ? $read['week']['read_at'] : null,
            'to' => $ready ? $read['month']['to'] : null,
            'problem' => $kept->problem,
            'vendors' => $ready ? $this->vendors($company->id, $read) : [],
        ];
    }

    /** Reads what is due. What was read before stays when one fails, with the reason beside it. */
    public function read(VendorActivity $kept): int
    {
        if ($kept->asked_at->lte(now()->subDays(self::FORGET_AFTER_DAYS))
            || ($kept->problem !== null && $kept->tried_at?->gt(now()->subMinutes(self::TRY_AGAIN_MINUTES)))) {
            return 0;
        }
        $due = array_filter(array_keys(self::STRETCHES), fn (string $name) => $this->due($kept, $name));
        if ($due === []) {
            return 0;
        }

        $kept->update(['tried_at' => now()]);
        try {
            $config = CashoutsFromInvoices::courierConfig($kept->company_id);
            $client = $config ? app(DmsClientFactory::class)->for($config) : null;
            if (! $client instanceof ScrapingDmsClient) {
                throw new RuntimeException('The DMS connection is not set up in accounting.');
            }
            foreach ($due as $name) {
                [$from, $to] = $this->days($kept->company->today()->toImmutable(), $name);
                $rows = $client->fetchCodReport($config, $from, $to, null, self::PAGE)['rows'];
                if ($rows === []) {
                    throw new RuntimeException('The DMS showed no vendors in its COD report.');
                }
                $kept->update(['stretches' => [$name => ['from' => $from, 'to' => $to, 'read_at' => now()->toIso8601String(), 'lines' => $this->lines($rows)]] + ($kept->stretches ?? [])]);
            }
            $kept->update(['problem' => null]);
        } catch (\Throwable $e) {
            // Only our own sentences go to another system. The rest is for the log here.
            $kept->update(['problem' => $e::class === RuntimeException::class ? mb_substr($e->getMessage(), 0, 500) : 'The DMS could not be read.']);
            report($e);
        }

        return count($due);
    }

    private function due(VendorActivity $kept, string $name): bool
    {
        $had = $kept->stretches[$name] ?? null;
        if ($had === null) {
            return true;
        }
        $now = $kept->company->now();

        return $now->hour >= self::OPEN[0] && $now->hour < self::OPEN[1]
            && CarbonImmutable::parse($had['read_at'])->lte(now()->subHours(self::STRETCHES[$name][2]));
    }

    /** @return array{string, string} */
    private function days(CarbonImmutable $today, string $name): array
    {
        [$from, $to] = self::STRETCHES[$name];

        return [$from === null ? self::SINCE : $today->subDays($from)->toDateString(), $today->subDays($to)->toDateString()];
    }

    /**
     * One line for each shop. Two DMS accounts of one name are one shop: the old
     * one would otherwise stand in the list as a vendor that stopped.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{string, int, ?string, float}> name, parcels, last parcel, delivery charges
     */
    private function lines(array $rows): array
    {
        $n = fn (array $r, string $k): float => (float) str_replace(',', '', (string) ($r[$k] ?? 0));
        $lines = [];
        foreach ($rows as $r) {
            $key = VendorName::key((string) $r['vendor_name']);
            $last = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($r['last_package_created_date'] ?? ''), $day) ? $day[0] : null;
            $had = $lines[$key] ?? ['', 0, null, 0.0];
            $lines[$key] = [
                $last >= $had[2] ? VendorName::withoutBranch((string) $r['vendor_name']) : $had[0],
                $had[1] + (int) $n($r, 'total_packages'),
                max($last, $had[2]),
                round($had[3] + $n($r, 'total_delivery_charges_earned') + $n($r, 'total_pending_delivery_charges'), 2),
            ];
        }

        return $lines;
    }

    /**
     * @param  array<string, array<string, mixed>>  $read
     * @return list<array<string, mixed>>
     */
    private function vendors(string $companyId, array $read): array
    {
        $phones = $this->figures->phones($companyId);
        // Also those that signed up and never sent: the report doesn't know them.
        $names = DmsVendorAccount::where('company_id', $companyId)->where('is_active', true)->pluck('vendor_name')
            ->mapWithKeys(fn (string $name) => [VendorName::key($name) => VendorName::withoutBranch($name)])->all();
        foreach (['ever', 'before', 'month', 'week'] as $stretch) {
            foreach ($read[$stretch]['lines'] as $key => $line) {
                $names[$key] = $line[0];
            }
        }
        $of = fn (string $stretch, string|int $key, int $i, mixed $none = 0) => $read[$stretch]['lines'][$key][$i] ?? $none;
        $vendors = [];
        foreach ($names as $key => $name) {
            if ((string) $key === '') {
                continue;
            }
            $vendors[] = [
                'name' => $name,
                'phone' => $phones[$key] ?? null,
                // The stretches are read at different hours, so the newest word counts.
                'last_parcel_on' => max($of('ever', $key, 2, null), $of('before', $key, 2, null), $of('month', $key, 2, null), $of('week', $key, 2, null)),
                'week' => $of('week', $key, 1),
                'month' => max($of('month', $key, 1), $of('week', $key, 1)),
                'before' => $of('before', $key, 1),
                'ever' => max($of('ever', $key, 1), $of('month', $key, 1) + $of('before', $key, 1)),
                'charges_ever' => $of('ever', $key, 3, 0.0),
            ];
        }

        return $vendors;
    }
}

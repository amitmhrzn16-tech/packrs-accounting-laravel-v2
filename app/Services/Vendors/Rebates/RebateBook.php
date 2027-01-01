<?php

namespace App\Services\Vendors\Rebates;

use App\Models\Company;
use App\Models\VendorChargeMonth;
use App\Models\VendorRebate;
use App\Models\VendorRebateChange;
use App\Models\VendorRebateRate;
use App\Models\VendorRebateSetting;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Each vendor's rebate for a month, from its DMS invoices and the amounts set.
 *
 * The amounts are kept here once. Accounting's page and the marketing site both
 * read and set these, and each change carries the version it was made on, so
 * two people can't overwrite each other unseen.
 *
 * A month is worked out again until it is approved. Approving keeps it as it
 * was. Nothing is paid, entered in the books or taken off a cashout from here.
 */
class RebateBook
{
    public const MONTHS_BACK = 12;

    private const CHANGES_SHOWN = 10;

    /** @return array<string, mixed> */
    public function month(Company $company, ?string $month = null): array
    {
        $s = VendorRebateSetting::for($company->id);
        $now = $company->today()->toImmutable()->startOfMonth();
        // Opened in the first days of a month, the one that just ended is the one to settle.
        $month ??= ($company->today()->day <= 10 ? $now->subMonth() : $now)->format('Y-m');
        $first = CarbonImmutable::parse("{$month}-01");
        $read = $s->reading($month);

        return [
            'on' => $s->enabled,
            'setting' => $this->setting($s),
            'month' => $month,
            'over' => $this->isOver($company, $month),
            // All of it was there when it was last read.
            'whole' => $read['read_at'] !== null && CarbonImmutable::parse($read['read_at'])->setTimezone($company->timezoneName())->gte($first->shiftTimezone($company->timezoneName())->addMonth()),
            'reading' => ['read_at' => $read['read_at'], 'problem' => $read['problem'], 'waiting' => $read['wanted_at'] !== null || ($s->enabled && $read['read_at'] === null && $read['problem'] === null && $month >= $now->subMonth()->format('Y-m'))],
            'months' => array_map(fn (int $n) => ['month' => $m = $now->subMonths($n)->format('Y-m'), 'read' => $s->reading($m)['read_at'] !== null], range(0, self::MONTHS_BACK)),
            ...$this->rows($company, $s, $first),
            'changes' => VendorRebateChange::where('company_id', $company->id)->latest()->orderByDesc('id')->limit(self::CHANGES_SHOWN)->get()
                ->map(fn (VendorRebateChange $c) => $c->only(['vendor_name', 'was', 'now', 'changed_by', 'changed_in']) + ['at' => $c->created_at->toIso8601String()])->all(),
        ];
    }

    private function setting(VendorRebateSetting $s): array
    {
        return ['unit' => $s->unit, 'steps' => $s->steps ?? [], 'version' => $s->version];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, int|float>} */
    private function rows(Company $company, VendorRebateSetting $s, CarbonImmutable $month): array
    {
        $rule = new RebateRule($s->unit, $s->steps ?? []);
        $own = VendorRebateRate::where('company_id', $company->id)->get()->keyBy('vendor_key');
        $kept = VendorRebate::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())->with('approver:id,name')->get()->keyBy('vendor_key');
        $charged = VendorChargeMonth::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())->get()->keyBy('vendor_key');

        $rows = $charged->keys()->concat($kept->keys())->unique()->map(function (string $key) use ($rule, $own, $kept, $charged) {
            $c = $charged->get($key);
            $k = $kept->get($key);
            $rate = $own->get($key)?->only(['unit', 'rate']);
            $now = $c ? $rule->of($c->parcels, $c->charges(), $rate) : null;
            $parcels = $k->parcels ?? $c->parcels;
            $charges = $k->charges ?? $c->charges();
            $amount = $k->amount ?? $now['amount'];

            return [
                'key' => $key, 'vendor' => $k->vendor_name ?? $c->vendor_name,
                'parcels' => $parcels, 'charges' => $charges, 'average' => $parcels > 0 ? round($charges / $parcels, 2) : 0,
                'inside' => $c?->inside_charge, 'outside' => $c?->outside_charge, 'invoices' => $c->invoices ?? [],
                'unit' => $k->unit ?? $now['unit'], 'rate' => $k->rate ?? $now['rate'], 'from' => $k ? null : $now['from'],
                'own' => $rate, 'capped' => ! $k && $now['capped'], 'next' => $k ? null : $now['next'],
                'rebate' => $amount, 'kept' => round($charges - $amount, 2),
                'state' => $k === null ? 'open' : ($k->given_on ? 'given' : 'approved'),
                'id' => $k?->id, 'approved_by' => $k?->approver?->name, 'approved_at' => $k?->approved_at->toIso8601String(),
                'given_on' => $k?->given_on?->toDateString(), 'given_note' => $k?->given_note,
                // The DMS's invoices changed after the approval. It stands until somebody takes it back.
                'since' => $k && $c && ($c->parcels !== $k->parcels || $c->charges() !== $k->charges) ? ['parcels' => $c->parcels, 'charges' => $c->charges()] : null,
            ];
        })->sortBy([['rebate', 'desc'], ['charges', 'desc'], ['vendor', 'asc']])->values();
        $sum = fn (string $f, ?string $state = null) => round($rows->when($state, fn ($r) => $r->where('state', $state))->sum($f), 2);

        return ['rows' => $rows->all(), 'totals' => [
            'vendors' => $rows->count(), 'with_rebate' => $rows->where('rebate', '>', 0)->count(), 'parcels' => (int) $sum('parcels'),
            'charges' => $sum('charges'), 'rebate' => $sum('rebate'), 'kept' => $sum('kept'),
            'open' => $sum('rebate', 'open'), 'approved' => $sum('rebate', 'approved'), 'given' => $sum('rebate', 'given'),
        ]];
    }

    /**
     * The amounts for every vendor.
     *
     * @param  list<array{from: int|string, rate: float|string}>  $steps
     */
    public function set(Company $company, int $version, string $unit, array $steps, string $by, string $in): void
    {
        $steps = collect($steps)->map(fn (array $s) => ['from' => (int) $s['from'], 'rate' => round((float) $s['rate'], 2)])->sortBy('from')->values()->all();
        $this->change($company, $version, function (VendorRebateSetting $s) use ($company, $unit, $steps, $by, $in) {
            [$was, $now] = [RebateRule::words($s->unit, $s->steps ?? []), RebateRule::words($unit, $steps)];
            $s->fill(['unit' => $unit, 'steps' => $steps]);
            $this->log($company, null, $was, $now, $by, $in);
        });
    }

    /** One vendor's own amount, nought for none at all, or null to have the same as everybody. */
    public function setFor(Company $company, int $version, string $vendor, ?string $unit, ?float $rate, string $by, string $in): void
    {
        $key = VendorName::key($vendor);
        $known = VendorChargeMonth::where('company_id', $company->id)->where('vendor_key', $key)->latest('month')->value('vendor_name');
        if ($known === null) {
            throw new RuntimeException('That vendor has no invoices here yet.');
        }
        $this->change($company, $version, function () use ($company, $key, $known, $unit, $rate, $by, $in) {
            $had = VendorRebateRate::where('company_id', $company->id)->where('vendor_key', $key)->first();
            $was = $had ? RebateRule::amount($had->unit, $had->rate) : 'the same as everybody';
            if ($rate === null) {
                $had?->delete();
            } else {
                ($had ?? new VendorRebateRate(['company_id' => $company->id, 'vendor_key' => $key]))->fill(['vendor_name' => $known, 'unit' => $unit ?? RebateRule::PARCEL, 'rate' => round($rate, 2)])->save();
            }
            $this->log($company, $known, $was, $rate === null ? 'the same as everybody' : RebateRule::amount($unit ?? RebateRule::PARCEL, $rate), $by, $in);
        });
    }

    /** Only on what the person saw: with a newer version somebody else was first. */
    private function change(Company $company, int $version, \Closure $do): void
    {
        DB::transaction(function () use ($company, $version, $do) {
            VendorRebateSetting::firstOrCreate(['company_id' => $company->id]);
            $s = VendorRebateSetting::where('company_id', $company->id)->lockForUpdate()->firstOrFail();
            if ($s->version !== $version) {
                throw new ChangedMeanwhile('The amounts were changed by somebody else just now. Here are the new ones.');
            }
            $do($s);
            $s->version++;
            $s->save();
        });
    }

    private function log(Company $company, ?string $vendor, string $was, string $now, string $by, string $in): void
    {
        if ($was !== $now) {
            VendorRebateChange::create(['company_id' => $company->id, 'vendor_name' => $vendor, 'was' => mb_substr($was, 0, 500), 'now' => mb_substr($now, 0, 500),
                'changed_by' => mb_substr($by, 0, 160), 'changed_in' => $in]);
        }
    }

    /**
     * Keep some vendors' rebates of a month as they are now.
     *
     * @param  list<string>  $keys
     * @return int how many
     */
    public function approve(Company $company, string $month, int $version, array $keys, string $userId): int
    {
        return DB::transaction(function () use ($company, $month, $version, $keys, $userId) {
            $s = VendorRebateSetting::where('company_id', $company->id)->lockForUpdate()->first();
            $book = $this->month($company, $month);
            if (! $s?->enabled) {
                throw new RuntimeException('Vendor rebates are switched off.');
            }
            if ($s->version !== $version) {
                throw new ChangedMeanwhile('The amounts were changed by somebody else just now. Look at the new figures first.');
            }
            if (! $book['over']) {
                throw new RuntimeException('This month is not over yet, so its parcels are not all in.');
            }
            if (! $book['whole']) {
                throw new RuntimeException('The DMS has not been read since this month ended. Press Read now first.');
            }
            $rows = collect($book['rows'])->where('state', 'open')->where('rebate', '>', 0)->whereIn('key', $keys);
            foreach ($rows as $r) {
                VendorRebate::create(['company_id' => $company->id, 'month' => "{$month}-01", 'vendor_key' => $r['key'], 'vendor_name' => $r['vendor'], 'parcels' => $r['parcels'],
                    'charges' => $r['charges'], 'unit' => $r['unit'], 'rate' => $r['rate'], 'amount' => $r['rebate'], 'approved_by' => $userId, 'approved_at' => now()]);
            }

            return $rows->count();
        });
    }

    public function isOver(Company $company, string $month): bool
    {
        return $month < $company->today()->format('Y-m');
    }
}

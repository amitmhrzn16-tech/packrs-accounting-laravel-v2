<?php

namespace App\Services\Vendors\Rebates;

use App\Models\Company;
use App\Models\DmsVendorAccount;
use App\Models\VendorActivity;
use App\Models\VendorChargeMonth;
use App\Models\VendorRebate;
use App\Models\VendorRebateChange;
use App\Models\VendorRebateParcel;
use App\Models\VendorRebateRate;
use App\Models\VendorRebateSetting;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Each vendor's rebate for a month, from its DMS invoices and the amounts set.
 *
 * The amounts are kept here once. Accounting's page and the marketing site both
 * read and set these, and each change carries the version it was made on, so
 * two people can't overwrite each other unseen.
 *
 * Only delivered parcels count, each by how it went: inside the valley, to NCM's
 * branch, or home with NCM. Below the minimum for a month there is no rebate.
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
            ...$this->chosen($company, $first),
            ...$this->rows($company, $s, $first),
            'changes' => VendorRebateChange::where('company_id', $company->id)->latest()->orderByDesc('id')->limit(self::CHANGES_SHOWN)->get()
                ->map(fn (VendorRebateChange $c) => $c->only(['vendor_name', 'was', 'now', 'changed_by', 'changed_in']) + ['at' => $c->created_at->toIso8601String()])->all(),
        ];
    }

    private function setting(VendorRebateSetting $s): array
    {
        return ['unit' => $s->unit, 'minimum' => $s->steps[0]['from'] ?? null, 'steps' => $s->steps ?? [], 'version' => $s->version];
    }

    /**
     * The vendors that get a rebate, and the others to choose from, those with the most parcels of this month first.
     *
     * @return array{chosen: list<array{key: string, vendor: string, own: ?array}>, others: list<array{vendor: string, parcels: int}>}
     */
    private function chosen(Company $company, CarbonImmutable $month): array
    {
        $chosen = VendorRebateRate::where('company_id', $company->id)->orderBy('vendor_key')->get();
        $parcels = VendorChargeMonth::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())->pluck('parcels', 'vendor_key');
        $others = collect($this->names($company))->except($chosen->pluck('vendor_key'))
            ->map(fn (string $name, string|int $key) => ['vendor' => $name, 'parcels' => $parcels[$key] ?? 0])->sortBy([['parcels', 'desc'], ['vendor', 'asc']])->values()->all();

        return ['chosen' => $chosen->map(fn (VendorRebateRate $v) => ['key' => $v->vendor_key, 'vendor' => $v->vendor_name, 'own' => $v->own()])->all(), 'others' => $others];
    }

    /** @return array<string, string> key => name, of every vendor known from the DMS: signed up, seen in its reports or invoiced */
    private function names(Company $company): array
    {
        $names = DmsVendorAccount::where('company_id', $company->id)->where('is_active', true)->pluck('vendor_name')
            ->mapWithKeys(fn (string $name) => [VendorName::key($name) => VendorName::withoutBranch($name)])->all();
        foreach (VendorActivity::where('company_id', $company->id)->first()?->stretches['ever']['lines'] ?? [] as $key => $line) {
            $names[$key] = $line[0];
        }
        $names = VendorChargeMonth::where('company_id', $company->id)->orderBy('month')->pluck('vendor_name', 'vendor_key')->all() + $names;
        unset($names['']);

        return $names;
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, int|float>} */
    private function rows(Company $company, VendorRebateSetting $s, CarbonImmutable $month): array
    {
        $rule = new RebateRule($s->unit, $s->steps ?? []);
        $own = VendorRebateRate::where('company_id', $company->id)->get()->keyBy('vendor_key');
        // Only the chosen vendors, and those approved for this month before they were taken off.
        $kept = VendorRebate::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())->with('approver:id,name')->get()->keyBy('vendor_key');
        $charged = VendorChargeMonth::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())->get()->keyBy('vendor_key');
        $parcels = $this->parcels($company, $month);

        $rows = $charged->keys()->intersect($own->keys())->concat($kept->keys())->unique()->map(function (string|int $key) use ($rule, $own, $kept, $charged, $parcels) {
            $c = $charged->get($key);
            $k = $kept->get($key);
            $rate = $own->get($key)?->own();
            $p = $this->progress($c, $parcels->get($key, collect()));
            $now = $k ? ['unit' => $k->unit, 'minimum' => $k->minimum, 'active' => true, 'split' => $k->split, 'amount' => $k->amount, 'capped' => false, 'below' => 0, 'next' => null]
                // Until every parcel was looked at, half a month would show as a small one.
                : $rule->of($p['ready'] ? $p['counted'] : [], $rate);
            $count = array_sum(array_column($now['split'], 'parcels'));
            $charges = round(array_sum(array_column($now['split'], 'charges')), 2);

            return [
                'key' => (string) $key, 'vendor' => $k->vendor_name ?? $own->get($key)->vendor_name ?? $c->vendor_name,
                'parcels' => $count, 'charges' => $charges, 'average' => $count > 0 ? round($charges / $count, 2) : 0,
                'split' => $now['split'], 'unit' => $now['unit'], 'minimum' => $now['minimum'], 'active' => $now['active'], 'next' => $k || $p['ready'] ? $now['next'] : null,
                'own' => $rate, 'capped' => $now['capped'], 'below' => $now['below'], 'rebate' => $now['amount'], 'kept' => round($charges - $now['amount'], 2),
                'ready' => $k !== null || $p['ready'], 'reading' => Arr::except($p, ['ready', 'counted']), 'invoices' => $c->invoices ?? [],
                'state' => $k === null ? 'open' : ($k->given_on ? 'given' : 'approved'),
                'id' => $k?->id, 'approved_by' => $k?->approver?->name, 'approved_at' => $k?->approved_at->toIso8601String(),
                'given_on' => $k?->given_on?->toDateString(), 'given_note' => $k?->given_note,
                // The DMS's invoices changed after the approval. It stands until somebody takes it back.
                'since' => $k && $c && ($c->parcels !== $k->invoiced || $c->charges() !== $k->invoiced_charges) ? ['parcels' => $c->parcels, 'was' => $k->invoiced] : null,
            ];
        })->sortBy([['rebate', 'desc'], ['charges', 'desc'], ['vendor', 'asc']])->values();
        $sum = fn (string $f, ?string $state = null) => round($rows->when($state, fn ($r) => $r->where('state', $state))->sum($f), 2);

        return ['rows' => $rows->all(), 'totals' => [
            'vendors' => $rows->count(), 'with_rebate' => $rows->where('rebate', '>', 0)->count(), 'parcels' => (int) $sum('parcels'), 'reading' => $rows->where('ready', false)->count(),
            'charges' => $sum('charges'), 'rebate' => $sum('rebate'), 'kept' => $sum('kept'),
            'open' => $sum('rebate', 'open'), 'approved' => $sum('rebate', 'approved'), 'given' => $sum('rebate', 'given'),
        ]];
    }

    /** @return Collection<string, Collection<int, VendorRebateParcel>> by vendor, and in it how many parcels are alike */
    private function parcels(Company $company, CarbonImmutable $month): Collection
    {
        return VendorRebateParcel::where('company_id', $company->id)->whereDateOn('month', $month->toDateString())
            ->selectRaw('vendor_key, kind, charge, delivered, case when read_at is null then 0 else 1 end as done, case when tries >= ? then 1 else 0 end as stuck, count(*) as parcels', [VendorRebateParcel::TRIES])
            ->groupBy('vendor_key', 'kind', 'charge', 'delivered', 'done', 'stuck')->toBase()->get()->groupBy('vendor_key');
    }

    /**
     * How far the reading of a vendor's parcels is.
     *
     * @return array{of: int, read: int, back: int, missing: int, failed: int, ready: bool, counted: list<array{kind: string, charge: float, parcels: int}>}
     */
    private function progress(?VendorChargeMonth $c, Collection $all): array
    {
        $sum = fn (Collection $some) => (int) $some->sum('parcels');
        [$read, $not] = $all->partition(fn ($g) => (int) $g->done === 1);
        [$came, $back] = $read->partition(fn ($g) => (bool) $g->delivered);
        $of = $c->parcels ?? 0;
        $missing = max(0, $of - $sum($all));
        $failed = $sum($not->where('stuck', 1));

        return ['of' => $of, 'read' => $sum($read), 'back' => $sum($back), 'missing' => $missing, 'failed' => $failed,
            'ready' => ($missing === 0 || $c->listed_at !== null) && $sum($not) === $failed && ($failed > 0 || $came->whereNull('charge')->isEmpty()),
            'counted' => $came->whereNotNull('charge')->map(fn ($g) => ['kind' => $g->kind, 'charge' => (float) $g->charge, 'parcels' => (int) $g->parcels])->values()->all()];
    }

    /**
     * The standard amounts, for every chosen vendor without its own. The first step's number of parcels is what a month needs for a rebate at all.
     *
     * @param  list<array{from: int|string, inside: float|string, branch: float|string, home: float|string}>  $steps
     */
    public function set(Company $company, int $version, string $unit, array $steps, string $by, string $in): void
    {
        $steps = $this->inOrder($steps);
        $this->change($company, $version, function (VendorRebateSetting $s) use ($company, $unit, $steps, $by, $in) {
            [$was, $now] = [RebateRule::words($s->unit, $s->steps ?? []), RebateRule::words($unit, $steps)];
            $s->fill(['unit' => $unit, 'steps' => $steps]);
            $this->log($company, null, $was, $now, $by, $in);
        });
    }

    /**
     * Choose vendors to get a rebate, or take them off again. A month that was approved for one stays.
     *
     * @param  list<string>  $vendors
     */
    public function choose(Company $company, int $version, array $vendors, bool $on, string $by, string $in): void
    {
        $names = $this->names($company);
        $keys = array_unique(array_map(fn (string $v) => VendorName::key($v), $vendors));
        if ($on && ($unknown = array_diff($keys, array_map('strval', array_keys($names)))) !== []) {
            throw new RuntimeException('The DMS has no vendor of this name: '.implode(', ', $unknown).'.');
        }
        $this->change($company, $version, function () use ($company, $keys, $names, $on, $by, $in) {
            $had = VendorRebateRate::where('company_id', $company->id)->whereIn('vendor_key', $keys)->get()->keyBy('vendor_key');
            foreach ($keys as $key) {
                $row = $had->get($key);
                if ($on === ($row !== null)) {
                    continue;
                }
                $name = $row->vendor_name ?? $names[$key];
                $on ? VendorRebateRate::create(['company_id' => $company->id, 'vendor_key' => $key, 'vendor_name' => $name]) : $row->delete();
                $this->log($company, $name, $on ? 'no rebate' : 'gets a rebate', $on ? 'gets a rebate' : 'no rebate', $by, $in);
            }
        });
    }

    /**
     * A chosen vendor's own amounts, or null for the standard ones.
     *
     * @param  ?array{unit: string, steps: list<array{from: int|string, inside: float|string, branch: float|string, home: float|string}>}  $own
     */
    public function setFor(Company $company, int $version, string $vendor, ?array $own, string $by, string $in): void
    {
        $this->change($company, $version, function () use ($company, $vendor, $own, $by, $in) {
            $row = VendorRebateRate::where('company_id', $company->id)->where('vendor_key', VendorName::key($vendor))->first()
                ?? throw new RuntimeException('Add this vendor to the rebate list first.');
            $say = fn (?array $o) => $o === null ? 'the standard rates' : RebateRule::words($o['unit'], $o['steps']);
            $was = $say($row->own());
            $row->update(['unit' => $own['unit'] ?? null, 'steps' => $own === null ? null : $this->inOrder($own['steps'])]);
            $this->log($company, $row->vendor_name, $was, $say($row->own()), $by, $in);
        });
    }

    private function inOrder(array $steps): array
    {
        return collect($steps)->map(fn (array $s) => ['from' => (int) $s['from']] + RebateRule::rates($s))->sortBy('from')->values()->all();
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
            $rows = collect($book['rows'])->where('state', 'open')->whereIn('key', $keys);
            if ($rows->contains(fn (array $r) => ! $r['ready'] || $r['reading']['failed'] > 0)) {
                throw new RuntimeException('Not all parcels of this month have been read from the DMS yet, so wait for that first.');
            }
            $rows = $rows->where('rebate', '>', 0);
            foreach ($rows as $r) {
                VendorRebate::create(['company_id' => $company->id, 'month' => "{$month}-01", 'vendor_key' => $r['key'], 'vendor_name' => $r['vendor'], 'parcels' => $r['parcels'],
                    'charges' => $r['charges'], 'unit' => $r['unit'], 'minimum' => $r['minimum'], 'split' => $r['split'], 'amount' => $r['rebate'],
                    'invoiced' => $r['reading']['of'], 'invoiced_charges' => round(array_sum(array_map(fn (array $i) => $i['inside'] + $i['outside'], $r['invoices'])), 2), 'approved_by' => $userId, 'approved_at' => now()]);
            }

            return $rows->count();
        });
    }

    public function isOver(Company $company, string $month): bool
    {
        return $month < $company->today()->format('Y-m');
    }
}

<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\MoneyCheckGap;
use App\Models\MoneyCheckSetting;
use App\Models\Staff;
use App\Services\Banking\BankMatchService;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderStaffMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts the DMS, the riders' entries, Fonepay and the bank statement side by
 * side, and keeps a list of what does not agree.
 *
 * It reads stored rows only: nothing is asked of the DMS, Fonepay or a bank,
 * and no entry is written, changed or approved. The one thing it writes is its
 * own list ({@see MoneyCheckGap}).
 *
 * A difference counts after two days, since riders hand in on the next
 * afternoon and Fonepay may take a day more. Where a statement is missing, a
 * check says it can't tell. It never calls money unpaid for want of a paper.
 */
class MoneyCheck
{
    /** Days a delivery or an entry has before it counts as a difference. */
    public const WAIT = 2;

    /** How far back every night looks. */
    private const LOOK_BACK = 30;

    /** Read before that, and not reported, so the first day has its neighbours. */
    private const LEAD = 6;

    /** And no further than this, however old an open difference is. */
    private const LONGEST = 120;

    /** A line of a Fonepay payment on the statement. */
    private const FONEPAY_LINE = '/FPQR|:\s*IS-\s*\d/i';

    private Company $company;

    private CarbonImmutable $today;

    /** The last day that is judged. */
    private string $until;

    /** The first day that is judged. */
    private CarbonImmutable $from;

    /** The first day that is read. */
    private string $lead;

    public function __construct(private readonly BankMatchService $bank) {}

    /** @return array{open: int, new: int, cleared: int} */
    public function run(MoneyCheckSetting $setting): array
    {
        $this->company = $setting->company;
        $this->today = CarbonImmutable::parse($this->company->today()->toDateString());
        $this->until = $this->today->subDays(self::WAIT)->toDateString();
        $oldest = MoneyCheckGap::where('company_id', $this->company->id)->open()->min('date');
        $this->from = $this->today->subDays(self::LOOK_BACK);
        if ($oldest !== null) {
            $this->from = max(min($this->from, CarbonImmutable::parse($oldest)), $this->today->subDays(self::LONGEST));
        }
        $this->lead = $this->from->subDays(self::LEAD)->toDateString();

        $checks = [MoneyCheckGap::HANDOVER => $this->handovers()];
        $accounts = $this->statements();
        $checks[MoneyCheckGap::FONEPAY] = $this->fonepay($accounts);
        [$checks[MoneyCheckGap::TRANSFER], $checks[MoneyCheckGap::CASHOUT]] = $this->bankChecks($accounts);

        return DB::transaction(function () use ($setting, $checks) {
            $did = $this->keep($checks);
            $setting->update([
                'last_run_at' => now(),
                'note' => null,
                'last_result' => array_map(fn (array $c) => array_diff_key($c, ['gaps' => 1]), $checks),
            ]);

            return $did;
        });
    }

    // ── Delivered against handed in ─────────────────────────────────────────

    /** @return array<string, mixed> */
    private function handovers(): array
    {
        // Days the DMS was read for riders. A day it was not read has nothing to compare.
        $read = DmsRiderSettlement::where('company_id', $this->company->id)
            ->whereDateFrom('date', $this->lead)
            ->distinct()->orderBy('date')->pluck('date')->map(fn ($d) => $this->day($d))->unique()->values();
        if ($read->isEmpty()) {
            return $this->cannot('not_read');
        }

        [$delivered, $names] = $this->delivered($read);
        $entries = $this->handedIn($read->first());
        $gaps = [];
        $matched = $waiting = 0;

        foreach (array_unique([...array_keys($delivered), ...$entries->keys()->all()]) as $person) {
            $theirs = $entries->get($person, collect());
            $rows = $delivered[$person] ?? collect();

            // Parcels the rider handed in by name settle themselves. Where the
            // sum has moved since, the dates decide like any other.
            foreach ($rows->whereNotNull('entry')->groupBy('entry') as $entry => $parcels) {
                $given = $theirs->firstWhere('id', $entry);
                if ($given !== null && abs($given['amount'] - $parcels->sum('amount')) <= RiderHandovers::TOLERANCE) {
                    $theirs = $theirs->reject(fn ($e) => $e['id'] === $entry);
                    $rows = $rows->reject(fn ($p) => $p['entry'] === $entry);
                    $matched++;
                }
            }

            $days = $rows->groupBy('date')->map(fn ($some) => (float) $some->sum('amount'))->all();
            foreach ((new RiderHandovers)->match($days, $theirs->values()->all()) as $f) {
                if ($f['what'] === 'matched') {
                    $matched++;

                    continue;
                }
                $all = [...$f['dates'], ...$f['entry_dates']];
                if ($f['what'] === 'no_delivery' && ! $this->allRead($read, $f['entry_dates'][0])) {
                    continue;
                }
                // Its delivery may still show in the DMS on the day after.
                if (max($all) > $this->until || ($f['what'] === 'no_delivery' && CarbonImmutable::parse(max($all))->addDay()->toDateString() > $this->until)) {
                    $waiting++;

                    continue;
                }
                $first = $f['dates'][0] ?? $f['entry_dates'][0];
                if ($first < $this->from->toDateString()) {
                    continue;
                }
                $notes = $theirs->whereIn('id', $f['entries']);
                $gaps[] = [
                    'gap_key' => $f['dates'] === [] ? "entry:{$f['entries'][0]}" : $this->key($person, $first),
                    'what' => match (true) {
                        $f['what'] !== 'differs' => $f['what'],
                        $f['difference'] < 0 => 'short',
                        default => 'over',
                    },
                    'subject' => $names[$person] ?? $theirs->first()['name'] ?? $person,
                    'staff_id' => $theirs->first()['staff_id'] ?? $rows->first()['staff_id'] ?? null,
                    'date' => $first,
                    'expected' => $f['expected'], 'found' => $f['found'], 'difference' => $f['difference'],
                    'detail' => array_filter([
                        'dates' => $f['dates'],
                        'entry_dates' => $f['entry_dates'],
                        'note' => mb_substr($notes->pluck('note')->filter()->unique()->implode('; '), 0, 300),
                        'pending' => $notes->contains('status', 'pending') ?: null,
                        'not_linked' => ($rows->first()['staff_id'] ?? $theirs->first()['staff_id'] ?? null) === null ?: null,
                    ]),
                ];
            }
        }

        return $this->answer($gaps, $matched, $waiting, max($read->first(), $this->from->toDateString()));
    }

    /** @return array{0: array<string, Collection>, 1: array<string, string>} person => parcels, person => name */
    private function delivered(Collection $read): array
    {
        $matcher = RiderStaffMatcher::forCompany((string) $this->company->id);
        $staff = Staff::where('company_id', $this->company->id)->pluck('name', 'id');
        $who = $names = [];
        $rows = DmsRiderAssignment::where('company_id', $this->company->id)
            ->where(fn ($q) => $q->whereNull('cod_group')->orWhere('cod_group', RiderCodGroup::CASH))
            ->where('is_delivered', true)->where('cod_amount', '>', 0)
            ->whereDateFrom('assigned_date', $read->first())
            ->get(['rider_name', 'rider_key', 'assigned_date', 'delivery_date', 'cod_amount', 'daily_collection_id'])
            ->filter(fn ($p) => $p->delivery_date?->toDateString() === $p->assigned_date->toDateString())
            ->map(function ($p) use ($matcher, $staff, &$who, &$names) {
                $id = $who[$p->rider_key] ??= $matcher->staffIdFor($p->rider_name) ?? '';
                $person = $id !== '' ? $id : 'name:'.$p->rider_key;
                $names[$person] = $id !== '' ? ($staff[$id] ?? $p->rider_name) : $p->rider_name;

                return [
                    'person' => $person, 'staff_id' => $id !== '' ? $id : null, 'date' => $p->assigned_date->toDateString(),
                    'amount' => (float) $p->cod_amount, 'entry' => $p->daily_collection_id,
                ];
            });

        return [$rows->groupBy('person')->all(), $names];
    }

    /** What riders handed in: their own entries, and those the office typed as daily cash for a rider. */
    private function handedIn(string $first): Collection
    {
        // An entry may be dated two days before the DMS's date.
        $from = CarbonImmutable::parse($first)->subDays(2)->toDateString();
        $own = DailyCollection::where('company_id', $this->company->id)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)->with('staff:id,name')->get();
        $office = DailyCashPayment::where('company_id', $this->company->id)
            ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from)
            // Approving a rider's entry writes one of these too. That one is counted already.
            ->whereNotIn('id', DailyCollection::where('company_id', $this->company->id)->whereNotNull('daily_cash_payment_id')->select('daily_cash_payment_id'))
            ->with('staff:id,name,position')->get()
            ->filter(fn ($c) => mb_strtolower(trim((string) $c->staff?->position)) === 'rider');

        return $own->map(fn (DailyCollection $c) => [
            'id' => $c->id, 'staff_id' => $c->staff_id, 'name' => $c->staff?->name, 'date' => $c->date->toDateString(),
            'amount' => $c->totalIn(), 'note' => $c->mismatch_reason ?: $c->notes, 'status' => $c->status,
        ])->concat($office->map(fn (DailyCashPayment $c) => [
            'id' => $c->id, 'staff_id' => $c->staff_id, 'name' => $c->staff->name, 'date' => $c->date->toDateString(),
            'amount' => (float) $c->amount, 'note' => $c->description, 'status' => $c->status,
        ]))->toBase()->groupBy('staff_id');
    }

    /** The DMS was read for the entry's date and the two after, so a missing delivery is really missing. */
    private function allRead(Collection $read, string $date): bool
    {
        $day = CarbonImmutable::parse($date);

        return $read->contains($date) && $read->contains($day->addDay()->toDateString());
    }

    // ── The bank statement ──────────────────────────────────────────────────

    /** @return Collection<int, array{account: BankAccount, lines: Collection, covered: list<array{from: string, to: string}>}> */
    private function statements(): Collection
    {
        return BankAccount::where('company_id', $this->company->id)->get()->map(function (BankAccount $account) {
            $lines = BankTransaction::where('company_id', $this->company->id)->where('bank_account_id', $account->id)
                ->whereDateFrom('date', $this->lead)
                ->orderBy('date')->get(['id', 'date', 'description', 'credit']);

            return [
                'account' => $account, 'lines' => $lines,
                'covered' => BankMatchService::covered($lines->map(fn ($l) => $l->date->toDateString())->unique()->values()),
            ];
        })->filter(fn (array $s) => $s['lines']->isNotEmpty())->values();
    }

    /** @return array<string, mixed> */
    private function fonepay(Collection $statements): array
    {
        $statement = $statements
            ->map(fn (array $s) => ['lines' => $s['lines']->filter(fn ($l) => (float) $l->credit > 0 && preg_match(self::FONEPAY_LINE, (string) $l->description))] + $s)
            ->sortByDesc(fn (array $s) => $s['lines']->count())->first();
        if ($statement === null || $statement['lines']->isEmpty()) {
            return $this->cannot('no_statement');
        }

        $covered = $statement['covered'];
        $entries = DailyCollection::where('company_id', $this->company->id)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $this->lead)->with('staff:id,name')->get()->keyBy('id');
        $found = (new FonepayArrivals)->match(
            $entries->filter(fn ($c) => (float) $c->fonepay_in > FonepayArrivals::FEE)->map(fn ($c) => [
                'id' => $c->id, 'date' => $c->date->toDateString(), 'person' => (string) $c->staff_id, 'name' => (string) $c->staff?->name,
                'amount' => (float) $c->fonepay_in, 'cash' => (float) $c->cash_in,
            ])->values()->all(),
            $statement['lines']->map(fn ($l) => [
                'id' => $l->id, 'date' => $l->date->toDateString(), 'text' => (string) $l->description, 'amount' => (float) $l->credit,
            ])->values()->all(),
        );

        $names = $entries->mapWithKeys(fn ($c) => [(string) $c->staff_id => (string) $c->staff?->name]);
        $gaps = [];
        $matched = $waiting = 0;
        foreach ($found as $f) {
            if ($f['what'] === 'matched') {
                $matched++;

                continue;
            }
            $day = CarbonImmutable::parse($f['date']);
            // Each needs the statement on both sides of its date before it can say anything.
            $sure = $f['what'] === 'no_entry'
                ? BankMatchService::isCovered($covered, $day->subDays(5)->toDateString(), $f['date'])
                : BankMatchService::isCovered($covered, $f['date'], $day->addDays(4)->toDateString());
            if (! $sure || $f['date'] > $this->until) {
                $waiting++;

                continue;
            }
            if ($f['date'] < $this->from->toDateString()) {
                continue;
            }
            $entry = $f['entry'] ? $entries[$f['entry']] : null;
            $gaps[] = [
                'gap_key' => $f['entry'] ? "entry:{$f['entry']}" : "line:{$f['lines'][0]}",
                'what' => match (true) {
                    $f['what'] !== 'differs' => $f['what'],
                    $f['difference'] < 0 => 'short',
                    default => 'over',
                },
                'subject' => $names[$f['person']] ?? 'Unknown', 'staff_id' => $f['person'], 'date' => $f['date'],
                'expected' => $f['expected'], 'found' => $f['found'], 'difference' => $f['difference'],
                'detail' => array_filter([
                    'arrived' => $f['line_dates'],
                    'note' => mb_substr((string) $entry?->notes, 0, 300),
                    'pending' => $entry?->status === 'pending' ?: null,
                ]),
            ];
        }

        return $this->answer($gaps, $matched, $waiting, $covered);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} transfers, cashouts */
    private function bankChecks(Collection $statements): array
    {
        if ($statements->isEmpty()) {
            return [$this->cannot('no_statement'), $this->cannot('no_statement')];
        }

        $transfers = $cashouts = [];
        [$entered, $paid] = [$this->confirmed('contra'), $this->confirmed('cod_cashout')];
        $covered = $statements->pluck('covered')->flatten(1)->sortBy('from')->values()->all();

        foreach ($statements as $s) {
            $review = $this->bank->review($s['account'], $this->from, $this->today);
            foreach ($review['transfers_without_line'] as $t) {
                if ($t['date'] <= $this->until) {
                    $transfers[] = [
                        'gap_key' => "contra:{$t['id']}", 'what' => 'not_in_bank',
                        'subject' => $t['reference'] ?: 'Transfer', 'date' => $t['date'],
                        'expected' => $t['amount'], 'found' => 0.0, 'difference' => -$t['amount'],
                        'detail' => ['from' => $t['cash'] ? 'cash' : 'wallet'],
                    ];
                }
            }
            foreach ($review['groups'] as $g) {
                $entered += $g['kind'] === 'contra' ? 1 : 0;
                if ($g['kind'] !== 'cod_cashout') {
                    continue;
                }
                if (! in_array($g['state'], ['repeat', 'differs'], true)) {
                    $paid++;

                    continue;
                }
                $line = collect($g['lines'])->sortByDesc('date')->first();
                $sent = round(array_sum(array_column($g['lines'], 'debit')), 2);
                $due = round(array_sum(array_column($g['entries'], 'amount')), 2);
                $again = $g['state'] === 'repeat';
                $cashouts[] = [
                    'gap_key' => "line:{$line['id']}",
                    'what' => $again ? 'paid_twice' : 'differs',
                    'subject' => $g['entries'][0]['title'] ?? 'Unknown', 'date' => $line['date'],
                    'expected' => $again ? 0.0 : $due, 'found' => $sent, 'difference' => $again ? $sent : round($sent - $due, 2),
                    'detail' => array_filter([
                        'reference' => collect($g['entries'])->pluck('reference')->filter()->implode(', '),
                        'arrived' => collect($g['earlier'])->pluck('date')->unique()->values()->all(),
                    ]),
                ];
            }
            foreach ($review['cashouts_without_payment'] as $c) {
                if ($c['date'] <= $this->until) {
                    $cashouts[] = [
                        'gap_key' => "cashout:{$c['id']}", 'what' => 'not_paid', 'subject' => $c['title'], 'date' => $c['date'],
                        'expected' => $c['amount'], 'found' => 0.0, 'difference' => -$c['amount'],
                        'detail' => array_filter(['reference' => $c['reference']]),
                    ];
                }
            }
        }

        // With two accounts, what one does not show the other may.
        $onEvery = fn (array $gaps, string $what) => $statements->count() < 2 ? $gaps : array_values(array_filter($gaps,
            fn ($g) => $g['what'] !== $what || count(array_keys(array_column($gaps, 'gap_key'), $g['gap_key'], true)) === $statements->count()));
        $transfers = collect($onEvery($transfers, 'not_in_bank'))->unique('gap_key')->values()->all();
        $cashouts = collect($onEvery($cashouts, 'not_paid'))->unique('gap_key')->values()->all();

        return [$this->answer($transfers, $entered, 0, $covered), $this->answer($cashouts, $paid, 0, $covered)];
    }

    /** Matches somebody already confirmed. They no longer come up as suggestions. */
    private function confirmed(string $kind): int
    {
        return DB::table('bank_transactions')->join('bank_matches', 'bank_matches.id', '=', 'bank_transactions.bank_match_id')
            ->where('bank_transactions.company_id', $this->company->id)->where('bank_matches.kind', $kind)
            ->whereDateFrom('bank_transactions.date', $this->from->toDateString())
            ->distinct()->count('bank_matches.id');
    }

    // ── The list ────────────────────────────────────────────────────────────

    /** @return array<string, mixed> a check with nothing to go by */
    private function cannot(string $why): array
    {
        return ['can' => false, 'why' => $why, 'matched' => 0, 'waiting' => 0, 'gaps' => []];
    }

    /**
     * @param  string|list<array{from: string, to: string}>  $spoke  the first day it could judge, or the days a statement covers
     * @return array<string, mixed>
     */
    private function answer(array $gaps, int $matched, int $waiting, string|array $spoke): array
    {
        return ['can' => true, 'why' => null, 'matched' => $matched, 'waiting' => $waiting, 'gaps' => $gaps]
            + (is_string($spoke) ? ['from' => $spoke] : ['covered' => $spoke]);
    }

    /**
     * Writes tonight's list over last night's.
     *
     * One seen again keeps the night it was first seen, and its explanation
     * while the amounts stay as they were. One not seen again is cleared, but
     * only by a check that could look: a statement taken away settles nothing.
     *
     * @return array{open: int, new: int, cleared: int}
     */
    private function keep(array $checks): array
    {
        $now = now();
        $new = $cleared = 0;
        foreach ($checks as $check => $answer) {
            if (! $answer['can']) {
                continue;
            }
            $known = MoneyCheckGap::where('company_id', $this->company->id)->where('kind', $check)
                ->whereIn('gap_key', array_column($answer['gaps'], 'gap_key'))->get()->keyBy('gap_key');
            foreach ($answer['gaps'] as $gap) {
                $row = $known[$gap['gap_key']] ?? new MoneyCheckGap([
                    'company_id' => $this->company->id, 'kind' => $check, 'gap_key' => $gap['gap_key'], 'first_seen_at' => $now,
                ]);
                $new += $row->exists ? 0 : 1;
                $changed = $row->exists && (abs($row->difference - $gap['difference']) >= 0.01 || $row->what !== $gap['what']);
                $row->fill($gap + ['staff_id' => null, 'last_seen_at' => $now, 'cleared_at' => null]);
                if ($changed) {
                    $row->fill(['explained_at' => null, 'explained_by' => null, 'explanation' => null]);
                }
                $row->save();
            }
            $cleared += MoneyCheckGap::where('company_id', $this->company->id)->where('kind', $check)->open()
                ->whereDateFrom('date', $this->from->toDateString())
                ->whereNotIn('gap_key', array_column($answer['gaps'], 'gap_key'))
                ->update(['cleared_at' => $now]);
        }

        return ['open' => MoneyCheckGap::where('company_id', $this->company->id)->open()->count(), 'new' => $new, 'cleared' => $cleared];
    }

    private function key(string $person, string $date): string
    {
        // A DMS name can be long; the key column is not.
        return "{$date}:".(strlen($person) > 60 ? substr(hash('sha256', $person), 0, 40) : $person);
    }

    private function day(mixed $value): string
    {
        return substr($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value, 0, 10);
    }
}

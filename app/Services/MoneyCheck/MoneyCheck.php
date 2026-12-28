<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsRiderSettlement;
use App\Models\MoneyCheckGap;
use App\Models\MoneyCheckSetting;
use App\Models\MoneyFeed;
use App\Models\PaymentMail;
use App\Models\Staff;
use App\Services\Banking\BankMatchService;
use App\Services\Banking\StatementDays;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderStaffMatcher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts the DMS, the riders' entries, Fonepay and the bank statement side by
 * side, and keeps a list of what does not agree.
 *
 * It reads stored rows only, those of payment mails and statement files
 * included: nothing is asked of the DMS, Fonepay or a bank,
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
        $mails = PaymentMail::where('company_id', $this->company->id)
            ->where('at', '>=', CarbonImmutable::parse($this->lead, $this->company->timezoneName())->utc())
            ->orderBy('at')->orderBy('reference')->get()->groupBy('kind');
        $paid = $this->payments($mails->get(PaymentMail::FONEPAY, collect()));
        [$checks[MoneyCheckGap::FONEPAY], $checks[MoneyCheckGap::SETTLED]] = $this->fonepay($accounts, $paid);
        [$checks[MoneyCheckGap::TRANSFER], $checks[MoneyCheckGap::CASHOUT]] = $this->bankChecks($accounts);
        $checks[MoneyCheckGap::PAYOUT] = $this->payouts($accounts, $mails->get(PaymentMail::STARTED, collect()), $mails->get(PaymentMail::FAILED, collect()));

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
        [$rejected, $noCash] = [$this->rejected($read->first()), $this->withoutCash($read)];
        $gaps = [];
        $matched = $waiting = 0;

        foreach (array_unique([...array_keys($delivered), ...$entries->keys()->all()]) as $person) {
            $theirs = $all = $entries->get($person, collect());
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
                $on = [...$f['dates'], ...$f['entry_dates']];
                if ($f['what'] === 'no_delivery' && ! $this->allRead($read, $f['entry_dates'][0])) {
                    continue;
                }
                // Its delivery may still show in the DMS on the day after.
                if (max($on) > $this->until || ($f['what'] === 'no_delivery' && CarbonImmutable::parse(max($on))->addDay()->toDateString() > $this->until)) {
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
                    ] + RiderClues::for(
                        $f, $rows->whereIn('date', $f['dates'])->values()->all(), $all->all(),
                        $rejected->get($person, collect())->all(), $noCash[$person] ?? [],
                    )),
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
            ->get(['rider_name', 'rider_key', 'assigned_date', 'delivery_date', 'cod_amount', 'daily_collection_id', 'package_number'])
            ->filter(fn ($p) => $p->delivery_date?->toDateString() === $p->assigned_date->toDateString())
            ->map(function ($p) use ($matcher, $staff, &$who, &$names) {
                $id = $who[$p->rider_key] ??= $matcher->staffIdFor($p->rider_name) ?? '';
                $person = $id !== '' ? $id : 'name:'.$p->rider_key;
                $names[$person] = $id !== '' ? ($staff[$id] ?? $p->rider_name) : $p->rider_name;

                return [
                    'person' => $person, 'staff_id' => $id !== '' ? $id : null, 'date' => $p->assigned_date->toDateString(),
                    'amount' => (float) $p->cod_amount, 'entry' => $p->daily_collection_id, 'number' => (string) $p->package_number,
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

    /** Riders' entries the office rejected. They count as nothing, and may be why an entry is missing. */
    private function rejected(string $first): Collection
    {
        return DailyCollection::where('company_id', $this->company->id)->where('status', 'rejected')
            ->whereDateFrom('date', CarbonImmutable::parse($first)->subDays(2)->toDateString())->orderBy('date')->get()->toBase()
            ->map(fn (DailyCollection $c) => ['staff_id' => $c->staff_id, 'date' => $c->date->toDateString(), 'amount' => $c->totalIn()])
            ->groupBy('staff_id');
    }

    /** Parcels a rider had that the DMS says brought no cash. @return array<string, list<array{date: string, amount: float, number: string, group: string}>> by person */
    private function withoutCash(Collection $read): array
    {
        $matcher = RiderStaffMatcher::forCompany((string) $this->company->id);
        $who = [];

        return DmsRiderAssignment::where('company_id', $this->company->id)
            ->whereIn('cod_group', RiderCodGroup::DAY_GROUPS)->where('cod_amount', '>', 0)
            ->whereDateFrom('assigned_date', $read->first())
            ->get(['rider_name', 'rider_key', 'assigned_date', 'cod_amount', 'cod_group', 'package_number'])->toBase()
            ->groupBy(fn ($p) => $who[$p->rider_key] ??= $matcher->staffIdFor($p->rider_name) ?? 'name:'.$p->rider_key)
            ->map(fn (Collection $theirs) => $theirs->map(fn ($p) => [
                'date' => $p->assigned_date->toDateString(), 'amount' => (float) $p->cod_amount,
                'number' => (string) $p->package_number, 'group' => RiderCodGroup::LABELS[$p->cod_group],
            ])->values()->all())->all();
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
                ->orderBy('date')->get(['id', 'date', 'description', 'debit', 'credit', 'balance']);

            return [
                'account' => $account, 'lines' => $lines,
                'covered' => StatementDays::covered($lines->toBase()->map(fn ($l) => [
                    'date' => $l->date->toDateString(), 'debit' => (float) $l->debit, 'credit' => (float) $l->credit, 'balance' => (float) $l->balance,
                ])),
            ];
        })->filter(fn (array $s) => $s['lines']->isNotEmpty())->values();
    }

    /**
     * Fonepay's payments as its mails gave them, on the company's days.
     *
     * @return Collection<string, array{id: string, date: string, at: CarbonInterface, reference: string, payer: string, amount: float, person: ?string}>
     */
    private function payments(Collection $mails): Collection
    {
        $riders = Staff::where('company_id', $this->company->id)->get(['id', 'name', 'phone']);
        $byName = fn (?string $remark) => $riders->filter(fn ($s) => FonepayArrivals::names((string) $remark, (string) $s->name))->pluck('id');

        // A number is a rider's when what it paid for keeps carrying that one name, or when it is the one on their record.
        $said = $mails->groupBy('party')->map(function (Collection $theirs) use ($byName) {
            $named = $theirs->map(fn ($m) => $byName($m->remark))->filter(fn ($ids) => $ids->count() === 1)->map->first();
            [$who, $times] = [$named->countBy()->sortDesc()->keys()->first(), $named->countBy()->max() ?? 0];

            return $times >= 2 && $times >= 0.8 * $named->count() ? (string) $who : null;
        });
        $onRecord = $riders->groupBy(function ($s) {
            $number = substr(preg_replace('/\D/', '', (string) $s->phone), -10);

            return strlen($number) === 10 ? substr($number, 0, 3).'****'.substr($number, -3) : '';
        })->forget('')->filter(fn ($some) => $some->count() === 1)->map(fn ($some) => (string) $some->first()->id);

        return $mails->toBase()->map(fn (PaymentMail $m) => [
            'id' => $m->id, 'at' => $m->at, 'date' => $m->at->copy()->setTimezone($this->company->timezoneName())->toDateString(),
            'reference' => $m->reference, 'payer' => (string) $m->remark, 'number' => (string) $m->party, 'amount' => $m->amount,
            'person' => $said[$m->party] ?? $onRecord[$m->party] ?? null,
        ])->keyBy('id');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} riders' Fonepay, and each payment against the bank */
    private function fonepay(Collection $statements, Collection $paid): array
    {
        $statement = $statements
            ->map(fn (array $s) => ['lines' => $s['lines']->filter(fn ($l) => (float) $l->credit > 0 && preg_match(self::FONEPAY_LINE, (string) $l->description))] + $s)
            ->filter(fn (array $s) => $s['lines']->isNotEmpty())
            ->sortByDesc(fn (array $s) => $s['lines']->count())->first();
        if ($statement === null && $paid->isEmpty()) {
            return [$this->cannot('no_payments'), $this->cannot('no_payments')];
        }

        $lines = collect($statement['lines'] ?? [])->toBase()->map(fn ($l) => [
            'id' => $l->id, 'date' => $l->date->toDateString(), 'text' => (string) $l->description, 'amount' => (float) $l->credit,
        ])->keyBy('id');
        $onStatement = $statement['covered'] ?? [];
        $feed = MoneyFeed::for((string) $this->company->id, MoneyFeed::FONEPAY);
        $mailed = PaymentMails::covered($paid->pluck('at')->values(), $feed->read_to, $this->company->timezoneName());
        $pairs = PaymentPairs::fonepay($paid->values()->all(), $lines->values()->all());

        // One payment is one arrival, whether its mail, its line or both are here.
        $arrivals = $paid->map(fn ($p) => [
            'id' => "payment:{$p['id']}", 'date' => $p['date'], 'text' => str_replace(':', ' ', $p['payer']),
            'amount' => round($p['amount'] - FonepayArrivals::FEE, 2), 'person' => $p['person'],
        ])->values()->concat($lines->except(array_values($pairs))->map(fn ($l) => ['id' => "line:{$l['id']}"] + $l)->values());

        return [
            $this->ridersFonepay($arrivals, $onStatement, $mailed),
            $paid->isEmpty() ? $this->cannot('no_mails') : ($lines->isEmpty() ? $this->cannot('no_statement') : $this->settled($paid, $lines, $pairs, $onStatement)),
        ];
    }

    /** @return array<string, mixed> */
    private function ridersFonepay(Collection $arrivals, array $onStatement, array $mailed): array
    {
        $covered = $this->either($onStatement, $mailed);
        $entries = DailyCollection::where('company_id', $this->company->id)->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $this->lead)->with('staff:id,name')->get()->keyBy('id');
        $found = (new FonepayArrivals)->match(
            $entries->filter(fn ($c) => (float) $c->fonepay_in > FonepayArrivals::FEE)->map(fn ($c) => [
                'id' => $c->id, 'date' => $c->date->toDateString(), 'person' => (string) $c->staff_id, 'name' => (string) $c->staff?->name,
                'amount' => (float) $c->fonepay_in, 'cash' => (float) $c->cash_in,
            ])->values()->all(),
            $arrivals->all(),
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
            // Each needs the days on both sides of its date before it can say anything. A mail
            // comes within a minute, so two days of mails say as much as four of a statement.
            $sure = $f['what'] === 'no_entry'
                ? BankMatchService::isCovered($covered, $day->subDays(5)->toDateString(), $f['date'])
                : BankMatchService::isCovered($covered, $f['date'], $day->addDays(4)->toDateString())
                    || BankMatchService::isCovered($mailed, $f['date'], $day->addDays(self::WAIT)->toDateString());
            if (! $sure || $f['date'] > $this->until) {
                $waiting++;

                continue;
            }
            if ($f['date'] < $this->from->toDateString()) {
                continue;
            }
            $entry = $f['entry'] ? $entries[$f['entry']] : null;
            $gaps[] = [
                'gap_key' => $f['entry'] ? "entry:{$f['entry']}" : $f['lines'][0],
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

        return $this->answer($gaps, $matched, $waiting, $covered) + ($mailed === [] ? [] : ['by' => 'mails']);
    }

    /** Every Fonepay payment on the statement, for its amount less the bank's fee. @return array<string, mixed> */
    private function settled(Collection $paid, Collection $lines, array $pairs, array $covered): array
    {
        $names = Staff::where('company_id', $this->company->id)->pluck('name', 'id');
        $gaps = [];
        $matched = $waiting = 0;
        foreach ($paid as $id => $p) {
            if ($p['date'] < $this->from->toDateString()) {
                continue;
            }
            $line = isset($pairs[$id]) ? $lines[$pairs[$id]] : null;
            if ($line !== null && PaymentPairs::fits($p['amount'], $line['amount'])) {
                $matched++;

                continue;
            }
            if ($line === null && ($p['date'] > $this->until
                || ! BankMatchService::isCovered($covered, $p['date'], CarbonImmutable::parse($p['date'])->addDay()->toDateString()))) {
                $waiting++;

                continue;
            }
            $got = $line === null ? 0.0 : $line['amount'] + FonepayArrivals::FEE;
            $gaps[] = [
                'gap_key' => "payment:{$id}",
                'what' => $line === null ? 'not_in_bank' : ($got < $p['amount'] ? 'short' : 'over'),
                'subject' => $names[$p['person'] ?? ''] ?? ($p['payer'] ?: $p['number']), 'staff_id' => $p['person'], 'date' => $p['date'],
                'expected' => $p['amount'], 'found' => round($got, 2), 'difference' => round($got - $p['amount'], 2),
                'detail' => array_filter(['arrived' => $line === null ? [] : [$line['date']], 'number' => $p['reference']]),
            ];
        }

        return $this->answer($gaps, $matched, $waiting, $covered);
    }

    // ── Money going out ─────────────────────────────────────────────────────

    /**
     * CorporatePAY's mails. One says that a transfer was started, with no
     * payee, and only the statement shows whether it left. Another says that a
     * batch failed, and names it.
     *
     * @return array<string, mixed>
     */
    private function payouts(Collection $statements, Collection $started, Collection $failed): array
    {
        if ($started->isEmpty() && $failed->isEmpty()) {
            return $this->cannot('no_mails');
        }

        $day = fn (PaymentMail $m) => $m->at->copy()->setTimezone($this->company->timezoneName())->toDateString();
        $debits = $statements->pluck('lines')->flatten(1)->filter(fn ($l) => (float) $l->debit > 0)->toBase()->map(fn ($l) => [
            'id' => $l->id, 'date' => $l->date->toDateString(), 'amount' => (float) $l->debit, 'text' => (string) $l->description,
        ])->keyBy('id');
        $covered = $statements->pluck('covered')->flatten(1)->sortBy('from')->values()->all();
        $gaps = [];
        $matched = $waiting = 0;

        // The start that failed is the last one before it for that amount. A later one is another try.
        $started = $started->toBase()->keyBy('id');
        $tries = collect();
        foreach ($failed->sortBy('at') as $f) {
            $tries[$f->id] = $started->filter(fn ($m) => $m->at->lte($f->at) && $m->at->gte($f->at->copy()->subDays(PaymentPairs::APPROVED_WITHIN + 1))
                && abs($m->amount - $f->amount) < 0.01)->sortBy('at')->keys()->last();
            $started->forget($tries[$f->id] ?? '');
        }
        $pairs = PaymentPairs::goingOut($started->map(fn ($m) => ['id' => $m->id, 'date' => $day($m), 'amount' => $m->amount])->values()->all(), $debits->values()->all());

        $cashouts = CodCashout::where('company_id', $this->company->id)->whereNotNull('reference_no')
            ->whereDateFrom('date', $this->from->subDays(60)->toDateString())->get(['id', 'vendor_name', 'reference_no', 'status', 'cashout_amount']);
        foreach ($failed as $f) {
            if ($day($f) < $this->from->toDateString()) {
                continue;
            }
            preg_match('/\((\d{3,8})/', (string) $f->remark, $m);
            $number = $m[1] ?? null;
            $again = $started->first(fn ($s) => $s->at->gt($f->at) && abs($s->amount - $f->amount) < 0.01);
            $left = $debits->first(fn ($d) => $d['date'] >= $day($f) && $number !== null && str_contains(preg_replace('/\s+/', '', $d['text']), "({$number}")
                && $d['amount'] >= $f->amount && $d['amount'] - $f->amount <= 12.01);
            if ($again !== null || $left !== null) {
                $matched++;

                continue;
            }
            $cashout = $number === null ? null : $cashouts->first(fn ($c) => trim((string) $c->reference_no) === $number);
            $gaps[] = [
                'gap_key' => 'failed:'.substr(hash('sha256', $f->reference), 0, 40), 'what' => 'failed',
                'subject' => $cashout?->vendor_name ?: (trim(preg_replace('/\(.*/s', '', (string) $f->remark)) ?: 'CorporatePAY'), 'date' => $day($f),
                'expected' => $f->amount, 'found' => 0.0, 'difference' => -$f->amount,
                'detail' => array_filter(['reference' => $number, 'marked_paid' => $cashout?->status === 'completed' ?: null, 'payments' => $f->payments > 1 ? $f->payments : null]),
            ];
        }

        foreach ($started as $id => $m) {
            if ($day($m) < $this->from->toDateString()) {
                continue;
            }
            if (isset($pairs[$id])) {
                $matched++;

                continue;
            }
            // A bulk transfer leaves as many lines as it has people in it, so its total is on none of them.
            if (stripos((string) $m->remark, 'bulk') !== false
                || ! BankMatchService::isCovered($covered, $day($m), CarbonImmutable::parse($day($m))->addDays(PaymentPairs::APPROVED_WITHIN)->toDateString())) {
                $waiting++;

                continue;
            }
            $gaps[] = [
                'gap_key' => "started:{$id}", 'what' => 'not_in_bank', 'subject' => 'Started by '.($m->party ?: 'somebody'), 'date' => $day($m),
                'expected' => $m->amount, 'found' => 0.0, 'difference' => -$m->amount,
                'detail' => ['at' => $m->at->toIso8601String()],
            ];
        }

        return $this->answer($gaps, $matched, $waiting, $covered);
    }

    /**
     * Days that one or the other speaks for.
     *
     * @param  list<array{from: string, to: string}>  $some
     * @param  list<array{from: string, to: string}>  $more
     * @return list<array{from: string, to: string}>
     */
    private function either(array $some, array $more): array
    {
        $all = collect([...$some, ...$more])->sortBy('from')->values();
        $joined = [];
        foreach ($all as $stretch) {
            $last = array_key_last($joined);
            if ($last !== null && $stretch['from'] <= CarbonImmutable::parse($joined[$last]['to'])->addDay()->toDateString()) {
                $joined[$last]['to'] = max($joined[$last]['to'], $stretch['to']);
            } else {
                $joined[] = $stretch;
            }
        }

        return $joined;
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

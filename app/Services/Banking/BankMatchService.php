<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\BankMatch;
use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Suggested matches for an account's statement lines, and the confirming of them.
 *
 * `review()` reads and suggests. `confirm()` records what a person decided.
 * Neither writes to a cash-out, a transfer, a salary, an NCM settlement, an
 * income or an expense, whatever its status: a match is a note that this line
 * and that entry are the same money, and `undo()` takes only the note away.
 */
class BankMatchService
{
    /** What a line can be matched to → its table and its date and amount columns. */
    public const KINDS = [
        'cod_cashout' => ['cod_cashouts', 'date', 'cashout_amount'],
        'ncm_transfer' => ['ncm_cod_transfers', 'transfer_date', 'amount'],
        'salary' => ['salary_payments', 'paid_date', 'net_amount'],
        'contra' => ['contra_entries', 'date', 'amount'],
        'expense' => ['transactions', 'date', 'amount'],
        'income' => ['transactions', 'date', 'amount'],
    ];

    /** How far back to look for the first payment when one turns up twice. */
    private const LOOK_BACK = 45;

    private const NOT_A_BANK = '/cash|fonepay|e-?sewa|khalti|ime|wallet|qr/i';

    public function __construct(private readonly StatementMatcher $matcher) {}

    // ── Suggesting ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function review(BankAccount $account, CarbonImmutable $from, CarbonImmutable $to, bool $namePay = false): array
    {
        $all = BankTransaction::where('company_id', $account->company_id)
            ->where('bank_account_id', $account->id)
            ->whereDateFrom('date', $from->subDays(self::LOOK_BACK)->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->orderBy('date')->orderBy('created_at')
            ->get(['id', 'date', 'description', 'debit', 'credit', 'balance', 'is_matched'])
            ->map(fn (BankTransaction $line) => [
                'id' => $line->id,
                'date' => $line->date->toDateString(),
                'description' => (string) $line->description,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'balance' => (float) $line->balance,
                'matched' => $line->is_matched,
            ])->keyBy('id');
        $own = ['matched' => 1, 'balance' => 1];

        $asked = $all->filter(fn (array $line) => $line['date'] >= $from->toDateString());
        $methods = $this->methods($account);
        $entries = $this->entriesAround($account, $methods, $from, $to);
        $found = $this->matcher->match(
            $all->where('matched', false)->map(fn ($line) => array_diff_key($line, $own))->values()->all(),
            $entries,
            $this->alreadyPaid(array_column($entries['cashouts'], 'id')),
        );

        $groups = collect($found['groups'])->filter(fn (array $g) => array_filter($g['lines'], fn ($id) => $asked->has($id)) !== []);
        $earlier = $this->lines($account, $groups->pluck('earlier')->flatten()->unique()->diff($all->keys()));
        $named = $this->describe($account, $groups->pluck('entries')->flatten(1), $methods, $namePay);
        $line = fn (string $id) => array_diff_key($all[$id] ?? $earlier[$id], $own);
        $isKnown = fn (string $id) => isset($all[$id]) || isset($earlier[$id]);

        $groups = $groups->map(fn (array $g) => [
            'kind' => $g['kind'],
            'state' => $g['state'],
            'reason' => $g['reason'],
            'difference' => $g['difference'],
            'lines' => array_map($line, $g['lines']),
            'entries' => array_map(fn ($e) => $named["{$e['type']}:{$e['id']}"], $g['entries']),
            'earlier' => array_map($line, array_values(array_filter($g['earlier'], $isKnown))),
        ])->values();

        $covered = StatementDays::covered($asked->values());
        $unpaid = $this->unpaid($entries['cashouts'], $found['unpaid'], $covered);

        return [
            'account' => ['id' => $account->id, 'name' => $account->bank_name ?: $account->account_name],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'lines' => $asked->count(),
            'already_matched' => $asked->where('matched', true)->count(),
            'summary' => $this->summary($groups),
            'statement_covers' => $covered,
            'groups' => $groups->all(),
            'unmatched' => array_values(array_map($line, array_filter($found['unmatched'], fn ($id) => $asked->has($id)))),
            'cashouts_without_payment' => $unpaid,
            'transfers_without_line' => $this->transfersWithoutLine($entries['deposits'], $found['groups'], $from, $covered),
        ];
    }

    /** @return array<string, array{lines: int, amount: float}> */
    private function summary(Collection $groups): array
    {
        return $groups->groupBy('state')->map(fn (Collection $same) => [
            'lines' => $same->sum(fn ($g) => count($g['lines'])),
            'amount' => round($same->sum(fn ($g) => array_sum(array_map(fn ($l) => $l['debit'] + $l['credit'], $g['lines']))), 2),
        ])->all();
    }

    /** Settlements the books call paid from this account, on days the statement covers, with no such payment on it. */
    private function unpaid(array $cashouts, array $ids, array $covered): array
    {
        $ids = array_flip($ids);

        return collect($cashouts)
            ->filter(fn (array $c) => isset($ids[$c['id']]) && $c['status'] === 'completed')
            // Paid the day it was settled or the day after, as a rule.
            ->filter(fn (array $c) => self::isCovered($covered, $c['date'], CarbonImmutable::parse($c['date'])->addDay()->toDateString()))
            ->map(fn (array $c) => [
                'type' => 'cod_cashout', 'id' => $c['id'], 'date' => $c['date'], 'title' => $c['vendor'],
                'reference' => $c['reference'], 'amount' => $c['amount'],
            ])->values()->all();
    }

    /** Money entered as moved into this account, on days the statement covers, that the statement does not show. */
    private function transfersWithoutLine(array $deposits, array $groups, CarbonImmutable $from, array $covered): array
    {
        $onIt = collect($groups)->pluck('entries')->flatten(1)->where('type', 'contra')->pluck('id')->flip();

        return collect($deposits)
            ->filter(fn (array $d) => $d['date'] >= $from->toDateString() && ! $onIt->has($d['id'])
                && self::isCovered($covered, $d['date'], CarbonImmutable::parse($d['date'])->addDays(3)->toDateString()))
            ->map(fn (array $d) => [
                'type' => 'contra', 'id' => $d['id'], 'date' => $d['date'], 'reference' => $d['reference'], 'amount' => $d['amount'], 'cash' => $d['cash'],
            ])->values()->all();
    }

    /** @param list<array{from: string, to: string}> $covered */
    public static function isCovered(array $covered, string $first, string $last): bool
    {
        foreach ($covered as $stretch) {
            if ($first >= $stretch['from'] && $last <= $stretch['to']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array<string, mixed>> */
    private function lines(BankAccount $account, Collection $ids): array
    {
        return $ids->isEmpty() ? [] : BankTransaction::where('company_id', $account->company_id)->whereIn('id', $ids)
            ->get(['id', 'date', 'description', 'debit', 'credit'])
            ->mapWithKeys(fn ($l) => [$l->id => [
                'id' => $l->id, 'date' => $l->date->toDateString(), 'description' => (string) $l->description,
                'debit' => (float) $l->debit, 'credit' => (float) $l->credit,
            ]])->all();
    }

    /**
     * The payment methods that mean this account.
     *
     * A method can be tied to an account, and then that is the answer. Most
     * are not, so otherwise it is every method that is not cash, not a wallet
     * and not tied to a different account.
     *
     * @return Closure(?string): bool
     */
    private function methods(BankAccount $account): \Closure
    {
        $tied = PaymentMethod::where('company_id', $account->company_id)->whereNotNull('bank_account_id')->pluck('bank_account_id', 'key');
        $own = $tied->filter(fn ($id) => (string) $id === (string) $account->id)->keys();

        return fn (?string $method) => match (true) {
            $method === null || $method === '' => false,
            $own->contains($method) => true,
            $tied->has($method) => false,
            $method === 'bank' => true,
            $own->isNotEmpty() => false,
            default => ! preg_match(self::NOT_A_BANK, $method),
        };
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function entriesAround(BankAccount $account, \Closure $isBank, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $within = fn (string $table, string $column, int $before, int $after) => DB::table($table)
            ->where('company_id', $account->company_id)
            ->whereDateFrom($column, $from->subDays($before)->toDateString())
            ->whereDateUpTo($column, $to->addDays($after)->toDateString());
        $day = fn ($value) => substr((string) $value, 0, 10);

        $cashouts = CodCashout::where('company_id', $account->company_id)
            ->where('status', '!=', 'cancelled')
            ->whereDateFrom('date', $from->subDays(self::LOOK_BACK * 2)->toDateString())
            ->whereDateUpTo('date', $to->addDays(10)->toDateString())
            ->orderBy('date')->get()
            ->map(fn (CodCashout $c) => [
                'id' => $c->id, 'date' => $c->date->toDateString(), 'vendor' => html_entity_decode((string) $c->vendor_name, ENT_QUOTES),
                'reference' => $c->reference_no, 'amount' => $this->bankPart($c, $isBank), 'status' => $c->status,
            ])->filter(fn (array $c) => $c['amount'] > 0)->values()->all();

        $contra = $this->notMatched('contra', $within('contra_entries', 'date', 10, 5))->get();
        $toHere = fn ($c) => $c->to_account_id ? $c->to_account_id === $account->id : $isBank($c->to_method);
        $fromHere = fn ($c) => $c->from_account_id ? $c->from_account_id === $account->id : $isBank($c->from_method);
        $transfer = fn ($c) => [
            'id' => $c->id, 'date' => $day($c->date), 'reference' => $c->reference, 'amount' => (float) $c->amount,
            'cash' => stripos((string) $c->from_method, 'cash') !== false,
        ];

        $booked = $this->notMatched(['income', 'expense'], $within('transactions', 'date', 5, 5))
            ->whereIn('type', ['income', 'expense'])
            ->where('status', '!=', 'rejected')
            // Written by the app for a settlement or an NCM transfer, which is
            // what the line pays. These are its charges.
            ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', ['cod_cashout', 'courier_cashout', 'ncm_cod_transfer', 'bank_reconciliation']))
            ->whereNull('bank_txn_id')
            ->whereNotIn('id', DB::table('bank_transactions')->select('matched_txn_id')
                ->where('company_id', $account->company_id)->whereNotNull('matched_txn_id'))
            ->get(['id', 'type', 'date', 'particulars', 'amount', 'payment_method', 'bank_account_id'])
            ->filter(fn ($t) => $t->bank_account_id ? $t->bank_account_id === $account->id : $isBank($t->payment_method));
        $plain = fn ($t) => ['id' => $t->id, 'date' => $day($t->date), 'text' => $t->particulars, 'amount' => (float) $t->amount];

        return [
            'cashouts' => $cashouts,
            'salaries' => $this->notMatched('salary', $within('salary_payments', 'paid_date', 120, 60))
                ->where('status', 'paid')->get()
                ->filter(fn ($s) => $isBank($s->payment_method))
                ->map(fn ($s) => ['id' => $s->id, 'date' => $day($s->paid_date), 'reference' => $s->reference_no, 'amount' => (float) $s->net_amount])
                ->values()->all(),
            'deposits' => $contra->filter(fn ($c) => $toHere($c) && ! $fromHere($c))->map($transfer)->values()->all(),
            'withdrawals' => $contra->filter(fn ($c) => $fromHere($c) && ! $toHere($c))->map($transfer)->values()->all(),
            'ncm' => $this->notMatched('ncm_transfer', $within('ncm_cod_transfers', 'transfer_date', 0, 0))->get()
                ->map(fn ($n) => ['id' => $n->id, 'date' => $day($n->transfer_date), 'reference' => $n->cod_id, 'amount' => (float) $n->amount])
                ->values()->all(),
            'expenses' => $booked->where('type', 'expense')->map($plain)->values()->all(),
            'incomes' => $booked->where('type', 'income')->map($plain)->values()->all(),
        ];
    }

    /** @param string|list<string> $kinds */
    private function notMatched(string|array $kinds, Builder $query): Builder
    {
        return $query->whereNotIn('id', DB::table('bank_match_entries')->select('entry_id')->whereIn('entry_type', (array) $kinds));
    }

    /** What of a settlement left through the bank. Some are paid part cash. */
    private function bankPart(CodCashout $cashout, \Closure $isBank): float
    {
        $parts = (array) $cashout->payment_lines;
        if ($cashout->payment_method === 'mixed' && $parts !== []) {
            return round(array_sum(array_map(fn ($part) => $isBank($part['payment_method'] ?? null) ? (float) ($part['amount'] ?? 0) : 0, $parts)), 2);
        }

        return $isBank($cashout->payment_method) ? (float) $cashout->net_payable : 0.0;
    }

    /**
     * @param  list<string>  $cashouts
     * @return array<string, list<string>> cash-out → the lines confirmed as its payment
     */
    private function alreadyPaid(array $cashouts): array
    {
        $paid = [];
        foreach (array_chunk($cashouts, 500) as $some) {
            $rows = DB::table('bank_match_entries')
                ->join('bank_transactions', 'bank_transactions.bank_match_id', '=', 'bank_match_entries.bank_match_id')
                ->where('entry_type', 'cod_cashout')->whereIn('entry_id', $some)
                ->get(['entry_id', 'bank_transactions.id as line_id']);
            foreach ($rows as $row) {
                $paid[$row->entry_id][] = $row->line_id;
            }
        }

        return $paid;
    }

    /**
     * The entries as a person would recognise them.
     *
     * @param  Collection<int, array{type: string, id: string}>  $wanted
     * @return array<string, array<string, mixed>> keyed "type:id"
     */
    private function describe(BankAccount $account, Collection $wanted, \Closure $isBank, bool $namePay): array
    {
        $named = [];
        foreach ($wanted->groupBy('type') as $type => $some) {
            [$table, $date, $amount] = self::KINDS[$type];
            foreach ($some->pluck('id')->unique()->chunk(500) as $ids) {
                $rows = $type === 'cod_cashout'
                    ? CodCashout::where('company_id', $account->company_id)->whereIn('id', $ids)->get()
                    : DB::table($table)->where('company_id', $account->company_id)->whereIn('id', $ids)
                        ->when(in_array($type, ['income', 'expense'], true), fn ($q) => $q->where('type', $type))->get();
                $staff = $type === 'salary' && $namePay
                    ? DB::table('staff')->whereIn('id', $rows->pluck('staff_id'))->pluck('name', 'id') : collect();

                foreach ($rows as $row) {
                    $named["{$type}:{$row->id}"] = [
                        'type' => $type,
                        'id' => $row->id,
                        'date' => substr((string) $row->{$date}, 0, 10),
                        'title' => match ($type) {
                            'cod_cashout' => html_entity_decode((string) $row->vendor_name, ENT_QUOTES),
                            'ncm_transfer' => 'NCM transfer',
                            'salary' => trim('Salary '.$row->month.' '.($staff[$row->staff_id] ?? '')),
                            'contra' => trim("{$row->from_method} to {$row->to_method}"),
                            default => (string) $row->particulars,
                        },
                        'reference' => match ($type) {
                            'cod_cashout', 'salary' => $row->reference_no,
                            'ncm_transfer' => $row->cod_id,
                            'contra' => $row->reference,
                            default => null,
                        },
                        'amount' => $type === 'cod_cashout' ? $this->bankPart($row, $isBank) : (float) $row->{$amount},
                        'status' => $row->status ?? null,
                    ];
                }
            }
        }

        return $named;
    }

    // ── Deciding ────────────────────────────────────────────────────────────

    /**
     * Records matches a person confirmed. Each stands or falls on its own.
     *
     * The page's word is not taken for any of it. The lines have to be this
     * account's and still open, the entries this company's, and the amounts are
     * added up again here. Where they disagree, or an entry was already paid,
     * it wants a note saying why: that is a decision, not a match.
     *
     * @param  list<array{lines: list<string>, entries?: list<array{type: string, id: string}>, note?: ?string}>  $matches
     * @param  ?User  $by  nobody when the app marks what is certain
     * @return array{confirmed: int, refused: list<array{index: int, message: string}>}
     */
    public function confirm(BankAccount $account, array $matches, ?User $by): array
    {
        $confirmed = 0;
        $refused = [];

        DB::transaction(function () use ($account, $matches, $by, &$confirmed, &$refused) {
            // Two people confirming at once must not both take the same entry.
            Company::whereKey($account->company_id)->lockForUpdate()->first();
            $isBank = $this->methods($account);

            foreach ($matches as $index => $match) {
                try {
                    $this->confirmOne($account, $match, $by, $isBank);
                    $confirmed++;
                } catch (InvalidArgumentException $e) {
                    $refused[] = ['index' => $index, 'message' => $e->getMessage()];
                }
            }
        });

        return ['confirmed' => $confirmed, 'refused' => $refused];
    }

    private function confirmOne(BankAccount $account, array $match, ?User $by, \Closure $isBank): void
    {
        $ids = array_values(array_unique($match['lines']));
        $lines = BankTransaction::where('company_id', $account->company_id)->where('bank_account_id', $account->id)
            ->whereIn('id', $ids)->get();
        if ($lines->count() !== count($ids)) {
            throw new InvalidArgumentException('A statement line is not on this account any more. Reload the page.');
        }
        if ($lines->contains(fn (BankTransaction $l) => $l->is_matched)) {
            throw new InvalidArgumentException('Somebody already matched this line. Reload the page.');
        }

        $note = trim((string) ($match['note'] ?? ''));
        $wanted = collect($match['entries'] ?? [])->unique(fn ($e) => "{$e['type']}:{$e['id']}")->values();
        $out = round((float) $lines->sum('debit'), 2);
        $in = round((float) $lines->sum('credit'), 2);

        if ($wanted->isEmpty()) {
            if ($lines->count() !== 2 || abs($out - $in) >= .01 || $out <= 0) {
                throw new InvalidArgumentException('Choose what this line is for.');
            }
            $this->record($account, $lines, 'returned', 'Payment sent back by the bank', $out, $in, $note, $by, $wanted);

            return;
        }

        $kind = $wanted[0]['type'];
        if ($wanted->contains(fn ($e) => $e['type'] !== $kind)) {
            throw new InvalidArgumentException('One match can only cover one kind of entry.');
        }
        $entries = $this->describe($account, $wanted, $isBank, false);
        if (count($entries) !== $wanted->count()) {
            throw new InvalidArgumentException('An entry in this match no longer exists. Reload the page.');
        }
        foreach ($entries as $entry) {
            if (in_array($entry['status'], ['cancelled', 'rejected'], true)) {
                throw new InvalidArgumentException("\"{$entry['title']}\" was {$entry['status']}, so nothing can be matched to it.");
            }
        }
        if ($out > 0 && $in > 0) {
            throw new InvalidArgumentException('Money in and money out cannot be one match.');
        }
        $this->mustRunTheRightWay($kind, $entries, $in > 0, $account, $isBank);

        $total = round(array_sum(array_column($entries, 'amount')), 2);
        $bank = $in > 0 ? $in : $out;
        $difference = round($bank - $total, 2);

        if ($note === '') {
            if (! $this->agrees($kind, $in > 0, $difference, $lines->count())) {
                throw new InvalidArgumentException('The bank shows '.number_format($bank, 2).' and the entry '.number_format($total, 2)
                    .'. Write a short note saying why, to match them anyway.');
            }
            $before = DB::table('bank_match_entries')->where('entry_type', $kind)->whereIn('entry_id', $wanted->pluck('id'))->exists();
            if ($before) {
                throw new InvalidArgumentException('This was already matched to another payment, so it may have been paid twice.'
                    .' Write a short note saying why, to match it anyway.');
            }
        }

        $first = reset($entries);
        $label = trim($first['title'].' '.($first['reference'] ?? '')).(count($entries) > 1 ? ' and '.(count($entries) - 1).' more' : '');
        $this->record($account, $lines, $kind, $label, $bank, $total, $note, $by, $wanted);
    }

    private function agrees(string $kind, bool $in, float $difference, int $lines): bool
    {
        return match (true) {
            // The bank keeps its fee back from what comes in from NCM...
            $kind === 'ncm_transfer' => $difference <= .05 && $difference >= -8 * $lines - .05,
            $in => abs($difference) < .5,
            // ...and adds it to what goes out.
            default => $difference >= -1 && $difference <= StatementMatcher::FEE * $lines,
        };
    }

    /** Money out pays a settlement, a salary or an expense. Money in is NCM's or an income. A transfer is either. */
    private function mustRunTheRightWay(string $kind, array $entries, bool $in, BankAccount $account, \Closure $isBank): void
    {
        $right = match ($kind) {
            'ncm_transfer', 'income' => $in,
            'contra' => DB::table('contra_entries')->whereIn('id', array_column($entries, 'id'))->get()->every(fn ($c) => $in
                ? ($c->to_account_id ? $c->to_account_id === $account->id : $isBank($c->to_method))
                : ($c->from_account_id ? $c->from_account_id === $account->id : $isBank($c->from_method))),
            default => ! $in,
        };
        if (! $right) {
            throw new InvalidArgumentException($in ? 'This line is money coming in, and the entry is money going out.'
                : 'This line is money going out, and the entry is money coming in.');
        }
    }

    private function record(BankAccount $account, Collection $lines, string $kind, string $label, float $bank, float $total, string $note, ?User $by, Collection $entries): void
    {
        $match = BankMatch::create([
            'company_id' => $account->company_id, 'bank_account_id' => $account->id, 'kind' => $kind,
            'label' => mb_substr($label, 0, 255), 'bank_total' => $bank, 'entry_total' => $total,
            'difference' => round($bank - $total, 2), 'note' => $note === '' ? null : mb_substr($note, 0, 500), 'confirmed_by' => $by?->id, 'automatic' => $by === null,
        ]);
        $match->entries()->createMany($entries->map(fn ($e) => ['entry_type' => $e['type'], 'entry_id' => $e['id']])->all());

        BankTransaction::whereIn('id', $lines->pluck('id'))->update([
            'is_matched' => true,
            'bank_match_id' => $match->id,
            'match_confidence' => 100,
            // The column older screens read, where one line is one income or expense.
            'matched_txn_id' => in_array($kind, ['income', 'expense'], true) && $entries->count() === 1 ? $entries[0]['id'] : null,
        ]);
    }

    /**
     * Marks what is certain on lines that came by themselves.
     *
     * Only what the settlement number, a day's NCM total or the like settles
     * beyond a guess, and it passes the same checks as one a person confirms.
     * All else stays a suggestion, and so does a line whose automatic match
     * somebody took back.
     *
     * @return int lines marked
     */
    public function markCertain(BankAccount $account, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $byHand = BankTransaction::where('bank_account_id', $account->id)->where('by_hand', true)->pluck('id')->flip();
        $certain = collect($this->review($account, $from, $to)['groups'])
            ->filter(fn (array $g) => in_array($g['state'], ['certain', 'returned'], true)
                && ! collect($g['lines'])->contains(fn (array $l) => $byHand->has($l['id'])))
            ->map(fn (array $g) => [
                'lines' => array_column($g['lines'], 'id'),
                'entries' => array_map(fn (array $e) => ['type' => $e['type'], 'id' => $e['id']], $g['entries']),
            ])->values()->all();
        $open = fn () => BankTransaction::where('bank_account_id', $account->id)->where('is_matched', false)->count();
        $before = $open();
        $this->confirm($account, $certain, null);

        return $before - $open();
    }

    /** Takes a match back. The lines are open again and the entries are as they were. */
    public function undo(BankMatch $match): void
    {
        DB::transaction(function () use ($match) {
            BankTransaction::where('bank_match_id', $match->id)->update([
                'is_matched' => false, 'bank_match_id' => null, 'matched_txn_id' => null, 'match_confidence' => 0,
            ] + ($match->automatic ? ['by_hand' => true] : []));
            $match->delete();
        });
    }
}

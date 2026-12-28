<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\BankMatch;
use App\Models\BankSort;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\Company;
use App\Models\ContraEntry;
use App\Models\ImportBatch;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\PostingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Says what many bank lines were, in one go, and takes it back in one go.
 *
 * For books that start from the bank, like a person's own: nothing was entered
 * beforehand for a line to be matched to, so the line itself becomes the income,
 * the expense or the transfer.
 *
 * Only for personal finances. In a business a line pays something already in the
 * books, like a courier's COD settlement, and turning it into an expense as well
 * would count it twice. Those are matched, in BankMatchService.
 *
 * There is no funds check: the bank already let the money go. And Slack is not
 * told, because a year of old lines is not news.
 */
class BankLineSorter
{
    /** The most lines in one go. Narrow the dates for more. */
    public const MOST = 500;

    /** A transfer can reach the other account some days later. */
    private const DAYS_APART = 3;

    public function __construct(
        private readonly BankMatchService $matches,
        private readonly BackfillService $ledger,
        private readonly PostingService $posting,
    ) {}

    /**
     * The open lines on an account that fit, less those somebody typed in already.
     *
     * @param  array{direction: string, contains?: ?string, from?: ?string, to?: ?string}  $which
     * @return array{open: Collection<int, BankTransaction>, entered: Collection<int, BankTransaction>}
     */
    private function fitting(BankAccount $account, array $which): array
    {
        $side = $this->side($which['direction']);
        $text = mb_strtolower(trim((string) ($which['contains'] ?? '')));

        $lines = BankTransaction::where('company_id', $account->company_id)
            ->where('bank_account_id', $account->id)
            ->where('is_matched', false)
            ->where($side, '>', 0)
            ->when($text !== '', fn ($q) => $q->whereRaw("LOWER(description) LIKE ? ESCAPE '!'",
                ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%']))
            ->when($which['from'] ?? null, fn ($q, $day) => $q->whereDateFrom('date', $day))
            ->when($which['to'] ?? null, fn ($q, $day) => $q->whereDateUpTo('date', $day))
            ->orderBy('date')->orderBy('created_at')->orderBy('id')->get();

        $entered = $this->typedInAlready($account, $lines, $side);

        return [
            'open' => $lines->reject(fn (BankTransaction $l) => isset($entered[$l->id]))->values(),
            'entered' => $lines->filter(fn (BankTransaction $l) => isset($entered[$l->id]))->values(),
        ];
    }

    /**
     * Lines that look like an entry a person made by hand.
     *
     * Sorting one of those would count the money twice, so it is left open for
     * them to look at. The bank adds its fee to what goes out, hence the slack
     * on larger amounts.
     *
     * @param  Collection<int, BankTransaction>  $lines
     * @return array<string, true> line ids
     */
    private function typedInAlready(BankAccount $account, Collection $lines, string $side): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $entries = Transaction::where('company_id', $account->company_id)
            ->where('type', $side === 'credit' ? 'income' : 'expense')
            ->where('status', '!=', 'rejected')
            ->whereNull('bank_txn_id')
            ->whereDateFrom('date', CarbonImmutable::parse($lines->min('date'))->subDays(self::DAYS_APART)->toDateString())
            ->whereDateUpTo('date', CarbonImmutable::parse($lines->max('date'))->addDays(self::DAYS_APART)->toDateString())
            ->get(['id', 'date', 'amount']);

        $found = [];
        foreach ($entries as $entry) {
            $amount = (float) $entry->amount;
            $slack = $side === 'debit' && $amount >= 500 ? StatementMatcher::FEE : 0;
            $line = $lines->first(fn (BankTransaction $l) => ! isset($found[$l->id])
                && (float) $l->{$side} - $amount >= -.05 && (float) $l->{$side} - $amount <= $slack + .05
                && abs(CarbonImmutable::parse($l->date)->diffInDays($entry->date)) <= self::DAYS_APART);
            if ($line) {
                $found[$line->id] = true;
            }
        }

        return $found;
    }

    /**
     * @param  array{direction: string, contains?: ?string, from?: ?string, to?: ?string}  $which
     * @return array<string, mixed>
     */
    public function preview(BankAccount $account, array $which): array
    {
        $side = $this->side($which['direction']);
        ['open' => $open, 'entered' => $entered] = $this->fitting($account, $which);
        $show = fn (Collection $lines) => $lines->take(12)->map(fn (BankTransaction $l) => [
            'date' => $l->date->toDateString(), 'description' => $l->description, 'amount' => (float) $l->{$side},
        ])->values()->all();

        return [
            'lines' => $open->count(),
            'total' => round((float) $open->sum($side), 2),
            'examples' => $show($open),
            // Left out of the count above: they look like entries made by hand.
            'typed_in_already' => ['lines' => $entered->count(), 'examples' => $show($entered)],
        ];
    }

    /**
     * Sorts every open line that fits, or none of them.
     *
     * `$lines` and `$total` are what the person was shown. If anything has been
     * added or sorted since, they no longer agree and nothing happens.
     *
     * @param  array{direction: string, contains?: ?string, from?: ?string, to?: ?string}  $which
     * @param  Category|PaymentMethod  $as  the category, or the other account of a transfer
     */
    public function sort(BankAccount $account, array $which, Category|PaymentMethod $as, int $lines, float $total, User $by, bool $approve = false): BankSort
    {
        $this->refuseABusiness($account);
        $own = $this->methodOf($account);
        $kind = $as instanceof Category ? $as->type : 'transfer';
        $side = $this->side($which['direction']);

        if ($as->company_id !== $account->company_id) {
            throw new InvalidArgumentException('That belongs to another company.');
        }
        if ($as instanceof PaymentMethod && $as->key === $own->key) {
            throw new InvalidArgumentException('A transfer needs a different account at the other end.');
        }
        // A refund is money in on something bought, and the books have no
        // negative expense, so it has to be an income of its own.
        if ($as instanceof Category && ($kind === 'income') !== ($side === 'credit')) {
            throw new InvalidArgumentException($side === 'credit'
                ? 'Money coming in needs an income category.' : 'Money going out needs an expense category.');
        }

        return DB::transaction(function () use ($account, $which, $as, $lines, $total, $by, $approve, $own, $kind, $side) {
            Company::whereKey($account->company_id)->lockForUpdate()->first();

            $found = $this->fitting($account, $which)['open'];
            if ($found->isEmpty()) {
                throw new InvalidArgumentException('No open line fits.');
            }
            if ($found->count() > self::MOST) {
                throw new InvalidArgumentException('That is more than '.self::MOST.' lines. Narrow the dates and sort them in parts.');
            }
            $sum = round((float) $found->sum($side), 2);
            if ($found->count() !== $lines || abs($sum - $total) > .005) {
                throw new InvalidArgumentException("This fits {$found->count()} lines, Rs ".number_format($sum, 2)
                    .", not {$lines} lines, Rs ".number_format($total, 2).'. Nothing was changed; look again.');
            }

            $name = $as instanceof Category ? $as->name : $as->label;
            $sort = BankSort::create([
                'company_id' => $account->company_id, 'bank_account_id' => $account->id, 'kind' => $kind,
                'label' => mb_substr(trim(($which['contains'] ?? '') === '' ? $name : "{$which['contains']}: {$name}"), 0, 500),
                'line_count' => $lines, 'total' => $sum, 'sorted_by' => $by->id,
            ]);

            $as instanceof Category
                ? $this->asEntries($account, $found, $as, $own, $side, $by, $approve)
                : $sort->update(['contra_ids' => $this->asTransfers($account, $found, $own, $as, $side, $by)]);

            BankTransaction::whereIn('id', $found->pluck('id'))->update(['bank_sort_id' => $sort->id]);

            return $sort;
        });
    }

    /** @param  Collection<int, BankTransaction>  $lines */
    private function asEntries(BankAccount $account, Collection $lines, Category $category, PaymentMethod $own, string $side, User $by, bool $approve): void
    {
        foreach ($lines as $line) {
            $entry = Transaction::create([
                'company_id' => $account->company_id,
                'type' => $category->type,
                'amount' => $line->{$side},
                'category_id' => $category->id,
                'date' => $line->date->toDateString(),
                'payment_method' => $own->key,
                'particulars' => $line->description,
                'bank_account_id' => $account->id,
                'bank_txn_id' => $line->id,
                'is_reconciled' => true,
                'created_by_id' => $by->id,
                'source' => 'bank_reconciliation',
                'source_id' => $line->id,
                'status' => $approve ? 'approved' : 'pending',
                'approved_by' => $approve ? $by->id : null,
                'approved_at' => $approve ? now() : null,
            ]);

            $line->update(['is_matched' => true, 'matched_txn_id' => $entry->id, 'match_confidence' => 100]);
        }
    }

    /**
     * One transfer shows on both accounts. Whichever side is sorted second
     * finds the transfer the first one wrote, so it is counted once.
     *
     * @param  Collection<int, BankTransaction>  $lines
     * @return list<string> the transfers written here
     */
    private function asTransfers(BankAccount $account, Collection $lines, PaymentMethod $own, PaymentMethod $other, string $side, User $by): array
    {
        [$from, $to] = $side === 'debit' ? [$own, $other] : [$other, $own];
        $written = $matches = $taken = [];

        foreach ($lines as $line) {
            $day = CarbonImmutable::parse($line->date);
            $transfer = ContraEntry::where('company_id', $account->company_id)
                ->where('from_method', $from->key)->where('to_method', $to->key)
                ->where('amount', $line->{$side})
                ->whereDateFrom('date', $day->subDays(self::DAYS_APART)->toDateString())
                ->whereDateUpTo('date', $day->addDays(self::DAYS_APART)->toDateString())
                ->whereNotIn('id', $taken)
                ->whereNotIn('id', DB::table('bank_match_entries')->select('entry_id')
                    ->join('bank_matches', 'bank_matches.id', '=', 'bank_match_entries.bank_match_id')
                    ->where('entry_type', 'contra')->where('bank_account_id', $account->id))
                ->get()->sortBy(fn (ContraEntry $c) => abs($day->diffInDays($c->date)))->first();

            // Matching asks for a reason when an entry is on a bank line already.
            // Here that is the other account's end of the same transfer.
            $note = $transfer ? 'Both ends of one transfer' : null;

            if (! $transfer) {
                $transfer = ContraEntry::create([
                    'company_id' => $account->company_id,
                    'date' => $day->toDateString(),
                    'reference' => mb_substr((string) $line->description, 0, 100) ?: 'Bank transfer',
                    'from_method' => $from->key,
                    'to_method' => $to->key,
                    'amount' => $line->{$side},
                    'created_by' => $by->id,
                ]);
                $written[] = $transfer->id;
            }

            $taken[] = $transfer->id;
            $matches[] = ['lines' => [$line->id], 'entries' => [['type' => 'contra', 'id' => $transfer->id]], 'note' => $note];
        }

        if ($refused = $this->matches->confirm($account, $matches, $by)['refused']) {
            throw new InvalidArgumentException($refused[0]['message']);
        }

        return $written;
    }

    /** Takes a sort back: its entries go, its lines are open again. */
    public function undo(BankSort $sort, User $by): int
    {
        return DB::transaction(function () use ($sort, $by) {
            Company::whereKey($sort->company_id)->lockForUpdate()->first();

            $lines = $sort->lines()->with('matchedTransaction')->get();
            $matches = $lines->pluck('bank_match_id')->filter()->unique();
            $written = (array) $sort->contra_ids;

            $elsewhere = DB::table('bank_match_entries')->where('entry_type', 'contra')
                ->whereIn('entry_id', $written)->whereNotIn('bank_match_id', $matches)->count();
            if ($elsewhere > 0) {
                throw new InvalidArgumentException("The other account's side of {$elsewhere} of these transfers is sorted too. Take that back first.");
            }

            foreach ($lines->pluck('matchedTransaction')->filter() as $entry) {
                $posted = $this->ledger->postedEntryFor($entry);
                if ($posted && ! $posted->is_reversed) {
                    $this->posting->reverse($posted, CarbonImmutable::parse($posted->entry_date), 'Bank lines sorted again', $by);
                }
                $entry->deletionReason = 'Bank lines sorted again';
                $entry->delete();
            }
            foreach (BankMatch::whereIn('id', $matches)->get() as $match) {
                $this->matches->undo($match);
            }
            foreach (ContraEntry::whereIn('id', $written)->get() as $transfer) {
                $transfer->deletionReason = 'Bank lines sorted again';
                $transfer->delete();
            }

            $sort->lines()->update(['is_matched' => false, 'matched_txn_id' => null, 'match_confidence' => 0, 'bank_sort_id' => null]);
            $sort->delete();

            return $lines->count();
        });
    }

    /** Takes back lines that were added together, while no person has used one. What the app matched by itself goes too. */
    public function removeImport(ImportBatch $batch): int
    {
        return DB::transaction(function () use ($batch) {
            $lines = BankTransaction::where('company_id', $batch->company_id)->where('import_batch_id', $batch->id)->lockForUpdate()->get();
            $own = BankMatch::whereIn('id', $lines->pluck('bank_match_id')->filter()->unique())->where('automatic', true)->get();
            $own->each(fn (BankMatch $match) => $this->matches->undo($match));
            $used = $lines->where('is_matched', true)->whereNotIn('bank_match_id', $own->pluck('id'))->count();
            if ($used > 0) {
                throw new InvalidArgumentException("{$used} of these lines are already sorted or matched. Take that back first.");
            }
            BankTransaction::where('import_batch_id', $batch->id)->where('company_id', $batch->company_id)->delete();
            $batch->delete();

            return $lines->count();
        });
    }

    /** @return 'debit'|'credit' */
    private function side(string $direction): string
    {
        return $direction === 'in' ? 'credit' : 'debit';
    }

    /** The payment method that stands for this account, which is where its balance is kept. */
    private function methodOf(BankAccount $account): PaymentMethod
    {
        return PaymentMethod::where('company_id', $account->company_id)->where('is_active', true)
            ->where('bank_account_id', $account->id)->first()
            ?? throw new InvalidArgumentException('Link this bank account to a payment method first, under Settings, Payment Methods.');
    }

    private function refuseABusiness(BankAccount $account): void
    {
        if ($account->company->profile !== 'personal') {
            throw new InvalidArgumentException('Only personal finances are sorted from the bank. A business matches its bank'
                .' lines to what is already in its books, on the Bank Reconciliation page. Nothing was changed.');
        }
    }
}

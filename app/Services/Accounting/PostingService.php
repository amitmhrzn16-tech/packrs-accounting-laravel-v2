<?php

namespace App\Services\Accounting;

use App\Exceptions\Accounting\PostingException;
use App\Models\Account;
use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The core double-entry posting engine.
 *
 * Every business event that moves money is ultimately routed through this
 * service. It is the one place that decides whether a set of debit/credit
 * lines is valid, finds the right fiscal period, enforces period locks,
 * converts amounts to the company base currency and writes the ledger rows.
 */
class PostingService
{
    /**
     * Drift tolerance when checking balanced totals. 1e-4 (4dp) is the ledger
     * storage precision; anything less is treated as equal.
     */
    public const TOLERANCE_SCALE = 4;

    public function __construct(
        private readonly EntryNumberGenerator $entryNumbers,
        private readonly FiscalPeriodService $periods,
    ) {}

    /**
     * Create a draft journal entry. No period-lock enforcement; entry can be
     * edited or deleted later. Not visible to ledger reports.
     *
     * @param  JournalLineDraft[]  $lines
     */
    public function draft(
        Company $company,
        CarbonInterface $entryDate,
        int $currencyId,
        string $exchangeRate,
        array $lines,
        ?string $memo = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?User $createdBy = null,
    ): JournalEntry {
        return $this->createEntry(
            company: $company,
            entryDate: $entryDate,
            currencyId: $currencyId,
            exchangeRate: $exchangeRate,
            lines: $lines,
            memo: $memo,
            sourceType: $sourceType,
            sourceId: $sourceId,
            createdBy: $createdBy,
            post: false,
        );
    }

    /**
     * Create and post a journal entry atomically. Validates balance, resolves
     * the fiscal period, enforces period lock, writes entry + lines, flips
     * is_posted=true.
     *
     * @param  JournalLineDraft[]  $lines
     */
    public function post(
        Company $company,
        CarbonInterface $entryDate,
        int $currencyId,
        string $exchangeRate,
        array $lines,
        ?string $memo = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?User $createdBy = null,
    ): JournalEntry {
        return $this->createEntry(
            company: $company,
            entryDate: $entryDate,
            currencyId: $currencyId,
            exchangeRate: $exchangeRate,
            lines: $lines,
            memo: $memo,
            sourceType: $sourceType,
            sourceId: $sourceId,
            createdBy: $createdBy,
            post: true,
        );
    }

    /**
     * Flip an existing draft entry to posted. Useful when a document is
     * saved-as-draft first and confirmed later.
     */
    public function postDraft(JournalEntry $entry, ?User $postedBy = null): JournalEntry
    {
        if ($entry->is_posted) {
            return $entry;
        }

        $period = FiscalPeriod::query()->find($entry->fiscal_period_id);
        if ($period && $period->is_locked) {
            throw PostingException::periodLocked($entry->entry_date->toDateString());
        }

        $postedBy ??= Auth::user();

        $entry->forceFill([
            'is_posted' => true,
            'posted_at' => now(),
            'posted_by' => $postedBy?->id,
        ])->save();

        return $entry;
    }

    /**
     * Reverse a posted entry. Generates a new balanced entry with flipped
     * debit/credit sums, links both via reverses_id / reversed_by_id.
     */
    public function reverse(JournalEntry $entry, CarbonInterface $reversalDate, ?string $memo = null, ?User $by = null): JournalEntry
    {
        if (! $entry->is_posted) {
            throw PostingException::notPosted();
        }

        if ($entry->is_reversed) {
            throw PostingException::alreadyReversed();
        }

        $company = $entry->company;

        $lines = $entry->lines->map(fn (JournalLine $line) => new JournalLineDraft(
            accountId: $line->account_id,
            debit: (string) $line->credit,
            credit: (string) $line->debit,
            memo: $line->memo,
            analyticTags: $line->analytic_tags,
        ))->all();

        return DB::transaction(function () use ($entry, $reversalDate, $memo, $by, $company, $lines) {
            $reversal = $this->createEntry(
                company: $company,
                entryDate: $reversalDate,
                currencyId: $entry->currency_id,
                exchangeRate: (string) $entry->exchange_rate,
                lines: $lines,
                memo: $memo ?? "Reversal of {$entry->entry_no}",
                sourceType: $entry->source_type,
                sourceId: $entry->source_id,
                createdBy: $by,
                post: true,
            );

            $reversal->reverses_id = $entry->id;
            $reversal->save();

            $entry->is_reversed = true;
            $entry->reversed_by_id = $reversal->id;
            $entry->save();

            return $reversal;
        });
    }

    /**
     * @param  JournalLineDraft[]  $lines
     */
    private function createEntry(
        Company $company,
        CarbonInterface $entryDate,
        int $currencyId,
        string $exchangeRate,
        array $lines,
        ?string $memo,
        ?string $sourceType,
        ?int $sourceId,
        ?User $createdBy,
        bool $post,
    ): JournalEntry {
        if (count($lines) < 2) {
            throw PostingException::emptyLines();
        }

        $this->validateLines($lines);
        $this->validateBalance($lines);
        $this->validateAccounts($company, $lines);

        $period = $this->periods->findForDate($company, $entryDate);
        if (! $period) {
            throw PostingException::noPeriodForDate($entryDate->toDateString());
        }

        if ($post && $period->is_locked) {
            throw PostingException::periodLocked($entryDate->toDateString());
        }

        $createdBy ??= Auth::user();
        $fy = $period->fiscalYear;
        $entryNo = $this->entryNumbers->nextFor($company, $fy?->name ?? 'FY');
        $rate = BigDecimal::of($exchangeRate);

        return DB::transaction(function () use ($company, $entryDate, $currencyId, $exchangeRate, $lines, $memo, $sourceType, $sourceId, $createdBy, $post, $period, $entryNo, $rate) {
            $entry = new JournalEntry;
            $entry->forceFill([
                'company_id' => $company->id,
                'entry_no' => $entryNo,
                'entry_date' => $entryDate->toDateString(),
                'fiscal_period_id' => $period->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'memo' => $memo,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'is_posted' => $post,
                'posted_at' => $post ? now() : null,
                'posted_by' => $post ? $createdBy?->id : null,
                'created_by' => $createdBy?->id,
            ])->save();

            foreach ($lines as $i => $line) {
                $debit = BigDecimal::of($line->debit);
                $credit = BigDecimal::of($line->credit);

                $debitBase = $debit->multipliedBy($rate)->toScale(self::TOLERANCE_SCALE, RoundingMode::HALF_UP);
                $creditBase = $credit->multipliedBy($rate)->toScale(self::TOLERANCE_SCALE, RoundingMode::HALF_UP);

                JournalLine::create([
                    'journal_entry_id' => $entry->id,
                    'line_no' => $i + 1,
                    'account_id' => $line->accountId,
                    'debit' => (string) $debit,
                    'credit' => (string) $credit,
                    'debit_base' => (string) $debitBase,
                    'credit_base' => (string) $creditBase,
                    'memo' => $line->memo,
                    'analytic_tags' => $line->analyticTags,
                ]);
            }

            return $entry->load('lines.account');
        });
    }

    /** @param JournalLineDraft[] $lines */
    private function validateLines(array $lines): void
    {
        foreach ($lines as $i => $line) {
            $debit = BigDecimal::of($line->debit);
            $credit = BigDecimal::of($line->credit);

            $debitZero = $debit->isZero();
            $creditZero = $credit->isZero();

            if ($debit->isNegative() || $credit->isNegative()) {
                throw PostingException::invalidLine($i + 1);
            }
            if ($debitZero && $creditZero) {
                throw PostingException::invalidLine($i + 1);
            }
            if (! $debitZero && ! $creditZero) {
                throw PostingException::invalidLine($i + 1);
            }
        }
    }

    /** @param JournalLineDraft[] $lines */
    private function validateBalance(array $lines): void
    {
        $debitTotal = BigDecimal::zero();
        $creditTotal = BigDecimal::zero();

        foreach ($lines as $line) {
            $debitTotal = $debitTotal->plus($line->debit);
            $creditTotal = $creditTotal->plus($line->credit);
        }

        $debitTotal = $debitTotal->toScale(self::TOLERANCE_SCALE, RoundingMode::HALF_UP);
        $creditTotal = $creditTotal->toScale(self::TOLERANCE_SCALE, RoundingMode::HALF_UP);

        if ($debitTotal->compareTo($creditTotal) !== 0) {
            throw PostingException::unbalanced((string) $debitTotal, (string) $creditTotal);
        }
    }

    /** @param JournalLineDraft[] $lines */
    private function validateAccounts(Company $company, array $lines): void
    {
        $accountIds = collect($lines)->pluck('accountId')->unique()->values();

        $accounts = Account::withoutGlobalScope('company')
            ->whereIn('id', $accountIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        foreach ($accountIds as $id) {
            if (! $accounts->has($id)) {
                throw PostingException::accountNotFound((int) $id);
            }
            if ($accounts[$id]->company_id !== $company->id) {
                throw PostingException::accountWrongCompany((int) $id);
            }
        }
    }
}

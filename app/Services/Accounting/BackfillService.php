<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AdvancePayment;
use App\Models\AdvanceRecovery;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DmsRiderSettlement;
use App\Models\DmsSyncConfig;
use App\Models\JournalEntry;
use App\Models\NcmCodTransfer;
use App\Models\SalaryPayment;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Converts legacy single-entry rows into proper double-entry journal entries.
 * Idempotent — re-running skips any row already linked via source_type/source_id.
 *
 * Returned shape:
 *   ['migrated' => int, 'skipped' => int, 'errors' => [['id'=>..,'error'=>..]]]
 */
class BackfillService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly CategoryAccountMapper $categoryMapper,
        private readonly PaymentMethodAccountMapper $paymentMapper,
        private readonly CodClearingAccounts $codClearing,
    ) {}

    public function run(Company $company, ?User $by = null): array
    {
        return [
            'transactions' => $this->backfillTransactions($company, $by),
            'salary_payments' => $this->backfillSalaryPayments($company, $by),
            'advances_issued' => $this->backfillAdvancesIssued($company, $by),
            'advance_recoveries' => $this->backfillAdvanceRecoveries($company, $by),
            'daily_cash' => $this->backfillDailyCash($company, $by),
            'cod_cashouts' => $this->backfillCodCashouts($company, $by),
        ];
    }

    public function backfillTransactions(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        Transaction::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', '!=', 'rejected')
            ->orderBy('date')
            ->chunkById(200, function ($rows) use ($company, $by, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $txn) {
                    if ($this->alreadyPosted('Transaction', $txn->id)) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $this->postTransaction($company, $txn, $by);
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $txn->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    private function postTransaction(Company $company, Transaction $txn, ?User $by): JournalEntry
    {
        $amount = (string) $txn->amount;
        $date = CarbonImmutable::parse($txn->date);
        $method = $txn->payment_method ?: 'cash';
        $bankAccountId = $txn->bank_account_id;

        $assetAccount = $this->paymentMapper->forPayment($company, $method, $bankAccountId);
        $catAccount = $this->categoryMapper->forTransaction($company, $txn->type, $txn->category_id);

        [$debitAccount, $creditAccount] = $txn->type === 'income'
            ? [$assetAccount, $catAccount]       // DR cash/bank, CR income
            : [$catAccount, $assetAccount];      // DR expense, CR cash/bank

        return $this->posting->post(
            company: $company,
            entryDate: $date,
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: [
                new JournalLineDraft(accountId: $debitAccount->id, debit: $amount, memo: $txn->particulars),
                new JournalLineDraft(accountId: $creditAccount->id, credit: $amount, memo: $txn->particulars),
            ],
            memo: $txn->particulars ?: ('Migrated '.ucfirst($txn->type)),
            sourceType: 'Transaction',
            sourceId: $this->legacyToSourceId($txn->id),
            createdBy: $by,
        );
    }

    public function backfillSalaryPayments(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        SalaryPayment::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', 'paid')
            ->orderBy('paid_date')
            ->chunkById(200, function ($rows) use ($company, $by, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $sp) {
                    if ($this->alreadyPosted('SalaryPayment', $sp->id)) {
                        $skipped++;

                        continue;
                    }
                    try {
                        $this->postSalary($company, $sp, $by);
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $sp->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    private function postSalary(Company $company, SalaryPayment $sp, ?User $by): JournalEntry
    {
        $salaryExpense = $this->accountByCode($company, '6100');
        $bonusExpense = $this->accountByCode($company, '6110');
        $advances = $this->accountByCode($company, '1150');
        $asset = $this->paymentMapper->forPayment($company, $sp->payment_method ?: 'bank_transfer');

        $date = CarbonImmutable::parse($sp->paid_date ?: $sp->created_at);

        $lines = [];
        if ((float) $sp->base_salary > 0) {
            $lines[] = new JournalLineDraft(accountId: $salaryExpense->id, debit: (string) $sp->base_salary, memo: "Salary {$sp->month}");
        }
        if ((float) $sp->bonus > 0) {
            $lines[] = new JournalLineDraft(accountId: $bonusExpense->id, debit: (string) $sp->bonus, memo: "Bonus {$sp->month}");
        }
        // Deductions reduce salary expense.
        if ((float) $sp->deductions > 0) {
            $lines[] = new JournalLineDraft(accountId: $salaryExpense->id, credit: (string) $sp->deductions, memo: "Deductions {$sp->month}");
        }
        // Advance deduction: credit Advances to Staff (recovering a prior advance).
        if ((float) $sp->advance_deduction > 0) {
            $lines[] = new JournalLineDraft(accountId: $advances->id, credit: (string) $sp->advance_deduction, memo: "Advance recovery {$sp->month}");
        }

        // Net pay leaves via bank/cash.
        $lines[] = new JournalLineDraft(accountId: $asset->id, credit: (string) $sp->net_amount, memo: "Net pay {$sp->month}");

        return $this->posting->post(
            company: $company,
            entryDate: $date,
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: $lines,
            memo: "Salary {$sp->month} (staff #{$sp->staff_id})",
            sourceType: 'SalaryPayment',
            sourceId: $this->legacyToSourceId($sp->id),
            createdBy: $by,
        );
    }

    public function backfillAdvancesIssued(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        AdvancePayment::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', '!=', 'cancelled')
            ->orderBy('date')
            ->chunkById(200, function ($rows) use ($company, $by, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $adv) {
                    if ($this->alreadyPosted('AdvancePayment', $adv->id)) {
                        $skipped++;

                        continue;
                    }
                    try {
                        $advances = $this->accountByCode($company, '1150');
                        $asset = $this->paymentMapper->forPayment($company, $adv->payment_method ?: 'cash');

                        $this->posting->post(
                            company: $company,
                            entryDate: CarbonImmutable::parse($adv->date),
                            currencyId: $company->base_currency_id,
                            exchangeRate: '1',
                            lines: [
                                new JournalLineDraft(accountId: $advances->id, debit: (string) $adv->amount, memo: $adv->reason),
                                new JournalLineDraft(accountId: $asset->id, credit: (string) $adv->amount, memo: $adv->reason),
                            ],
                            memo: 'Advance to staff #'.$adv->staff_id,
                            sourceType: 'AdvancePayment',
                            sourceId: $this->legacyToSourceId($adv->id),
                            createdBy: $by,
                        );
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $adv->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    public function backfillAdvanceRecoveries(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        // Recoveries outside the salary-deduction path (e.g. direct cash repayments).
        //
        // The relation is `advancePayment`; there has never been an `advance`
        // one. Naming it wrongly here threw a BadMethodCallException out of
        // run(), which takes the whole backfill with it — including the daily
        // cash and COD settlements that come after — so nothing has ever
        // reached the books by this route at all. It surfaced as empty books
        // rather than as an error, because nothing had a screen to show them on.
        AdvanceRecovery::query()
            ->whereHas('advancePayment', fn ($q) => $q->withoutGlobalScope('company')->where('company_id', $company->id))
            ->chunkById(200, function ($rows) use ($company, $by, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $rec) {
                    if ($this->alreadyPosted('AdvanceRecovery', $rec->id)) {
                        $skipped++;

                        continue;
                    }
                    try {
                        $advances = $this->accountByCode($company, '1150');
                        $asset = $this->paymentMapper->forPayment($company, 'cash');

                        $this->posting->post(
                            company: $company,
                            entryDate: CarbonImmutable::parse($rec->date),
                            currencyId: $company->base_currency_id,
                            exchangeRate: '1',
                            lines: [
                                new JournalLineDraft(accountId: $asset->id, debit: (string) $rec->amount, memo: $rec->notes),
                                new JournalLineDraft(accountId: $advances->id, credit: (string) $rec->amount, memo: $rec->notes),
                            ],
                            memo: 'Advance recovery',
                            sourceType: 'AdvanceRecovery',
                            sourceId: $this->legacyToSourceId($rec->id),
                            createdBy: $by,
                        );
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $rec->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    public function backfillDailyCash(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        $ridersSettleFrom = $this->ridersSettleThroughDmsFrom($company);

        DailyCashPayment::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', 'approved')
            // NCM's transfers, entered automatically. What follows would post
            // vendors' COD as a miscellaneous expense. They wait here, unposted,
            // for the rule that posts collections to what is owed to vendors.
            ->whereNotIn('id', NcmCodTransfer::where('company_id', $company->id)
                ->whereNotNull('collection_entry_id')
                ->select('collection_entry_id'))
            ->orderBy('date')
            ->chunkById(200, function ($rows) use ($company, $by, $ridersSettleFrom, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $dc) {
                    if ($this->alreadyPosted('DailyCashPayment', $dc->id)) {
                        $skipped++;

                        continue;
                    }
                    try {
                        if ($ridersSettleFrom !== null
                            && $this->isRiderHandover($dc->category)
                            && $dc->date->toDateString() >= $ridersSettleFrom) {
                            $this->postRiderHandover($company, $dc, $by);
                            $migrated++;

                            continue;
                        }

                        $expenseAccount = $this->accountByCode($company, '6900'); // Miscellaneous if no category
                        $cash = $this->paymentMapper->forPayment($company, $dc->payment_method ?: 'cash');

                        $this->posting->post(
                            company: $company,
                            entryDate: CarbonImmutable::parse($dc->date),
                            currencyId: $company->base_currency_id,
                            exchangeRate: '1',
                            lines: [
                                new JournalLineDraft(accountId: $expenseAccount->id, debit: (string) $dc->amount, memo: $dc->description),
                                new JournalLineDraft(accountId: $cash->id, credit: (string) $dc->amount, memo: $dc->description),
                            ],
                            memo: 'Daily cash: '.($dc->category ?: 'uncategorised'),
                            sourceType: 'DailyCashPayment',
                            sourceId: $this->legacyToSourceId($dc->id),
                            createdBy: $by,
                        );
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $dc->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    /**
     * From which day this company books a rider's delivered COD from the DMS,
     * or null when it does not.
     *
     * When it does, the DMS rider sync drafts "COD Held by Riders up" for each
     * rider's day, and the cash a rider hands in has to bring that account back
     * down. Posting it as Misc Expense, as the general rule below does, would
     * book money coming in as money going out and leave the riders' balance
     * climbing for ever.
     *
     * Only from the first day the rider sync has settled. A handover from
     * before that has no delivery entry to settle against, and posting it
     * against COD Held by Riders would push that account below zero.
     */
    private function ridersSettleThroughDmsFrom(Company $company): ?string
    {
        $config = DmsSyncConfig::where('company_id', $company->id)
            ->where('post_rider_settlements', true)
            ->first();

        if (! $config) {
            return null;
        }

        $first = DmsRiderSettlement::where('company_id', $company->id)->min('date');

        // Days before riders_counted_from were read to be looked at. Nothing was drafted for them.
        return $first ? max(substr((string) $first, 0, 10), (string) $config->riders_counted_from?->toDateString()) : null;
    }

    /**
     * The same test the payment balances use for money coming in from riders:
     * `rider_collection` from the rider app, and the hand-typed "COD collection".
     */
    private function isRiderHandover(?string $category): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', (string) $category));

        return in_array($normalized, ['rider_collection', 'cod_collection'], true);
    }

    /**
     * A rider handing in the day's COD: cash or Fonepay up, COD Held by Riders
     * down. One debit line per payment method the rider used, read from the
     * row's own lines, so a mixed cash-and-Fonepay handover lands in both.
     */
    private function postRiderHandover(Company $company, DailyCashPayment $dc, ?User $by): JournalEntry
    {
        $heldByRiders = $this->codClearing->heldByRiders($company);
        $memo = $dc->description ?: 'Rider collection';

        $parts = collect($dc->lines ?: [])
            ->filter(fn ($l) => (float) ($l['amount'] ?? 0) > 0)
            ->map(fn ($l) => [
                'method' => (string) ($l['payment_method'] ?? $dc->payment_method ?? 'cash'),
                'amount' => (float) $l['amount'],
            ])
            ->values();

        if ($parts->isEmpty()) {
            $parts = collect([['method' => $dc->payment_method ?: 'cash', 'amount' => (float) $dc->amount]]);
        }

        $lines = [];
        $total = 0.0;
        foreach ($parts as $part) {
            $method = $part['method'] === 'mixed' ? 'cash' : $part['method'];
            $account = $this->paymentMapper->forPayment($company, $method);
            $amount = number_format($part['amount'], 2, '.', '');
            $lines[] = new JournalLineDraft(accountId: $account->id, debit: $amount, memo: $memo);
            $total += $part['amount'];
        }

        $lines[] = new JournalLineDraft(
            accountId: $heldByRiders->id,
            credit: number_format($total, 2, '.', ''),
            memo: $memo,
            analyticTags: ['staff_id' => $dc->staff_id],
        );

        return $this->posting->post(
            company: $company,
            entryDate: CarbonImmutable::parse($dc->date),
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: $lines,
            memo: 'Rider collection handed in',
            sourceType: 'DailyCashPayment',
            sourceId: $this->legacyToSourceId($dc->id),
            createdBy: $by,
        );
    }

    public function backfillCodCashouts(Company $company, ?User $by): array
    {
        $migrated = 0;
        $skipped = 0;
        $errors = [];

        CodCashout::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', 'completed')
            ->orderBy('date')
            ->chunkById(200, function ($rows) use ($company, $by, &$migrated, &$skipped, &$errors) {
                foreach ($rows as $cod) {
                    if ($this->alreadyPosted('CodCashout', $cod->id)) {
                        $skipped++;

                        continue;
                    }
                    try {
                        $this->postCodCashout($company, $cod, $by);
                        $migrated++;
                    } catch (\Throwable $e) {
                        $errors[] = ['id' => $cod->id, 'error' => $e->getMessage()];
                    }
                }
            });

        return compact('migrated', 'skipped', 'errors');
    }

    private function postCodCashout(Company $company, CodCashout $cod, ?User $by): JournalEntry
    {
        // Logistics-specific posting. See ChartOfAccountsTemplates::logistics.
        // Accounts may not exist if the template wasn't logistics — fall back.
        $bank = $this->paymentMapper->forPayment($company, $cod->payment_method ?: 'bank_transfer');
        $commissionIncome = $this->accountByCodeOrNull($company, '4120') ?? $this->accountByCode($company, '4900');
        $insideCharges = $this->accountByCodeOrNull($company, '5100') ?? $this->accountByCode($company, '6900');
        $outsideCharges = $this->accountByCodeOrNull($company, '5200') ?? $this->accountByCode($company, '6900');
        $cancellation = $this->accountByCodeOrNull($company, '5300') ?? $this->accountByCode($company, '6900');
        $bankingCharges = $this->accountByCodeOrNull($company, '5400') ?? $this->accountByCode($company, '6700');
        $additional = $this->accountByCode($company, '6900');
        $codReceivable = $this->accountByCodeOrNull($company, '1300') ?? $this->accountByCode($company, '1130');

        $lines = [];

        // Cash lands in bank.
        if ((float) $cod->cashout_amount > 0) {
            $lines[] = new JournalLineDraft(accountId: $bank->id, debit: (string) $cod->cashout_amount, memo: 'COD payout');
        }

        // Our fee.
        if ((float) $cod->commission > 0) {
            $lines[] = new JournalLineDraft(accountId: $commissionIncome->id, credit: (string) $cod->commission, memo: 'COD commission');
        }

        // Various charges (expense).
        foreach ([
            ['inside_valley_charges', $insideCharges],
            ['outside_valley_charges', $outsideCharges],
            ['cancellation_charges', $cancellation],
            ['banking_charges', $bankingCharges],
            ['additional_charges', $additional],
        ] as [$field, $account]) {
            $amount = (float) $cod->{$field};
            if ($amount > 0) {
                $lines[] = new JournalLineDraft(accountId: $account->id, debit: (string) $amount, memo: $field);
            }
        }

        // The counter-credit to COD receivable must balance. Collection amount is the gross that was collected and is now being settled.
        $grossCollection = (float) ($cod->collection_amount ?: $cod->total_cod_payment);
        if ($grossCollection > 0) {
            $lines[] = new JournalLineDraft(accountId: $codReceivable->id, credit: (string) $grossCollection, memo: 'COD receivable settled');
        }

        // Any residual imbalance rolls into misc expense/income to keep the JE valid.
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $l) {
            $debit += (float) $l->debit;
            $credit += (float) $l->credit;
        }
        $diff = round($credit - $debit, 4);
        if (abs($diff) > 0.0001) {
            if ($diff > 0) {
                $lines[] = new JournalLineDraft(accountId: $additional->id, debit: (string) $diff, memo: 'COD balancing adjustment');
            } else {
                $lines[] = new JournalLineDraft(accountId: $commissionIncome->id, credit: (string) abs($diff), memo: 'COD balancing adjustment');
            }
        }

        return $this->posting->post(
            company: $company,
            entryDate: CarbonImmutable::parse($cod->date),
            currencyId: $company->base_currency_id,
            exchangeRate: '1',
            lines: $lines,
            memo: "COD cashout — {$cod->vendor_name}",
            sourceType: 'CodCashout',
            sourceId: $this->legacyToSourceId($cod->id),
            createdBy: $by,
        );
    }

    /**
     * What this run would post for the period and has not yet: income and
     * expense transactions, and completed COD cashouts.
     *
     * The same eligibility the run itself uses (a transaction that is not
     * rejected, a cashout that is completed) and the same link
     * (source_type + derived source_id), so "not yet in the ledger" here means
     * exactly "the next `accounting:backfill` would post it". That is the
     * answer to an income statement reading zero while the Profit & Loss page
     * does not — the records exist, and the nightly conversion has not reached
     * them.
     *
     * Read-only. It posts nothing.
     *
     * @return array<string, mixed>
     */
    public function notYetPosted(Company $company, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $result = [
            'income_transactions' => ['count' => 0, 'amount' => 0.0],
            'expense_transactions' => ['count' => 0, 'amount' => 0.0],
            'completed_cod_cashouts' => ['count' => 0, 'commission' => 0.0, 'collection' => 0.0],
        ];

        Transaction::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', '!=', 'rejected')
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->select(['id', 'type', 'amount'])
            ->chunkById(500, function ($rows) use (&$result) {
                $posted = $this->postedIds('Transaction', $rows->pluck('id')->all());
                foreach ($rows as $txn) {
                    if (isset($posted[$this->legacyToSourceId($txn->id)])) {
                        continue;
                    }
                    $key = $txn->type === 'income' ? 'income_transactions' : 'expense_transactions';
                    $result[$key]['count']++;
                    $result[$key]['amount'] += (float) $txn->amount;
                }
            });

        CodCashout::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('status', 'completed')
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->select(['id', 'commission', 'collection_amount', 'total_cod_payment'])
            ->chunkById(500, function ($rows) use (&$result) {
                $posted = $this->postedIds('CodCashout', $rows->pluck('id')->all());
                foreach ($rows as $cod) {
                    if (isset($posted[$this->legacyToSourceId($cod->id)])) {
                        continue;
                    }
                    $result['completed_cod_cashouts']['count']++;
                    $result['completed_cod_cashouts']['commission'] += (float) $cod->commission;
                    $result['completed_cod_cashouts']['collection'] += (float) ($cod->collection_amount ?: $cod->total_cod_payment);
                }
            });

        array_walk_recursive($result, function (&$v) {
            if (is_float($v)) {
                $v = round($v, 2);
            }
        });

        $lastPosted = JournalEntry::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereIn('source_type', ['Transaction', 'CodCashout'])
            ->max('entry_date');

        return $result + [
            // The latest record date the nightly run has converted, so a reader
            // can see where the ledger stops rather than infer it.
            'ledger_last_posted_record_date' => $lastPosted ? substr((string) $lastPosted, 0, 10) : null,
        ];
    }

    /**
     * Which of these legacy rows already have an entry, as a set of derived
     * source ids. One query per chunk rather than one per row.
     *
     * @param  string[]  $legacyUuids
     * @return array<int, true>
     */
    private function postedIds(string $sourceType, array $legacyUuids): array
    {
        if ($legacyUuids === []) {
            return [];
        }

        return JournalEntry::withoutGlobalScope('company')
            ->where('source_type', $sourceType)
            ->whereIn('source_id', array_map(fn ($id) => $this->legacyToSourceId($id), $legacyUuids))
            ->pluck('source_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /** The ledger entry this income or expense was posted as, if it was. */
    public function postedEntryFor(Transaction $txn): ?JournalEntry
    {
        return JournalEntry::withoutGlobalScope('company')
            ->where('company_id', $txn->company_id)
            ->where('source_type', 'Transaction')
            ->where('source_id', $this->legacyToSourceId($txn->id))
            ->whereNull('reverses_id')
            ->first();
    }

    private function alreadyPosted(string $sourceType, string $legacyUuid): bool
    {
        return JournalEntry::withoutGlobalScope('company')
            ->where('source_type', $sourceType)
            ->where('source_id', $this->legacyToSourceId($legacyUuid))
            ->exists();
    }

    /**
     * journal_entries.source_id is unsigned bigint, but legacy rows use UUIDs.
     * We derive a stable 63-bit int from the UUID so we can still answer
     * "have I migrated this row?" — the original UUID stays recoverable via
     * JournalEntry.memo + source_type composite lookups when needed.
     */
    private function legacyToSourceId(string $uuid): int
    {
        // 15 hex chars = 60 bits, well within 63-bit signed int range.
        $hash = substr(hash('sha256', $uuid), 0, 15);

        return (int) hexdec($hash);
    }

    private function accountByCode(Company $company, string $code)
    {
        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->firstOrFail();
    }

    private function accountByCodeOrNull(Company $company, string $code)
    {
        return Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->first();
    }
}

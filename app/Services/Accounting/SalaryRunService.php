<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Batch-posts payroll for a month across multiple staff in ONE consolidated
 * journal entry. Accepts an array of staff lines; creates SalaryPayment rows
 * and a single balanced JE.
 */
class SalaryRunService
{
    public const SCALE = 4;

    public function __construct(
        private readonly PostingService $posting,
        private readonly PaymentMethodAccountMapper $paymentMapper,
    ) {}

    /**
     * @param array<int, array{staff_id:string, base_salary:string, bonus?:string,
     *   deductions?:string, advance_deduction?:string}> $lines
     */
    public function runForMonth(
        Company $company,
        string $month,   // e.g. "2026-06"
        array $lines,
        string $paymentMethod = 'bank_transfer',
        ?User $by = null,
    ): array {
        if (count($lines) === 0) {
            throw new \InvalidArgumentException('Payroll run needs at least one staff line.');
        }

        return DB::transaction(function () use ($company, $month, $lines, $paymentMethod, $by) {
            $salaryExpense = Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)->where('code', '6100')->firstOrFail();
            $bonusExpense = Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)->where('code', '6110')->firstOrFail();
            $advances = Account::withoutGlobalScope('company')
                ->where('company_id', $company->id)->where('code', '1150')->firstOrFail();
            $bank = $this->paymentMapper->forPayment($company, $paymentMethod);

            $aggBase = BigDecimal::zero();
            $aggBonus = BigDecimal::zero();
            $aggDeduction = BigDecimal::zero();
            $aggAdvance = BigDecimal::zero();
            $aggNet = BigDecimal::zero();

            $payDate = CarbonImmutable::parse($month . '-01')->endOfMonth();
            $salaryPayments = [];

            foreach ($lines as $line) {
                $staff = Staff::withoutGlobalScope('company')
                    ->where('company_id', $company->id)
                    ->where('id', $line['staff_id'])
                    ->firstOrFail();

                $base = BigDecimal::of((string) ($line['base_salary'] ?? '0'));
                $bonus = BigDecimal::of((string) ($line['bonus'] ?? '0'));
                $deduction = BigDecimal::of((string) ($line['deductions'] ?? '0'));
                $advance = BigDecimal::of((string) ($line['advance_deduction'] ?? '0'));

                $net = $base->plus($bonus)->minus($deduction)->minus($advance)->toScale(self::SCALE, RoundingMode::HALF_UP);

                $sp = SalaryPayment::create([
                    'company_id' => $company->id,
                    'staff_id' => $staff->id,
                    'month' => $month,
                    'base_salary' => (string) $base,
                    'bonus' => (string) $bonus,
                    'deductions' => (string) $deduction,
                    'advance_deduction' => (string) $advance,
                    'net_amount' => (string) $net,
                    'payment_method' => $paymentMethod,
                    'status' => 'paid',
                    'paid_date' => $payDate->toDateString(),
                    'created_by' => $by?->id,
                ]);

                $salaryPayments[] = $sp;
                $aggBase = $aggBase->plus($base);
                $aggBonus = $aggBonus->plus($bonus);
                $aggDeduction = $aggDeduction->plus($deduction);
                $aggAdvance = $aggAdvance->plus($advance);
                $aggNet = $aggNet->plus($net);
            }

            $jeLines = [];
            if (! $aggBase->isZero()) {
                $jeLines[] = new JournalLineDraft(accountId: $salaryExpense->id, debit: (string) $aggBase, memo: "Salary {$month}");
            }
            if (! $aggBonus->isZero()) {
                $jeLines[] = new JournalLineDraft(accountId: $bonusExpense->id, debit: (string) $aggBonus, memo: "Bonus {$month}");
            }
            if (! $aggDeduction->isZero()) {
                $jeLines[] = new JournalLineDraft(accountId: $salaryExpense->id, credit: (string) $aggDeduction, memo: "Deductions {$month}");
            }
            if (! $aggAdvance->isZero()) {
                $jeLines[] = new JournalLineDraft(accountId: $advances->id, credit: (string) $aggAdvance, memo: "Advance recoveries {$month}");
            }
            $jeLines[] = new JournalLineDraft(accountId: $bank->id, credit: (string) $aggNet, memo: "Net pay {$month}");

            $entry = $this->posting->post(
                company: $company,
                entryDate: $payDate,
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: $jeLines,
                memo: "Payroll run {$month}",
                sourceType: 'SalaryRun',
                sourceId: null,
                createdBy: $by,
            );

            return [
                'month' => $month,
                'journal_entry_id' => $entry->id,
                'entry_no' => $entry->entry_no,
                'totals' => [
                    'base' => (string) $aggBase->toScale(self::SCALE, RoundingMode::HALF_UP),
                    'bonus' => (string) $aggBonus->toScale(self::SCALE, RoundingMode::HALF_UP),
                    'deductions' => (string) $aggDeduction->toScale(self::SCALE, RoundingMode::HALF_UP),
                    'advances' => (string) $aggAdvance->toScale(self::SCALE, RoundingMode::HALF_UP),
                    'net' => (string) $aggNet->toScale(self::SCALE, RoundingMode::HALF_UP),
                ],
                'salary_payment_ids' => array_map(fn (SalaryPayment $sp) => $sp->id, $salaryPayments),
            ];
        });
    }
}

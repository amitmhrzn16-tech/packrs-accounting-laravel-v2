<?php

namespace App\Services\Hr;

use App\Models\ExpenseVoucher;
use App\Models\Transaction;

/**
 * What each staff member's expenses came to in a period, approved and pending
 * kept apart.
 *
 * ## Why this does not just read approved transactions
 *
 * Approving a voucher posts an expense transaction, and that transaction then
 * starts out pending and waits for a second approval on the Transactions page.
 * A report that counted only approved transactions therefore showed nothing
 * for a claim the office had already approved.
 *
 * ## What counts as what
 *
 * Approved: an expense transaction that is approved, or one posted by an
 * approved voucher and not yet approved again in Transactions.
 *
 * Pending: a voucher nobody has decided yet, or a pending expense transaction
 * entered by hand with no voucher behind it.
 *
 * Neither: anything rejected, and a voucher that failed its check. A voucher
 * whose transaction was rejected or deleted is out too, because that is how an
 * approved voucher is undone.
 *
 * ## Counted once
 *
 * An approved voucher is only ever counted through its transaction, and a
 * pending voucher has none, so no claim is added up twice.
 */
class StaffExpenseTotals
{
    /** @return array<string, array{approved: float, pending: float}> by staff id */
    public function between(string $companyId, string $from, string $to): array
    {
        $expenses = fn () => Transaction::where('company_id', $companyId)
            ->where('type', 'expense')
            ->whereNotNull('staff_id')
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to);

        $postedByVoucher = ExpenseVoucher::where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereNotNull('transaction_id')
            ->select('transaction_id');

        $claims = ExpenseVoucher::where('company_id', $companyId)
            ->where('status', 'pending')
            ->where('verification_status', '!=', ExpenseVoucher::VERIFICATION_FAILED)
            ->whereNotNull('staff_id')
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to);

        $totals = [];
        foreach ([
            ['approved', $expenses()->where('status', 'approved')],
            ['approved', $expenses()->where('status', 'pending')->whereIn('id', clone $postedByVoucher)],
            ['pending', $expenses()->where('status', 'pending')->whereNotIn('id', clone $postedByVoucher)],
            ['pending', $claims],
        ] as [$kind, $query]) {
            $sums = $query->toBase()
                ->selectRaw('staff_id, SUM(amount) as total')
                ->groupBy('staff_id')
                ->pluck('total', 'staff_id');

            foreach ($sums as $staffId => $sum) {
                $totals[$staffId] ??= ['approved' => 0.0, 'pending' => 0.0];
                $totals[$staffId][$kind] = round($totals[$staffId][$kind] + (float) $sum, 2);
            }
        }

        return $totals;
    }
}

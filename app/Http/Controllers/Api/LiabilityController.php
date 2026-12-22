<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Accounting\PostingException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\LiabilityEntry;
use App\Models\LiabilityRepayment;
use App\Services\Accounting\JournalLineDraft;
use App\Services\Accounting\PaymentMethodAccountMapper;
use App\Services\Accounting\PostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Loans borrowed and general payables — liabilities the company owes.
 * Outstanding entries surface on the Payables page. Loans are wired to the
 * ledger: borrowing posts Dr Bank / Cr Loans Payable and repayment reverses
 * it (best-effort — skipped if the company has no chart of accounts). Loan
 * cash and repayments also flow through PaymentBalanceService so the
 * bank/cash balance reflects them.
 */
class LiabilityController extends Controller
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly PaymentMethodAccountMapper $mapper,
    ) {}

    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'nullable|in:loan_borrowed,payable',
            'status' => 'nullable|in:outstanding,paid,cancelled',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = LiabilityEntry::where('company_id', $companyId)->with('createdByUser:id,name');

        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['start_date'])) {
            $query->whereDateFrom('date', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDateUpTo('date', $validated['end_date']);
        }

        return response()->json(
            $query->orderBy('date', 'desc')->paginate($validated['per_page'] ?? 20)
        );
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'type' => 'required|in:loan_borrowed,payable',
            'counterparty' => 'required|string|max:255',
            'payment_method' => 'nullable|string|max:100',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'due_date' => 'nullable|date_format:Y-m-d',
            'interest_rate' => 'nullable|numeric|min:0',
            'description' => 'nullable|string|max:1000',
        ]);

        $data['company_id'] = $companyId;
        $data['created_by'] = $request->user()->id;
        $data['status'] = 'outstanding';

        $entry = LiabilityEntry::create($data);

        // Loans post to the ledger: Dr Bank/Cash, Cr Loans Payable.
        if ($entry->type === 'loan_borrowed' && ! empty($entry->payment_method)) {
            $this->postLoanBorrow($companyId, $entry, $request->user());
        }

        return response()->json($entry->fresh('createdByUser:id,name'), 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);

        if ($entry->status === 'paid') {
            return response()->json(['message' => 'Cannot edit a settled entry.'], 422);
        }

        $data = $request->validate([
            'type' => 'sometimes|required|in:loan_borrowed,payable',
            'counterparty' => 'sometimes|required|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'due_date' => 'sometimes|nullable|date_format:Y-m-d',
            'interest_rate' => 'sometimes|nullable|numeric|min:0',
            'description' => 'sometimes|nullable|string|max:1000',
            'status' => 'sometimes|required|in:outstanding,cancelled',
        ]);

        $entry->update($data);

        return response()->json($entry->fresh('createdByUser:id,name'));
    }

    /**
     * Record a repayment against a liability. Payments may be partial: the
     * amount is capped at what's still outstanding, accumulates onto the
     * entry's paid_amount, and the entry only flips to "paid" once fully
     * settled. Each payment is stored as its own liability_repayments row (so
     * a repayment split across cash/bank attributes each part correctly) and,
     * for loans, posts Dr Loans Payable / Cr Bank-Cash to the ledger.
     */
    public function repay(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);

        if ($entry->status !== 'outstanding') {
            return response()->json(['message' => 'Only outstanding entries can be settled.'], 422);
        }

        $alreadyPaid = round((float) ($entry->paid_amount ?? 0), 2);
        $outstanding = round((float) $entry->amount - $alreadyPaid, 2);

        if ($outstanding <= 0) {
            return response()->json(['message' => 'This entry is already fully settled.'], 422);
        }

        $data = $request->validate([
            'paid_amount' => 'required|numeric|min:0.01|max:'.$outstanding,
            'paid_date' => 'required|date_format:Y-m-d',
            'paid_payment_method' => 'nullable|string|max:100',
        ]);

        $thisPayment = round((float) $data['paid_amount'], 2);
        $newPaid = round($alreadyPaid + $thisPayment, 2);
        $fullySettled = $newPaid >= round((float) $entry->amount, 2);

        $repayment = LiabilityRepayment::create([
            'company_id' => $companyId,
            'liability_entry_id' => $entry->id,
            'amount' => $thisPayment,
            'paid_date' => $data['paid_date'],
            'payment_method' => $data['paid_payment_method'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        $entry->update([
            'status' => $fullySettled ? 'paid' : 'outstanding',
            'paid_amount' => $newPaid,
            'paid_date' => $data['paid_date'],
            'paid_payment_method' => $data['paid_payment_method'] ?? null,
        ]);

        // Repaying a loan reverses that portion in the ledger: Dr Loans Payable,
        // Cr Bank/Cash — for this payment's amount only.
        if ($entry->type === 'loan_borrowed' && ! empty($repayment->payment_method)) {
            $this->postLoanRepay($companyId, $entry->fresh(), $request->user(), $repayment);
        }

        return response()->json($entry->fresh('createdByUser:id,name'));
    }

    /**
     * Find-or-create the "Loans Payable" liability account (2150).
     */
    private function loansPayableAccount(Company $company): Account
    {
        $existing = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('type', 'liability')
            ->where('name_en', 'Loans Payable')
            ->first();
        if ($existing) {
            return $existing;
        }

        $parent = Account::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->where('code', '2100')
            ->first();

        return Account::create([
            'company_id' => $company->id,
            'code' => '2150',
            'name_en' => 'Loans Payable',
            'type' => 'liability',
            'subtype' => 'current_liability',
            'normal_balance' => 'credit',
            'parent_id' => $parent?->id,
            'currency_id' => $company->base_currency_id,
            'is_active' => true,
            'is_system' => false,
        ]);
    }

    private function postLoanBorrow(string $companyId, LiabilityEntry $entry, $user): void
    {
        try {
            $company = Company::findOrFail($companyId);
            $bank = $this->mapper->forPayment($company, $entry->payment_method);
            $loan = $this->loansPayableAccount($company);
            $amount = (string) $entry->amount;

            $je = $this->posting->post(
                company: $company,
                entryDate: Carbon::parse($entry->date),
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: [
                    new JournalLineDraft(accountId: $bank->id, debit: $amount, credit: '0'),
                    new JournalLineDraft(accountId: $loan->id, debit: '0', credit: $amount),
                ],
                memo: "Loan borrowed — {$entry->counterparty}",
                sourceType: 'liability_entry',
                sourceId: null,
                createdBy: $user,
            );
            $entry->update(['journal_entry_id' => $je->id]);
        } catch (\Throwable $e) {
            Log::warning('Loan GL posting skipped', ['id' => $entry->id, 'error' => $e->getMessage()]);
        }
    }

    private function postLoanRepay(string $companyId, LiabilityEntry $entry, $user, LiabilityRepayment $repayment): void
    {
        try {
            $company = Company::findOrFail($companyId);
            $bank = $this->mapper->forPayment($company, $repayment->payment_method);
            $loan = $this->loansPayableAccount($company);
            $amount = (string) $repayment->amount;

            $je = $this->posting->post(
                company: $company,
                entryDate: Carbon::parse($repayment->paid_date),
                currencyId: $company->base_currency_id,
                exchangeRate: '1',
                lines: [
                    new JournalLineDraft(accountId: $loan->id, debit: $amount, credit: '0'),
                    new JournalLineDraft(accountId: $bank->id, debit: '0', credit: $amount),
                ],
                memo: "Loan repayment — {$entry->counterparty}",
                sourceType: 'liability_entry',
                sourceId: null,
                createdBy: $user,
            );
            $repayment->update(['journal_entry_id' => $je->id]);
            $entry->update(['repay_journal_entry_id' => $je->id]);
        } catch (\Throwable $e) {
            Log::warning('Loan repayment GL posting skipped', ['id' => $entry->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Take a loan or payable out of the books, with everything it moved.
     *
     * The entry's balance effect goes with its row (and its repayment rows).
     * The ledger keeps history, so what it posted there is reversed rather
     * than removed. If the ledger cannot take the reversal, nothing is
     * deleted: a loan gone from one book and not the other is worse than one
     * that is still there.
     */
    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate(['reason' => 'nullable|string|max:1000']);

        $entry = LiabilityEntry::where('company_id', $companyId)->findOrFail($id);

        try {
            DB::transaction(function () use ($entry, $companyId, $data, $request) {
                $this->reversePostings($entry, $companyId, $request->user());
                $entry->deletionReason = $data['reason'] ?? null;
                $entry->delete();
            });
        } catch (PostingException $e) {
            return response()->json([
                'message' => "Not deleted: the ledger could not reverse it. {$e->getMessage()}",
            ], 422);
        }

        return response()->json(['message' => 'Deleted']);
    }

    /** Reverses, on their own dates, the borrow and every repayment that reached the ledger. */
    private function reversePostings(LiabilityEntry $entry, string $companyId, $user): void
    {
        $ids = $entry->repayments()->pluck('journal_entry_id')
            ->push($entry->repay_journal_entry_id, $entry->journal_entry_id)
            ->filter()->unique();

        JournalEntry::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->where('is_posted', true)
            ->where('is_reversed', false)
            ->get()
            ->each(fn (JournalEntry $je) => $this->posting->reverse(
                $je,
                Carbon::parse($je->entry_date),
                "Deleted: {$entry->counterparty}",
                $user,
            ));
    }
}

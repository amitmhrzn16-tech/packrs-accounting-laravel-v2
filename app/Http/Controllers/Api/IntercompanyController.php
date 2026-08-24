<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Transaction;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class IntercompanyController extends Controller
{
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $transactions = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->with('company', 'category')
            ->paginate(50);

        return response()->json($transactions);
    }

    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $validated = $request->validate([
            'to_company_id' => 'required|string|exists:companies,id',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date_format:Y-m-d',
            'transfer_type' => 'required|in:loan,repayment',
            'payment_method' => 'nullable|string|max:100',
            'reference_no' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:2000',
        ]);

        $to = Company::findOrFail($validated['to_company_id']);
        $from = Company::findOrFail($companyId);
        $isLoan = $validated['transfer_type'] === 'loan';

        if ($isLoan) {
            app(PaymentBalanceService::class)
                ->assertSufficient($companyId, $validated['payment_method'] ?? 'bank', (float) $validated['amount']);
        }

        // Shared link id stored in reference_no — lets either side find the
        // counterpart if we ever need to update or unwind the pair.
        $linkId = (string) Str::uuid();
        $linkRef = ($validated['reference_no'] ?? '') !== ''
            ? trim($validated['reference_no']).' [ic:'.substr($linkId, 0, 8).']'
            : 'IC-'.substr($linkId, 0, 8);

        $payload = [
            'amount' => $validated['amount'],
            'date' => $validated['date'],
            'payment_method' => $validated['payment_method'] ?? 'bank',
            'reference_no' => $linkRef,
            'source' => 'intercompany',
            'status' => 'pending',
            'created_by_id' => $request->user()->id,
        ];

        $txn = DB::transaction(function () use ($payload, $companyId, $to, $from, $isLoan, $validated) {
            // Side A — the company that initiated the entry.
            $a = Transaction::create($payload + [
                'company_id' => $companyId,
                'type' => $isLoan ? 'expense' : 'income',
                'particulars' => sprintf(
                    '%s %s%s',
                    $isLoan ? 'Loan to' : 'Repayment from',
                    $to->name,
                    ! empty($validated['description']) ? ': '.$validated['description'] : '',
                ),
            ]);

            // Side B — mirror in the counterparty's books with opposite
            // direction so the loan / repayment is visible on both sides.
            Transaction::create($payload + [
                'company_id' => $to->id,
                'type' => $isLoan ? 'income' : 'expense',
                'particulars' => sprintf(
                    '%s %s%s',
                    $isLoan ? 'Loan from' : 'Repayment to',
                    $from->name,
                    ! empty($validated['description']) ? ': '.$validated['description'] : '',
                ),
            ]);

            return $a;
        });

        $txn->load('company', 'category');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_INTERCOMPANY, 'Intercompany '.$validated['transfer_type'], [
            'From' => optional($txn->company)->name ?? $companyId,
            'To' => $to->name,
            'Amount' => number_format((float) $txn->amount, 2),
            'Date' => $txn->date,
            'Payment method' => $txn->payment_method,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($txn, 201);
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $txn = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->findOrFail($id);

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'date' => 'sometimes|date_format:Y-m-d',
            'payment_method' => 'sometimes|nullable|string|max:100',
            'reference_no' => 'sometimes|nullable|string|max:100',
            'particulars' => 'sometimes|nullable|string|max:2000',
            'status' => 'sometimes|in:pending,approved,rejected',
        ]);

        DB::transaction(function () use ($txn, $validated) {
            $txn->update($validated);

            // Propagate to the mirror in the counterparty's books so both
            // sides stay in sync. Particulars are perspective-specific
            // ("Loan to" vs "Loan from") so we don't overwrite the
            // mirror's. Reference_no carries the IC link tag — leave it
            // untouched too so the pair stays joined.
            if ($txn->reference_no) {
                $mirror = Transaction::where('source', 'intercompany')
                    ->where('reference_no', $txn->reference_no)
                    ->where('id', '!=', $txn->id)
                    ->first();

                if ($mirror) {
                    $mirrorPayload = $validated;
                    unset($mirrorPayload['particulars'], $mirrorPayload['reference_no']);
                    if (! empty($mirrorPayload)) {
                        $mirror->update($mirrorPayload);
                    }
                }
            }
        });

        $txn->load('company', 'category');

        return response()->json($txn);
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $txn = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->findOrFail($id);

        DB::transaction(function () use ($txn) {
            // Drop the mirror in the counterparty's books too — both rows
            // share the same reference_no (the IC link tag).
            if ($txn->reference_no) {
                Transaction::where('source', 'intercompany')
                    ->where('reference_no', $txn->reference_no)
                    ->where('id', '!=', $txn->id)
                    ->delete();
            }
            $txn->delete();
        });

        return response()->json(['message' => 'Deleted']);
    }
}

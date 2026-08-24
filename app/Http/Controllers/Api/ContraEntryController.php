<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ContraEntry;
use App\Models\PaymentMethod;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContraEntryController extends Controller
{
    private function allowedMethodKeys(string $companyId): array
    {
        $fromPm = PaymentMethod::where('company_id', $companyId)
            ->where('is_active', true)
            ->pluck('key')
            ->all();
        $defaults = ['cash', 'bank', 'esewa', 'fonepay', 'cheque'];

        return array_values(array_unique(array_merge($defaults, $fromPm)));
    }

    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $methods = $this->allowedMethodKeys($companyId);

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'from_method' => ['nullable', 'string', Rule::in($methods)],
            'to_method' => ['nullable', 'string', Rule::in($methods)],
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = ContraEntry::where('company_id', $companyId)
            ->with('fromAccount', 'toAccount');

        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }
        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }
        if (! empty($validated['from_method'])) {
            $query->where('from_method', $validated['from_method']);
        }
        if (! empty($validated['to_method'])) {
            $query->where('to_method', $validated['to_method']);
        }

        $perPage = $validated['per_page'] ?? 20;

        return response()->json($query->orderBy('date', 'desc')->paginate($perPage));
    }

    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $methods = $this->allowedMethodKeys($companyId);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'reference' => 'required|string|max:100',
            'from_method' => ['required', 'string', Rule::in($methods)],
            'to_method' => ['required', 'string', Rule::in($methods)],
            'from_account_id' => 'nullable|string|exists:bank_accounts,id',
            'to_account_id' => 'nullable|string|exists:bank_accounts,id',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ]);

        $this->assertBankAccountProvided($validated, 'from');
        $this->assertBankAccountProvided($validated, 'to');
        $this->assertDistinctEndpoints($validated);

        if ($validated['from_method'] !== 'bank') {
            $validated['from_account_id'] = null;
        }
        if ($validated['to_method'] !== 'bank') {
            $validated['to_account_id'] = null;
        }

        app(PaymentBalanceService::class)
            ->assertSufficient($companyId, $validated['from_method'], (float) $validated['amount']);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        $entry = ContraEntry::create($validated)->load('fromAccount', 'toAccount');

        app(SlackNotifier::class)->notifyForCompanyId($companyId, SlackNotifier::MODULE_CONTRA, 'Contra entry created', [
            'From' => $entry->from_method.($entry->fromAccount ? ' ('.($entry->fromAccount->bank_name ?? $entry->fromAccount->account_name).')' : ''),
            'To' => $entry->to_method.($entry->toAccount ? ' ('.($entry->toAccount->bank_name ?? $entry->toAccount->account_name).')' : ''),
            'Amount' => number_format((float) $entry->amount, 2),
            'Date' => $entry->date,
            'Created by' => $request->user()->name ?? $request->user()->email,
        ]);

        return response()->json($entry, 201);
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = ContraEntry::where('company_id', $companyId)->findOrFail($id);
        $methods = $this->allowedMethodKeys($companyId);

        $validated = $request->validate([
            'date' => 'sometimes|date_format:Y-m-d',
            'reference' => 'sometimes|required|string|max:100',
            'from_method' => ['sometimes', 'string', Rule::in($methods)],
            'to_method' => ['sometimes', 'string', Rule::in($methods)],
            'from_account_id' => 'nullable|string|exists:bank_accounts,id',
            'to_account_id' => 'nullable|string|exists:bank_accounts,id',
            'amount' => 'sometimes|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ]);

        $merged = array_merge($entry->only(['from_method', 'to_method', 'from_account_id', 'to_account_id']), $validated);
        $this->assertBankAccountProvided($merged, 'from');
        $this->assertBankAccountProvided($merged, 'to');
        $this->assertDistinctEndpoints($merged);

        if (($merged['from_method'] ?? null) !== 'bank') {
            $validated['from_account_id'] = null;
        }
        if (($merged['to_method'] ?? null) !== 'bank') {
            $validated['to_account_id'] = null;
        }

        $entry->update($validated);
        $entry->load('fromAccount', 'toAccount');

        return response()->json($entry);
    }

    private function assertBankAccountProvided(array $data, string $side): void
    {
        if (($data["{$side}_method"] ?? null) === 'bank' && empty($data["{$side}_account_id"])) {
            throw ValidationException::withMessages([
                "{$side}_account_id" => ["Select a specific bank account for the {$side} side."],
            ]);
        }
    }

    private function assertDistinctEndpoints(array $data): void
    {
        $fromKey = $data['from_method'].':'.($data['from_account_id'] ?? '');
        $toKey = $data['to_method'].':'.($data['to_account_id'] ?? '');
        if ($fromKey === $toKey) {
            throw ValidationException::withMessages([
                'to_method' => ['From and To must be different payment methods or accounts.'],
            ]);
        }
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $entry = ContraEntry::where('company_id', $companyId)->findOrFail($id);
        $entry->deletionReason = $request->input('reason');
        $entry->delete();

        return response()->json(['message' => 'Deleted']);
    }
}

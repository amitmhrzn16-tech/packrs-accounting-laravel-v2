<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Services\PaymentBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentMethodController extends Controller
{
    /**
     * Default starter set seeded the first time a company asks for its
     * payment methods. Lets existing data flows that referenced "cash" /
     * "bank" / etc. by string key keep working after the hardcoded UI
     * dropdowns were removed.
     */
    private const DEFAULT_METHODS = [
        ['key' => 'cash',    'label' => 'Cash'],
        ['key' => 'bank',    'label' => 'Bank'],
        ['key' => 'esewa',   'label' => 'Esewa'],
        ['key' => 'fonepay', 'label' => 'Fonepay QR'],
        ['key' => 'cheque',  'label' => 'Cheque'],
    ];

    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()?->hasCompanyAccess($companyId) && $request->user()?->role !== 'super_admin') {
            abort(403);
        }

        $methods = PaymentMethod::where('company_id', $companyId)
            ->with('bankAccount:id,account_name,bank_name,account_number')
            ->orderBy('label')
            ->get();

        if ($methods->isEmpty()) {
            $this->seedDefaultsFor($companyId);
            $methods = PaymentMethod::where('company_id', $companyId)
                ->with('bankAccount:id,account_name,bank_name,account_number')
                ->orderBy('label')
                ->get();
        }

        return response()->json(['data' => $methods]);
    }

    /**
     * Returns each active payment method paired with its current available
     * balance — what the Contra Entries page uses to show "you can transfer
     * up to X from this method".
     *
     * With `?bank=1` each one tied to a bank account also says what the bank
     * itself last reported, for whoever may see the bank's lines.
     */
    public function balances(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()?->hasCompanyAccess($companyId) && $request->user()?->role !== 'super_admin') {
            abort(403);
        }

        $methods = PaymentMethod::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('label')
            ->get();

        if ($methods->isEmpty()) {
            $this->seedDefaultsFor($companyId);
            $methods = PaymentMethod::where('company_id', $companyId)
                ->where('is_active', true)
                ->orderBy('label')
                ->get();
        }

        $service = app(PaymentBalanceService::class);
        $withBank = $request->boolean('bank') && $request->user()->hasFeatureAccess($companyId, 'bank_recon', 'view');
        $rows = $methods->map(function ($m) use ($service, $companyId, $withBank) {
            $b = $service->breakdownFor($companyId, $m->key) ?? [
                'approved_balance' => 0.0,
                'pending_out' => 0.0,
                'available' => 0.0,
            ];

            return [
                'key' => $m->key,
                'label' => $m->label,
                'opening_balance' => (float) $m->opening_balance,
                'balance' => (float) $b['available'],
                'approved_balance' => (float) $b['approved_balance'],
                'pending_out' => (float) $b['pending_out'],
            ] + ($withBank ? ['bank' => $this->bankSays($companyId, $m->bank_account_id)] : []);
        });

        return response()->json([
            'data' => $rows,
            'company_kind' => Company::whereKey($companyId)->value('profile') ?: 'blank',
        ]);
    }

    /**
     * The balance on the newest statement line that carries one. Some banks'
     * alerts do not, and those lines are stored with a balance of nought.
     *
     * @return array{balance: float, date: string}|null
     */
    private function bankSays(string $companyId, ?string $bankAccountId): ?array
    {
        $line = $bankAccountId === null ? null : BankTransaction::where('company_id', $companyId)
            ->where('bank_account_id', $bankAccountId)
            ->where('balance', '!=', 0)
            ->orderByDesc('date')->orderByDesc('created_at')->orderByDesc('id')
            ->first(['date', 'balance']);

        return $line ? ['balance' => (float) $line->balance, 'date' => $line->date->toDateString()] : null;
    }

    private function seedDefaultsFor(string $companyId): void
    {
        foreach (self::DEFAULT_METHODS as $row) {
            PaymentMethod::firstOrCreate(
                ['company_id' => $companyId, 'key' => $row['key']],
                ['label' => $row['label'], 'opening_balance' => 0, 'is_active' => true],
            );
        }
    }

    public function store(Request $request, string $companyId): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric'],
            'is_active' => ['nullable', 'boolean'],
            // Optionally link this channel to a real bank account (same company).
            'bank_account_id' => ['nullable', 'string', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
        ]);

        // Prevent creating a second payment method with the same label —
        // settings used to slug-suffix a duplicate (`fonepay_qr` next to
        // the seeded `fonepay`), which split data across two channels and
        // duplicated rows on the Daily Cash page and balance cards.
        $existing = PaymentMethod::where('company_id', $companyId)
            ->whereRaw('LOWER(label) = ?', [strtolower(trim($data['label']))])
            ->first();
        if ($existing) {
            return response()->json([
                'message' => "A payment method labeled \"{$existing->label}\" already exists.",
                'errors' => ['label' => ['Payment method label must be unique.']],
            ], 422);
        }

        $key = Str::slug($data['label'], '_');
        $suffix = 1;
        $baseKey = $key;
        while (PaymentMethod::where('company_id', $companyId)->where('key', $key)->exists()) {
            $key = $baseKey.'_'.(++$suffix);
        }

        $method = PaymentMethod::create([
            'company_id' => $companyId,
            'key' => $key,
            'label' => $data['label'],
            'bank_account_id' => $data['bank_account_id'] ?? null,
            'opening_balance' => $data['opening_balance'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json($method->load('bankAccount:id,account_name,bank_name,account_number'), 201);
    }

    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $method = PaymentMethod::where('company_id', $companyId)->findOrFail($id);

        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:100'],
            'opening_balance' => ['sometimes', 'nullable', 'numeric'],
            'is_active' => ['sometimes', 'boolean'],
            'bank_account_id' => ['sometimes', 'nullable', 'string', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
        ]);

        if (array_key_exists('label', $data)) {
            $clash = PaymentMethod::where('company_id', $companyId)
                ->whereKeyNot($method->id)
                ->whereRaw('LOWER(label) = ?', [strtolower(trim($data['label']))])
                ->first();
            if ($clash) {
                return response()->json([
                    'message' => "A payment method labeled \"{$clash->label}\" already exists.",
                    'errors' => ['label' => ['Payment method label must be unique.']],
                ], 422);
            }
        }

        $method->update($data);

        return response()->json($method->load('bankAccount:id,account_name,bank_name,account_number'));
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        $this->ensureAdmin($request, $companyId);

        $method = PaymentMethod::where('company_id', $companyId)->findOrFail($id);
        $method->delete();

        return response()->json(['message' => 'Deleted']);
    }

    /**
     * Admin of *this* company, not of the install.
     *
     * The global `users.role` says what somebody is outside any company. A
     * vendor's portal login is deliberately `viewer` there — outside their own
     * portal a vendor is nobody — and `company_admin` on the CompanyUser row
     * for their portal, where they run the whole business.
     *
     * Reading the global role locked them out of their own payment methods:
     * the one screen that decides which buckets their money lands in, on the
     * company they are the admin of. The company role is the one that answers
     * "may this person administer this company".
     */
    private function ensureAdmin(Request $request, string $companyId): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->role === 'super_admin') {
            return;
        }

        if ($user->companyRole($companyId) !== 'company_admin') {
            abort(403, 'Only admins can manage payment methods.');
        }
    }
}

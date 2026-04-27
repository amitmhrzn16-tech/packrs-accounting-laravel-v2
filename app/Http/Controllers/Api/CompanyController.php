<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Companies\CreateCompanyRequest;
use App\Http\Requests\Companies\UpdateCompanySettingsRequest;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Transaction;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\OpeningBalanceService;
use App\Services\SlackNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanyController extends Controller
{
    public function __construct(
        private readonly CompanyProvisioningService $provisioner,
        private readonly OpeningBalanceService $openingBalances,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companies = $request->user()
            ->companies()
            ->with('creator:id,name,email', 'baseCurrency:id,code,symbol')
            ->paginate(15);

        return response()->json($companies);
    }

    public function store(CreateCompanyRequest $request): JsonResponse
    {
        $data = $request->validated();

        $company = DB::transaction(function () use ($request, $data) {
            $company = Company::create([
                'name' => $data['name'],
                'legal_name' => $data['legal_name'] ?? null,
                'pan' => $data['pan'] ?? null,
                'vat_number' => $data['vat_number'] ?? null,
                'is_vat_registered' => $data['is_vat_registered'] ?? false,
                'base_currency_id' => $data['base_currency_id'],
                'currency' => optional(\App\Models\Currency::find($data['base_currency_id']))->code ?? 'NPR',
                'fiscal_year_start_month' => $data['fiscal_year_start_month'] ?? 4,
                'date_preference' => $data['date_preference'] ?? 'both',
                'locale' => $data['locale'] ?? 'en',
                'rounding_policy' => $data['rounding_policy'] ?? 'round_half_up',
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'logo_url' => $data['logo_url'] ?? null,
                'created_by_id' => $request->user()->id,
            ]);

            CompanyUser::create([
                'user_id' => $request->user()->id,
                'company_id' => $company->id,
                'role' => 'company_admin',
            ]);

            // Seed system roles so a fresh company has Company Admin / Accountant
            // / HR Manager / Viewer available as assignment options. Idempotent.
            $now = now();
            foreach (
                [
                    ['key' => 'company_admin', 'label' => 'Company Admin'],
                    ['key' => 'accountant', 'label' => 'Accountant'],
                    ['key' => 'hr_manager', 'label' => 'HR Manager'],
                    ['key' => 'viewer', 'label' => 'Viewer'],
                ] as $r
            ) {
                DB::table('company_roles')->updateOrInsert(
                    ['company_id' => $company->id, 'key' => $r['key']],
                    ['label' => $r['label'], 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
                );
            }

            // Provisioning needs the company bound so role scopes & global
            // scopes resolve correctly.
            app()->instance('currentCompany', $company);
            setPermissionsTeamId($company->id);

            $this->provisioner->provision(
                $company,
                $data['template'],
                $data['modules'] ?? CompanyProvisioningService::DEFAULT_ENABLED_MODULES,
                $request->user(),
            );

            $request->user()->assignRole('Owner');

            if (! empty($data['opening_balances'])) {
                $asOf = isset($data['opening_balance_date'])
                    ? CarbonImmutable::parse($data['opening_balance_date'])
                    : CarbonImmutable::now()->startOfDay();

                $codeMap = \App\Models\Account::withoutGlobalScope('company')
                    ->where('company_id', $company->id)
                    ->pluck('id', 'code');

                $entries = [];
                foreach ($data['opening_balances'] as $ob) {
                    $id = $codeMap[$ob['account_code']] ?? null;
                    if (! $id) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'opening_balances' => ["Account code '{$ob['account_code']}' not found in provisioned CoA."],
                        ]);
                    }
                    $entries[] = ['account_id' => (int) $id, 'amount' => (string) $ob['amount']];
                }

                $this->openingBalances->postOpeningBalances(
                    $company,
                    $asOf,
                    $entries,
                    $request->user(),
                );
            }

            return $company;
        });

        $company->load('creator:id,name,email', 'baseCurrency:id,code,symbol', 'modules');

        return response()->json($company, 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($id) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::with('creator:id,name,email', 'baseCurrency:id,code,symbol', 'modules')
            ->findOrFail($id);

        $company->makeHidden(['created_at', 'updated_at']);

        return response()->json($company);
    }

    public function stats(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($id) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($id);

        $totalIncome = (float) Transaction::where('company_id', $id)
            ->where('type', 'income')->sum('amount');
        $totalExpense = (float) Transaction::where('company_id', $id)
            ->where('type', 'expense')->sum('amount');
        $txnCount = Transaction::where('company_id', $id)->count();

        $byMethod = Transaction::where('company_id', $id)
            ->selectRaw("COALESCE(NULLIF(payment_method, ''), 'unspecified') as method, type, SUM(amount) as total, COUNT(*) as cnt")
            ->groupBy('method', 'type')
            ->get();

        $incomeByMethod = [];
        $expenseByMethod = [];
        $countByMethod = [];
        foreach ($byMethod as $r) {
            $countByMethod[$r->method] = ($countByMethod[$r->method] ?? 0) + (int) $r->cnt;
            if ($r->type === 'income') {
                $incomeByMethod[$r->method] = (float) $r->total;
            } elseif ($r->type === 'expense') {
                $expenseByMethod[$r->method] = (float) $r->total;
            }
        }
        $methods = array_unique(array_merge(array_keys($incomeByMethod), array_keys($expenseByMethod)));
        $netByMethod = [];
        foreach ($methods as $m) {
            $netByMethod[$m] = ($incomeByMethod[$m] ?? 0) - ($expenseByMethod[$m] ?? 0);
        }

        $openingByMethod = \App\Models\PaymentMethod::where('company_id', $id)
            ->where('is_active', true)
            ->pluck('opening_balance', 'key')
            ->map(fn ($v) => (float) $v)
            ->filter(fn ($v) => $v != 0)
            ->toArray();
        $openingTotal = array_sum($openingByMethod);

        return response()->json([
            'id' => $company->id,
            'name' => $company->name,
            'currency' => $company->currency,
            'opening_balance' => $openingTotal,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_balance' => $openingTotal + $totalIncome - $totalExpense,
            'transaction_count' => $txnCount,
            'income_by_method' => $incomeByMethod,
            'expense_by_method' => $expenseByMethod,
            'net_by_method' => $netByMethod,
            'opening_balance_by_method' => $openingByMethod,
            'transaction_count_by_method' => $countByMethod,
        ]);
    }

    public function chartData(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($id) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($id);

        // Last 6 months of income vs expense.
        $driver = DB::connection()->getDriverName();
        $monthExpr = $driver === 'pgsql'
            ? "to_char(date, 'YYYY-MM')"
            : "DATE_FORMAT(date, '%Y-%m')";

        $rows = Transaction::where('company_id', $id)
            ->whereDate('date', '>=', now()->subMonths(6)->startOfMonth())
            ->selectRaw("$monthExpr as month, type, SUM(amount) as total")
            ->groupBy('month', 'type')
            ->orderBy('month')
            ->get();

        $months = [];
        foreach ($rows as $r) {
            $months[$r->month] ??= ['month' => $r->month, 'income' => 0, 'expense' => 0];
            $months[$r->month][$r->type] = (float) $r->total;
        }

        return response()->json(array_values($months));
    }

    public function update(UpdateCompanySettingsRequest $request, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($id) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($id);
        $company->fill($request->validated())->save();
        $company->load('baseCurrency:id,code,symbol', 'modules');

        return response()->json($company);
    }

    public function testSlack(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasCompanyAccess($id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($id);
        if (! trim((string) $company->slack_webhook_url)) {
            return response()->json(['message' => 'No Slack webhook URL configured for this company.'], 422);
        }

        // Bypass module toggle for the test — the user is explicitly asking to ping.
        $company->slack_modules = array_merge(
            (array) ($company->slack_modules ?? []),
            [SlackNotifier::MODULE_TRANSACTIONS => true],
        );

        app(SlackNotifier::class)->notifyCompany(
            $company,
            SlackNotifier::MODULE_TRANSACTIONS,
            'Slack integration test',
            [
                'Company' => $company->name,
                'Triggered by' => $request->user()->name ?? $request->user()->email,
                'When' => now()->toDateTimeString(),
            ],
            '#22c55e',
        );

        return response()->json(['message' => 'Test message sent.']);
    }
}

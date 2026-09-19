<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Companies\CreateCompanyRequest;
use App\Http\Requests\Companies\UpdateCompanySettingsRequest;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\OpeningBalanceService;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            ->with('creator:id,name,email', 'baseCurrency:id,code,symbol', 'modules')
            ->paginate(15);

        // Which modules each company has on, so callers that fan out across
        // companies can skip endpoints that would 404 on a disabled module
        // instead of firing them and swallowing the error.
        $companies->getCollection()->transform(function (Company $company) use ($request) {
            $company->setAttribute('enabled_modules', $company->enabledModuleKeys());
            $company->unsetRelation('modules');
            $this->hideSecretsFromNonAdmins($company, $request);

            return $company;
        });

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
                'currency' => optional(Currency::find($data['base_currency_id']))->code ?? 'NPR',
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
                $data['modules'] ?? CompanyProvisioningService::defaultModulesForTemplate($data['template']),
                $request->user(),
            );

            $request->user()->assignRole('Owner');

            if (! empty($data['opening_balances'])) {
                $asOf = isset($data['opening_balance_date'])
                    ? CarbonImmutable::parse($data['opening_balance_date'])
                    : CarbonImmutable::now()->startOfDay();

                $codeMap = Account::withoutGlobalScope('company')
                    ->where('company_id', $company->id)
                    ->pluck('id', 'code');

                $entries = [];
                foreach ($data['opening_balances'] as $ob) {
                    $id = $codeMap[$ob['account_code']] ?? null;
                    if (! $id) {
                        throw ValidationException::withMessages([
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
        $this->hideSecretsFromNonAdmins($company, $request);

        // The client needs to know which side of the trade this company is on:
        // a vendor portal offers no "new cashout" (it receives them) and no
        // logistics reports (it runs no fleet).
        $company->setAttribute('is_vendor_portal', $company->isVendorPortal());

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

        $openingByMethod = PaymentMethod::where('company_id', $id)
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

    /**
     * 7-day cash flow forecast — current available across all method
     * buckets, projected inflow from rider collections (last-7-day
     * actuals as a proxy for the next 7 days), pending COD cashout
     * obligations, and pending salary obligations. Net = current +
     * inflow - outflow.
     *
     * Conservative on the inflow side (use last 7 days, don't
     * extrapolate from a noisier longer window) and pessimistic on
     * the outflow side (count all pending cashouts/salaries even if
     * the actual disbursement date is further out, since that
     * obligation is real).
     */
    public function cashFlowForecast(Request $request, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($id) && ! $request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($id);

        $today = now()->startOfDay();
        $weekAgo = $today->copy()->subDays(7)->toDateString();

        $service = app(PaymentBalanceService::class);
        $methods = PaymentMethod::where('company_id', $id)
            ->where('is_active', true)
            ->get(['key']);

        $currentAvailable = 0.0;
        foreach ($methods as $m) {
            $b = $service->breakdownFor($id, $m->key);
            if ($b !== null) {
                $currentAvailable += (float) $b['available'];
            }
        }

        $expectedInflow = (float) DB::table('daily_cash_payments')
            ->where('company_id', $id)
            ->where('category', 'rider_collection')
            ->where('status', 'approved')
            ->whereDate('date', '>=', $weekAgo)
            ->sum('amount');

        $pendingCashouts = (float) DB::table('cod_cashouts')
            ->where('company_id', $id)
            ->where('status', 'pending')
            ->sum('cashout_amount');

        $pendingSalaries = (float) DB::table('salary_payments')
            ->where('company_id', $id)
            ->where('status', 'pending')
            ->sum('net_amount');

        $expectedOutflow = $pendingCashouts + $pendingSalaries;
        $projected = $currentAvailable + $expectedInflow - $expectedOutflow;

        return response()->json([
            'as_of' => $today->toDateString(),
            'horizon_days' => 7,
            'current_available' => round($currentAvailable, 2),
            'expected_inflow' => round($expectedInflow, 2),
            'expected_outflow' => round($expectedOutflow, 2),
            'projected_balance' => round($projected, 2),
            'components' => [
                'rider_collections_last_7d' => round($expectedInflow, 2),
                'pending_cashouts' => round($pendingCashouts, 2),
                'pending_salaries' => round($pendingSalaries, 2),
            ],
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
        // Firing the webhook is an integration action, not a read: it makes the
        // server call a URL and posts into the company's channel. Same bar as
        // changing the webhook.
        if (! $request->user()->isSuperAdmin() && $request->user()->companyRole($id) !== 'company_admin') {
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

    /**
     * A Slack webhook URL is a credential: anyone holding it can post into the
     * company's channel as us, and it is exactly what an attacker would want to
     * read before repointing it. Only the people who may change it need to see
     * it, so everyone else gets the row without it.
     */
    private function hideSecretsFromNonAdmins(Company $company, Request $request): void
    {
        $user = $request->user();

        if ($user->isSuperAdmin() || $this->companyRoleFor($user, $company) === 'company_admin') {
            return;
        }

        $company->makeHidden(['slack_webhook_url']);
    }

    /**
     * The caller's role in this company, from the pivot the listing already
     * loaded where there is one.
     *
     * `$user->companies()` carries `pivot.role`, so asking the user model
     * again would be a query per row on a page of fifteen — the listing is the
     * first thing the dashboard loads.
     */
    private function companyRoleFor(User $user, Company $company): ?string
    {
        $pivot = $company->getRelationValue('pivot');

        if ($pivot !== null && $pivot->getAttribute('user_id') === $user->id) {
            return $pivot->getAttribute('role');
        }

        return $user->companyRole($company->id);
    }
}

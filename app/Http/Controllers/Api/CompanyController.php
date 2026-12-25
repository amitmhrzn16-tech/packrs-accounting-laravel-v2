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
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\OpeningBalanceService;
use App\Services\PaymentBalanceService;
use App\Services\SlackNotifier;
use App\Support\NepaliFiscalYear;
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
        $companies->getCollection()->transform(function (Company $company) {
            $company->setAttribute('enabled_modules', $company->enabledModuleKeys());
            $company->unsetRelation('modules');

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

        $validated = $request->validate(['fiscal_year' => NepaliFiscalYear::rule()]);

        $company = Company::findOrFail($id);

        // One fiscal year, always. Reading the whole history added every year
        // the company has traded into one "total income".
        $year = NepaliFiscalYear::forCompany($company, $validated['fiscal_year'] ?? null);
        $from = $year->start->toDateString();
        $to = $year->end->toDateString();

        $inYear = fn () => Transaction::where('company_id', $id)
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to);

        $totalIncome = (float) $inYear()->where('type', 'income')->sum('amount');
        $totalExpense = (float) $inYear()->where('type', 'expense')->sum('amount');
        $txnCount = $inYear()->count();

        $byMethod = $inYear()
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
        // What the year opened with: the balances entered when the books began,
        // and the income less expense of every year since. One total for those
        // years, so a year's net balance is the next year's opening balance.
        $firstEntry = Transaction::where('company_id', $id)->min('date');
        $booksBegan = $firstEntry === null || substr((string) $firstEntry, 0, 10) <= $to;

        $before = Transaction::where('company_id', $id)
            ->whereDateBefore('date', $from)
            ->whereIn('type', ['income', 'expense'])
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');
        $carriedOver = round((float) ($before['income'] ?? 0) - (float) ($before['expense'] ?? 0), 2);

        // A year that ended before the first entry had no books to open.
        if (! $booksBegan) {
            $openingByMethod = [];
        }
        $openingTotal = array_sum($openingByMethod) + $carriedOver;

        return response()->json([
            'period' => $year->toArray(),
            'id' => $company->id,
            'name' => $company->name,
            'currency' => $company->currency,
            'opening_balance' => $openingTotal,
            'carried_over' => $carriedOver,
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
            ->whereDateFrom('date', $weekAgo)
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

        $validated = $request->validate(['fiscal_year' => NepaliFiscalYear::rule()]);

        $year = NepaliFiscalYear::forCompany(Company::findOrFail($id), $validated['fiscal_year'] ?? null);

        // Income vs expense for each month of one fiscal year. The year opens in
        // the middle of July, so July appears at both ends of a finished one.
        $monthExpr = match (DB::connection()->getDriverName()) {
            'pgsql' => "to_char(date, 'YYYY-MM')",
            'sqlite' => "strftime('%Y-%m', date)",
            default => "DATE_FORMAT(date, '%Y-%m')",
        };

        $rows = Transaction::where('company_id', $id)
            ->whereIn('type', ['income', 'expense'])
            ->whereDateFrom('date', $year->start->toDateString())
            ->whereDateUpTo('date', $year->end->toDateString())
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

        // The Slack switches let Slack read the books, and act on vouchers.
        // That is a decision for the company's admin, not for every user who
        // can open Settings.
        $user = $request->user();
        if (($request->has('slack_commands_enabled') || $request->has('slack_actions_enabled'))
            && ! $user->isSuperAdmin() && $user->companyRole($id) !== 'company_admin') {
            $company = Company::findOrFail($id);
            $changing = collect(['slack_commands_enabled', 'slack_actions_enabled'])
                ->filter(fn ($k) => $request->has($k) && (bool) $request->boolean($k) !== (bool) $company->{$k});
            if ($changing->isNotEmpty()) {
                return response()->json(['message' => 'Only a company admin can switch Slack commands or actions on or off.'], 403);
            }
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

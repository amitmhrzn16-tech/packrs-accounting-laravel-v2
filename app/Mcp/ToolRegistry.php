<?php

namespace App\Mcp;

use App\Http\Controllers\Api\AdvancePaymentController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\DmsVendorController;
use App\Http\Controllers\Api\HrReportController;
use App\Http\Middleware\EnsureFeatureAccess;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DmsCodReportVendor;
use App\Models\ExpenseVoucher;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\ProfitLossReport;
use App\Services\Accounting\TrialBalanceService;
use App\Services\Accounting\VatReturnService;
use App\Services\Hr\OfficeAttendanceRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Every tool this connector offers, read-only.
 *
 * Read-only on purpose, and not as a staging post on the way to writes. The
 * things this app does that are worth automating — approving a voucher, paying
 * a salary run, posting a journal — are the things that move money, and a
 * mistaken one is a payment somebody has to chase back. Reading is where the
 * value is anyway: the questions people actually ask it ("what is owed to
 * vendors", "what did we spend on petrol last month") are all reads.
 *
 * Reports come from the same services the HTTP controllers call, not from
 * reimplemented arithmetic. Anything with money in it has exactly one
 * implementation, and this is not a second one.
 *
 * Every tool takes an explicit date range. The company's lists run to tens of
 * thousands of rows and a client's results are capped at about 150,000
 * characters, so a tool with no range would quietly answer a different
 * question than the one asked — and this app's reports are indexed on sargable
 * date bounds, which an open-ended scan would not use.
 */
class ToolRegistry
{
    /**
     * Rows a list tool returns from its own query before it says it stopped,
     * and the step `offset` pages by.
     *
     * Not the same number as the one below, which is the mistake that made
     * main red: these were briefly collapsed into one, and a page size of 200
     * became a per_page of 200 at controllers that refuse anything over 100.
     * Two limits, two reasons, two constants.
     */
    public const ROW_CAP = 200;

    /**
     * What a reused screen will accept as `per_page`.
     *
     * Every controller these tools call validates it as `between:1,100`.
     * Asking for more does not return more — it fails the request, so the tool
     * answers a validation error and nothing else. A cap that is not the
     * app's cap is not a cap.
     */
    public const SCREEN_PAGE_CAP = 100;

    /**
     * The company-level module switch, asked by the middleware that owns the
     * rule rather than reimplemented here. A second copy would drift from it
     * the first time a module was added, in the direction of showing too much.
     */
    public static function moduleEnabledForCompany(string $moduleKey): bool
    {
        return EnsureFeatureAccess::moduleEnabledForCompany($moduleKey);
    }

    /**
     * The tools this person may call, in this company.
     *
     * @return McpTool[]
     */
    public function forUser(User $user, string $companyId): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (McpTool $tool) => $tool->allows($user, $companyId),
        ));
    }

    public function find(string $name): ?McpTool
    {
        foreach ($this->all() as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }

    /** @return McpTool[] */
    public function all(): array
    {
        return [
            ...$this->financialReports(),
            $this->balanceSheet(),
            $this->vatReturn(),
            $this->profitAndLoss(),
            $this->codCashouts(),
            $this->codReport(),
            $this->expenseVouchers(),
            $this->pendingExpenseVouchers(),
            $this->staffDirectory(),
            ...$this->operationalReads(),
        ];
    }

    /**
     * A tool that answers with whatever the screen answers.
     *
     * These controllers take (Request, $companyId) and already hold the
     * arithmetic — AttendancePay's paid days, the COD position's running
     * balance. Reimplementing any of it here would be a second copy of money
     * maths, and the two would part company the first time one was corrected.
     * So the controller is called, and the tool is a schema and a gate.
     *
     * The user resolver is carried over so the controller's own checks see the
     * same person the gate did. Its validation applies too, which is why these
     * tools take the arguments the screens take.
     */
    private function fromController(string $controller, string $method, array $query, array $args = []): mixed
    {
        $request = Request::create('/', 'GET', array_filter(
            $query,
            fn ($v) => $v !== null && $v !== '',
        ));
        $request->setUserResolver(fn () => request()->user());

        $response = app($controller)->{$method}($request, $this->company()->id, ...$args);

        return $this->withoutPrivateDetails(
            $response instanceof JsonResponse ? $response->getData(true) : $response,
        );
    }

    // ── Shared pieces ───────────────────────────────────────────────────────

    /**
     * The date range every tool takes.
     *
     * Spelled out in the description because Claude cannot see this company's
     * calendar: the books are in NPR, the fiscal year starts in Shrawan
     * (month 4 Gregorian here), and "this year" means something different in
     * Kathmandu than it does to a model reading a Gregorian clock. Saying so in
     * the schema is cheaper than correcting a wrong total afterwards.
     */
    private function dateRangeSchema(string $what): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'from' => [
                    'type' => 'string',
                    'description' => "Start of the period (YYYY-MM-DD, inclusive). {$what}",
                ],
                'to' => [
                    'type' => 'string',
                    'description' => 'End of the period (YYYY-MM-DD, inclusive).',
                ],
            ],
            'required' => ['from', 'to'],
            'additionalProperties' => false,
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(array $args): array
    {
        $from = self::day($args['from'] ?? null, 'from');
        $to = self::day($args['to'] ?? null, 'to');

        if ($to->lessThan($from)) {
            throw new \InvalidArgumentException('"to" is before "from".');
        }

        return [$from, $to];
    }

    /**
     * One calendar day, and only if that is genuinely what was given.
     *
     * `CarbonImmutable::parse()` is not a validator. It reads "last Tuesday",
     * "now" and "+1 week" quite happily, so a tool that said "must be
     * YYYY-MM-DD" and parsed loosely was making a promise it did not keep —
     * and would have answered about a date nobody asked for rather than
     * saying it could not.
     *
     * The round-trip check is the part that matters: createFromFormat rolls
     * 2026-13-45 forward into a real date instead of refusing it, so the only
     * way to know the input was a date is to format it back and compare.
     */
    private static function day(mixed $value, string $field): CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            throw new \InvalidArgumentException("\"{$field}\" is required, as YYYY-MM-DD.");
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            throw new \InvalidArgumentException("\"{$field}\" must be a date as YYYY-MM-DD.");
        }

        if (! $parsed || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException("\"{$field}\" must be a date as YYYY-MM-DD.");
        }

        return $parsed;
    }

    private function company(): Company
    {
        return app('currentCompany');
    }

    /**
     * Today on the company's clock, not the server's.
     *
     * `config('app.timezone')` is UTC and companies default to Asia/Kathmandu,
     * so for the five and three quarter hours before midnight UTC the server's
     * date is already yesterday here. Asking `now()` what day it is would drop
     * somebody from the directory on the morning of their last working day, or
     * keep them a day too long — depending on the hour the question was asked,
     * which is the worst kind of wrong because it is right most of the time.
     *
     * OfficeAttendanceRules already owns this question for the rider app; it
     * is the same clock, so it is the same answer.
     */
    private function today(): string
    {
        return OfficeAttendanceRules::for($this->company())->now()->toDateString();
    }

    /**
     * Records dated in the period that the nightly posting run has not yet
     * converted to journal entries — the reason a ledger report can read
     * zero while the Profit & Loss page does not. Asked of BackfillService,
     * the run itself, so "waiting" means exactly what its next pass would post.
     */
    private function notYetInLedger(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return app(BackfillService::class)->notYetPosted($this->company(), $from, $to);
    }

    // ── The five financial statements ───────────────────────────────────────

    /**
     * Five reports, one shape.
     *
     * They differ only in which service answers and, for the trial balance,
     * whether `from` is optional — so they are built from a table rather than
     * written out five times, which is also five chances to gate one wrongly.
     *
     * @return McpTool[]
     */
    private function financialReports(): array
    {
        $reports = [
            ['trial_balance', 'Trial balance', TrialBalanceService::class,
                'Every account with its debit and credit totals for the period, and whether the books balance.'],
            ['income_statement', 'Income statement', IncomeStatementService::class,
                'Revenue, cost of sales, expenses and profit for the period (profit and loss).'],
            ['cash_flow', 'Cash flow', CashFlowService::class,
                'Cash in and out for the period, by operating, investing and financing activity.'],
        ];

        return array_map(fn (array $r) => new McpTool(
            name: $r[0],
            title: $r[1],
            description: $r[3].' Read from the posted double-entry ledger only. Income, expense and COD'
                .' cashout records reach the ledger when the nightly posting run converts them, so a period'
                .' after its last run reads low or zero; `not_yet_in_ledger` says what is waiting, and'
                .' `profit_and_loss` gives the same period from the records themselves.'
                .' Amounts are in NPR. The company\'s fiscal year starts in month 4,'
                .' so a "financial year" is not the Gregorian one — give explicit dates.',
            inputSchema: $this->dateRangeSchema('Opening balances are taken from before this date.'),
            module: 'general_ledger',
            action: 'view',
            // What GlReportController checks before it answers. Asked here too,
            // because this does not go through that controller.
            permission: 'reports.financial.view',
            handler: function (array $args) use ($r) {
                [$from, $to] = $this->range($args);

                return app($r[2])->generate($this->company(), $from, $to)
                    + ['not_yet_in_ledger' => $this->notYetInLedger($from, $to)];
            },
        ), $reports);
    }

    /**
     * A balance sheet is a moment, not a period.
     *
     * Its service takes one date where the others take two, and asking a
     * caller for a range would be asking for something the report has no use
     * for — so it is built on its own rather than squeezed into the table
     * above. (Squeezing it in is exactly the bug this comment replaced: three
     * arguments passed to a method that takes two.)
     */
    private function balanceSheet(): McpTool
    {
        return new McpTool(
            name: 'balance_sheet',
            title: 'Balance sheet',
            description: 'Assets, liabilities and equity as they stood on one date. Amounts are in NPR.'
                .' This is a moment, not a period — give the date to stand on, not a range.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'as_of' => [
                        'type' => 'string',
                        'description' => 'The date to stand on (YYYY-MM-DD). Balances include everything up to and including it.',
                    ],
                ],
                'required' => ['as_of'],
                'additionalProperties' => false,
            ],
            module: 'general_ledger',
            action: 'view',
            permission: 'reports.financial.view',
            handler: function (array $args) {
                if (! isset($args['as_of']) || ! is_string($args['as_of'])) {
                    throw new \InvalidArgumentException('"as_of" is required, as YYYY-MM-DD.');
                }

                try {
                    $asOf = CarbonImmutable::parse($args['as_of'])->startOfDay();
                } catch (\Throwable) {
                    throw new \InvalidArgumentException('"as_of" must be YYYY-MM-DD.');
                }

                return app(BalanceSheetService::class)->generate($this->company(), $asOf);
            },
        );
    }

    private function vatReturn(): McpTool
    {
        return new McpTool(
            name: 'vat_return',
            title: 'VAT return',
            description: 'VAT collected on sales and paid on purchases for the period, and the net payable.'
                .' Amounts are in NPR.',
            inputSchema: $this->dateRangeSchema('The VAT period being filed.'),
            module: 'general_ledger',
            action: 'view',
            permission: 'tax.return.view',
            handler: function (array $args) {
                [$from, $to] = $this->range($args);

                return app(VatReturnService::class)->generate($this->company(), $from, $to);
            },
        );
    }

    // ── The app's own Profit & Loss ─────────────────────────────────────────

    /**
     * The Profit & Loss page, with the money cut by approval status.
     *
     * The ledger reports above only see what the nightly posting run has
     * converted. This reads the records the page reads — income and expense
     * transactions and the service charges on COD cashouts — through
     * ProfitLossReport, the same class the page's controller calls, so the
     * total here is the total there.
     *
     * Gated on `reports`, the module the page's route checks.
     */
    private function profitAndLoss(): McpTool
    {
        return new McpTool(
            name: 'profit_and_loss',
            title: 'Profit & Loss (from the records)',
            description: 'Income, expenses and profit for the period exactly as the app\'s Profit & Loss page'
                .' shows them, read from the income and expense entries and the COD cashouts rather than'
                .' the posted ledger. Income is income entries plus the service charges (commission,'
                .' inside and outside valley, banking, cancellation, additional) on every COD cashout that'
                .' is not cancelled. Also splits the same money by status: entries are pending, approved'
                .' or rejected; COD cashouts are pending, completed or cancelled. `approved_only` is the'
                .' signed-off part; `ledger` is what the posted books say for the same dates and'
                .' `not_yet_in_ledger` what is still waiting to be posted. Amounts are in NPR. The'
                .' fiscal year starts in month 4 — give explicit dates.',
            inputSchema: $this->dateRangeSchema('Entries and cashouts dated in this period.'),
            module: 'reports',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);
                $report = app(ProfitLossReport::class);
                $companyId = $this->company()->id;
                $start = $from->toDateString();
                $end = $to->toDateString();

                $ledger = app(IncomeStatementService::class)->generate($this->company(), $from, $to);

                return [
                    'from' => $start,
                    'to' => $end,
                    'as_on_the_profit_and_loss_page' => $report->summary($companyId, $start, $end),
                    'by_status' => $report->byStatus($companyId, $start, $end),
                    'ledger' => [
                        'revenue' => $ledger['revenue']['total'],
                        'other_revenue' => $ledger['other_revenue']['total'],
                        'net_profit' => $ledger['net_profit'],
                    ],
                    'not_yet_in_ledger' => $this->notYetInLedger($from, $to),
                ];
            },
        );
    }

    /**
     * COD settlements: what was collected for each vendor, what we kept, and
     * where each settlement stands.
     *
     * This is where COD income lives. The DMS sync drafts one `pending`
     * cashout per vendor per day with the collection and our commission; an
     * operator fills in the charges, payment method and payout and marks it
     * `completed`. Saving it writes the "COD service charges" income entry.
     */
    private function codCashouts(): McpTool
    {
        return new McpTool(
            name: 'cod_cashouts',
            title: 'COD cashouts',
            description: 'COD settlements to vendors for the period: COD collected, the service charges'
                .' kept (commission, inside and outside valley, banking, cancellation, additional — the'
                .' courier\'s COD income) and the net payable, totalled by status (pending, completed,'
                .' cancelled) and by vendor. Pending includes the settlements the DMS sync drafts each day,'
                .' which carry the collection and commission until somebody completes them.'
                .' Amounts are in NPR.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start date (YYYY-MM-DD, inclusive).'],
                    'to' => ['type' => 'string', 'description' => 'End date (YYYY-MM-DD, inclusive).'],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['pending', 'completed', 'cancelled'],
                        'description' => 'Optional. Only settlements with this status in the by-vendor list.',
                    ],
                    'vendor_name' => [
                        'type' => 'string',
                        'description' => 'Optional. Restrict to one vendor, matched on part of the name.',
                    ],
                ],
                'required' => ['from', 'to'],
                'additionalProperties' => false,
            ],
            module: 'cod_cashout',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);

                $status = $args['status'] ?? null;
                if ($status !== null && ! in_array($status, ['pending', 'completed', 'cancelled'], true)) {
                    throw new \InvalidArgumentException('"status" is pending, completed or cancelled.');
                }

                $rows = CodCashout::where('company_id', $this->company()->id)
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->when(
                        filled($args['vendor_name'] ?? null),
                        fn ($q) => $q->where('vendor_name', 'like', '%'.$args['vendor_name'].'%'),
                    )
                    ->get();

                $charges = fn (CodCashout $c) => array_sum(array_map(
                    fn ($f) => (float) $c->{$f},
                    ProfitLossReport::CHARGE_FIELDS,
                ));
                $collected = fn (CodCashout $c) => (float) ($c->collection_amount ?: $c->total_cod_payment);

                $totals = fn ($group) => [
                    'count' => $group->count(),
                    'collected' => round((float) $group->sum($collected), 2),
                    'service_charges' => round((float) $group->sum($charges), 2),
                    'charges_breakdown' => collect(ProfitLossReport::CHARGE_FIELDS)
                        ->mapWithKeys(fn ($f) => [$f => round((float) $group->sum(fn ($c) => (float) $c->{$f}), 2)])
                        ->all(),
                    // The model's own figure: what was entered, or the
                    // collection less every charge for a DMS draft.
                    'net_payable' => round((float) $group->sum(fn (CodCashout $c) => $c->net_payable), 2),
                ];

                $byStatus = [];
                foreach (['pending', 'completed', 'cancelled'] as $s) {
                    $byStatus[$s] = $totals($rows->where('status', $s));
                }

                $listed = $status ? $rows->where('status', $status) : $rows;
                $byVendor = $listed->groupBy(fn ($c) => $c->vendor_name ?: '(unnamed)')
                    ->map(fn ($group, $vendor) => ['vendor' => $vendor] + $totals($group))
                    ->sortByDesc('collected')
                    ->values();

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'statuses' => ['pending', 'completed', 'cancelled'],
                    'by_status' => $byStatus,
                    'drafted_by_dms_sync' => $rows->filter(
                        fn ($c) => str_starts_with((string) $c->reference_no, 'DMS-')
                    )->count(),
                    'vendors' => $byVendor->count(),
                    'showing_vendors' => min($byVendor->count(), self::ROW_CAP),
                    'truncated' => $byVendor->count() > self::ROW_CAP,
                    'by_vendor' => $byVendor->take(self::ROW_CAP)->all(),
                ];
            },
        );
    }

    // ── Operational reads ───────────────────────────────────────────────────

    /**
     * The stored COD report, never a live fetch.
     *
     * The DMS scrape signs into a courier panel and walks it page by page under
     * a four-minute budget of its own; a client gives a tool call rather less
     * than that, and a connector that hung on somebody else's slow website
     * would be worse than one that answers from what was last synced. So this
     * reads dms_cod_report_vendors and says when they were fetched, which is the
     * honest answer to "how current is this?".
     */
    private function codReport(): McpTool
    {
        return new McpTool(
            name: 'cod_report',
            title: 'COD report',
            description: 'The DMS panel COD report: per vendor, packages, released and ongoing COD, invoiced amounts, delivery charges and the payment still to collect.'
                .' Reads the rows last loaded by the refresh button under DMS Sync, COD report, and says'
                .' when that was; it is not filled by the daily sync. For settlements and COD income use'
                .' cod_cashouts.'
                .' Amounts are in NPR.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start date (YYYY-MM-DD, inclusive).'],
                    'to' => ['type' => 'string', 'description' => 'End date (YYYY-MM-DD, inclusive).'],
                    'vendor_name' => [
                        'type' => 'string',
                        'description' => 'Optional. Restrict to one vendor, matched on part of the name.',
                    ],
                ],
                'required' => ['from', 'to'],
                'additionalProperties' => false,
            ],
            module: 'dms_sync',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);

                // The panel's report is one line per vendor for the range it
                // was pulled for, so the range has to match a pull.
                $rows = DmsCodReportVendor::where('company_id', $this->company()->id)
                    ->whereDateOn('from_date', $from->toDateString())
                    ->whereDateOn('to_date', $to->toDateString())
                    ->when(
                        filled($args['vendor_name'] ?? null),
                        fn ($q) => $q->where('vendor_name', 'like', '%'.$args['vendor_name'].'%'),
                    )
                    ->orderByDesc('total_actual_payment_to_be_collected')
                    ->get();

                $columns = array_merge(DmsCodReportVendor::countColumns(), DmsCodReportVendor::amountColumns());

                $totals = [];
                foreach ($columns as $column) {
                    $totals[$column] = round((float) $rows->sum($column), 2);
                }

                $held = $rows->isEmpty()
                    ? DmsCodReportVendor::where('company_id', $this->company()->id)
                        ->selectRaw('from_date, to_date, MAX(fetched_at) as fetched_at')
                        ->groupBy('from_date', 'to_date')
                        ->orderByDesc('fetched_at')
                        ->limit(5)
                        ->get()
                        ->map(fn ($r) => substr((string) $r->from_date, 0, 10).' to '.substr((string) $r->to_date, 0, 10))
                        ->all()
                    : [];

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'synced_at' => optional($rows->max('fetched_at'))?->toDateTimeString(),
                    'vendors' => $rows->count(),
                    'totals' => $totals,
                    'by_vendor' => $rows->map(fn (DmsCodReportVendor $r) => ['vendor' => $r->vendor_name]
                        + collect($columns)->mapWithKeys(fn ($c) => [$c => $r->{$c}])->all())->values(),
                ] + ($rows->isEmpty() ? [
                    'note' => 'Nothing has been loaded for exactly these dates. This report is filled only when'
                        .' somebody presses Pull under DMS Sync, COD report, and each pull is kept for its own'
                        .' date range'.($held !== [] ? ' (held: '.implode(', ', $held).')' : '').'. The'
                        .' settlements the daily DMS sync drafts, and the COD service charges, are in cod_cashouts.',
                ] : []);
            },
        );
    }

    /**
     * Where every expense voucher in the period stands, uncapped.
     *
     * A voucher passes two checks before it is money: a verifier marks it
     * `verified` (or `failed`), then somebody else approves it. Approval
     * writes an expense transaction, and that transaction has its own status,
     * which starts at `pending` until it is approved in Transactions.
     */
    private function voucherStages(string $companyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = ExpenseVoucher::query()
            ->where('expense_vouchers.company_id', $companyId)
            ->whereNull('expense_vouchers.deleted_at')
            ->whereDateFrom('expense_vouchers.date', $from->toDateString())
            ->whereDateUpTo('expense_vouchers.date', $to->toDateString())
            ->leftJoin('transactions', 'transactions.id', '=', 'expense_vouchers.transaction_id')
            ->groupBy('expense_vouchers.status', 'expense_vouchers.verification_status', 'transactions.status')
            ->selectRaw('expense_vouchers.status as voucher_status')
            ->selectRaw('expense_vouchers.verification_status as check_status')
            ->selectRaw('transactions.status as txn_status')
            ->selectRaw('COUNT(*) as n')
            ->selectRaw('COALESCE(SUM(expense_vouchers.amount), 0) as amount')
            ->toBase()
            ->get();

        $bucket = fn (callable $match) => [
            'count' => (int) $rows->filter($match)->sum('n'),
            'amount' => round((float) $rows->filter($match)->sum('amount'), 2),
        ];

        return [
            'statuses' => ['pending', 'approved', 'rejected'],
            'verification_statuses' => ['pending', 'verified', 'failed'],
            'all' => $bucket(fn () => true),
            'stages' => [
                // Raised, nobody has checked it yet.
                'pending_awaiting_verification' => $bucket(fn ($r) => $r->voucher_status === 'pending'
                    && ($r->check_status ?? 'pending') === 'pending'),
                // Checked and found right, waiting on a second person to approve.
                'pending_verified_awaiting_approval' => $bucket(fn ($r) => $r->voucher_status === 'pending'
                    && $r->check_status === 'verified'),
                // Checked and found wrong; cannot be approved until it is fixed.
                'pending_verification_failed' => $bucket(fn ($r) => $r->voucher_status === 'pending'
                    && $r->check_status === 'failed'),
                'approved' => $bucket(fn ($r) => $r->voucher_status === 'approved'),
                'rejected' => $bucket(fn ($r) => $r->voucher_status === 'rejected'),
            ],
            'by_verification_status' => collect(['pending', 'verified', 'failed'])
                ->mapWithKeys(fn ($s) => [$s => $bucket(fn ($r) => ($r->check_status ?? 'pending') === $s)])
                ->all(),
            // What an approved voucher turned into: its expense transaction.
            'approved_by_transaction_status' => collect(['pending', 'approved', 'rejected'])
                ->mapWithKeys(fn ($s) => [$s => $bucket(fn ($r) => $r->voucher_status === 'approved'
                    && $r->txn_status === $s)])
                ->all(),
        ];
    }

    private function voucherRow(ExpenseVoucher $v): array
    {
        return [
            'voucher_no' => $v->voucher_no,
            'date' => optional($v->date)->toDateString(),
            'staff' => $v->staff?->name,
            'amount' => round((float) $v->amount, 2),
            'status' => $v->status,
            'verification' => $v->verification_status,
            'notes' => $v->notes,
        ];
    }

    private function offset(array $args): int
    {
        $offset = $args['offset'] ?? 0;
        if (! is_int($offset) && ! (is_string($offset) && ctype_digit($offset))) {
            throw new \InvalidArgumentException('"offset" is a whole number, 0 or more.');
        }

        return (int) $offset;
    }

    private function expenseVouchers(): McpTool
    {
        $schema = $this->dateRangeSchema('Vouchers dated in this period.');
        $schema['properties'] += [
            'status' => [
                'type' => 'string',
                'enum' => ['pending', 'approved', 'rejected'],
                'description' => 'Optional. Only list vouchers with this status.',
            ],
            'verification_status' => [
                'type' => 'string',
                'enum' => ['pending', 'verified', 'failed'],
                'description' => 'Optional. Only list vouchers with this verification status.',
            ],
            'offset' => [
                'type' => 'integer',
                'minimum' => 0,
                'description' => 'Optional. Skip this many vouchers in the list, to page past '.self::ROW_CAP.'.',
            ],
        ];

        return new McpTool(
            name: 'expense_vouchers',
            title: 'Expense vouchers by stage',
            description: 'Every expense voucher in the period, counted and totalled by where it stands, with'
                .' the app\'s own labels: status is pending, approved or rejected; verification is pending,'
                .' verified or failed. A voucher has to be verified, then approved by somebody other than the'
                .' verifier. Approving one writes an expense transaction, which starts out pending in'
                .' Transactions — `approved_by_transaction_status` shows where those stand. The totals cover'
                .' every voucher; the list shows '.self::ROW_CAP.' at a time, so use `offset` for the rest.'
                .' Amounts are in NPR.',
            inputSchema: $schema,
            module: 'expense_vouchers',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);
                $offset = $this->offset($args);

                foreach (['status' => ['pending', 'approved', 'rejected'],
                    'verification_status' => ['pending', 'verified', 'failed']] as $key => $allowed) {
                    if (isset($args[$key]) && ! in_array($args[$key], $allowed, true)) {
                        throw new \InvalidArgumentException("\"{$key}\" is one of ".implode(', ', $allowed).'.');
                    }
                }

                $query = ExpenseVoucher::with('staff:id,name')
                    ->where('company_id', $this->company()->id)
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->when(isset($args['status']), fn ($q) => $q->where('status', $args['status']))
                    ->when(isset($args['verification_status']),
                        fn ($q) => $q->where('verification_status', $args['verification_status']))
                    ->orderBy('date')
                    ->orderBy('voucher_no');

                $matching = (clone $query)->count();
                $rows = $query->offset($offset)->limit(self::ROW_CAP)->get();

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'summary' => $this->voucherStages($this->company()->id, $from, $to),
                    'matching' => $matching,
                    'offset' => $offset,
                    'showing' => $rows->count(),
                    'next_offset' => $offset + $rows->count() < $matching ? $offset + $rows->count() : null,
                    'vouchers' => $rows->map(fn (ExpenseVoucher $v) => $this->voucherRow($v))->all(),
                ];
            },
        );
    }

    private function pendingExpenseVouchers(): McpTool
    {
        $schema = $this->dateRangeSchema('Vouchers dated in this period.');
        $schema['properties']['offset'] = [
            'type' => 'integer',
            'minimum' => 0,
            'description' => 'Optional. Skip this many vouchers, to page past '.self::ROW_CAP.'.',
        ];

        return new McpTool(
            name: 'pending_expense_vouchers',
            title: 'Pending expense vouchers',
            description: 'Expense claims raised in the period that are still pending, with who raised each one'
                .' and what for. `by_verification` splits them into verification pending (not checked yet),'
                .' verified (waiting on approval) and failed. The counts cover every pending voucher; the'
                .' list shows '.self::ROW_CAP.' at a time, so use `offset` for the rest, or `expense_vouchers`'
                .' for approved and rejected ones too. Amounts are in NPR.',
            inputSchema: $schema,
            module: 'expense_vouchers',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);
                $offset = $this->offset($args);

                $query = ExpenseVoucher::with('staff:id,name')
                    ->where('company_id', $this->company()->id)
                    ->where('status', 'pending')
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->orderBy('date')
                    ->orderBy('voucher_no');

                $total = (clone $query)->count();
                $rows = $query->offset($offset)->limit(self::ROW_CAP)->get();
                $stages = $this->voucherStages($this->company()->id, $from, $to)['stages'];

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'pending_count' => $total,
                    'pending_amount' => round((float) ExpenseVoucher::where('company_id', $this->company()->id)
                        ->where('status', 'pending')
                        ->whereDateFrom('date', $from->toDateString())
                        ->whereDateUpTo('date', $to->toDateString())
                        ->sum('amount'), 2),
                    'by_verification' => [
                        'pending' => $stages['pending_awaiting_verification'],
                        'verified' => $stages['pending_verified_awaiting_approval'],
                        'failed' => $stages['pending_verification_failed'],
                    ],
                    'offset' => $offset,
                    'showing' => $rows->count(),
                    'truncated' => $offset + $rows->count() < $total,
                    'next_offset' => $offset + $rows->count() < $total ? $offset + $rows->count() : null,
                    'vouchers' => $rows->map(fn (ExpenseVoucher $v) => [
                        'voucher_no' => $v->voucher_no,
                        'date' => optional($v->date)->toDateString(),
                        'staff' => $v->staff?->name,
                        'amount' => round((float) $v->amount, 2),
                        'verification' => $v->verification_status,
                        'notes' => $v->notes,
                    ])->all(),
                ];
            },
        );
    }

    /**
     * The day-to-day screens, each gated as its own screen is.
     *
     * Deliberately not one tool per endpoint: there are 177 reads in this API,
     * and a model picks badly from a list that long. These are the questions
     * people actually ask — what did we spend, what is owed to vendors, who
     * was in, what is outstanding — with the arguments their screens take.
     *
     * @return McpTool[]
     */
    private function operationalReads(): array
    {
        $entriesSchema = $this->dateRangeSchema('Entries dated in this period.');
        $entriesSchema['properties']['status'] = [
            'type' => 'string',
            'enum' => ['pending', 'approved', 'rejected'],
            'description' => 'Optional. Only list entries with this status. The summary always covers every status.',
        ];
        $entriesSchema['properties']['offset'] = [
            'type' => 'integer',
            'minimum' => 0,
            'description' => 'Optional. Skip this many entries in the list, to page past '.self::ROW_CAP.'.',
        ];

        return [
            new McpTool(
                name: 'income_entries',
                title: 'Income',
                description: 'Income entries dated in the period: totals by status (pending, approved,'
                    .' rejected), by category and by source (cod_cashout is the COD service charges'
                    .' written when a cashout is saved), and the entries themselves, '.self::ROW_CAP
                    .' at a time with `offset` for the rest. The totals cover every entry.'
                    .' Amounts are in NPR.',
                inputSchema: $entriesSchema,
                module: 'income',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->entries('income', $args),
            ),
            new McpTool(
                name: 'expense_entries',
                title: 'Expenses',
                description: 'Expense entries dated in the period: totals by status (pending, approved,'
                    .' rejected), by category and by source, and the entries themselves, '.self::ROW_CAP
                    .' at a time with `offset` for the rest. The totals cover every entry. Expense'
                    .' vouchers that are not approved yet are not entries; see expense_vouchers.'
                    .' Amounts are in NPR.',
                inputSchema: $entriesSchema,
                module: 'expenses',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->entries('expense', $args),
            ),
            new McpTool(
                name: 'cod_position',
                title: 'COD payable and receivable',
                description: 'For the courier: the COD it still owes vendors, read from the cashouts'
                    .' that are not settled yet (pending), with the collection, the service charges'
                    .' kept and the net payable, in total and by vendor. `since` limits it to cashouts'
                    .' dated from that day. For a vendor\'s own portal: the COD still to reach that'
                    .' vendor, as its COD page shows it. Amounts are in NPR.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'since' => [
                            'type' => 'string',
                            'description' => 'Optional. Only cashouts dated from this day (YYYY-MM-DD).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                module: 'dms_sync',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->codPosition($args),
            ),
            new McpTool(
                name: 'hr_overview',
                title: 'HR dashboard',
                description: 'Headcount, riders, today\'s attendance, pending leave requests and'
                    .' this month\'s payroll. "Today" is the company\'s own day, not the'
                    .' server\'s. Amounts are in NPR.',
                inputSchema: ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                module: 'hr',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->fromController(
                    HrReportController::class, 'overview', [],
                ),
            ),
            new McpTool(
                name: 'attendance_summary',
                title: 'Attendance summary',
                description: 'Per person for the period: days present, absent, on leave and on a'
                    .' day off, late days and overtime. For exactly one calendar month it also gives'
                    .' the paid days and what the salary comes to; pay is worked out per month, so'
                    .' a shorter or longer period gives the counts without pay. Amounts are in NPR.',
                inputSchema: $this->dateRangeSchema('The period to summarise.'),
                module: 'attendance',
                action: 'view',
                permission: null,
                handler: function (array $args) {
                    [$from, $to] = $this->range($args);

                    $summary = $this->fromController(AttendanceController::class, 'summary', [
                        'start_date' => $from->toDateString(),
                        'end_date' => $to->toDateString(),
                    ]);

                    return $this->payOnlyForAWholeMonth($summary, $from, $to);
                },
            ),
            new McpTool(
                name: 'daily_cash',
                title: 'Daily cash',
                description: 'Cash handed in and paid out on one day, per person, with totals by'
                    .' status (pending, approved, rejected) and by category. One day at a time —'
                    .' this screen has no date range, so ask for a date, or omit it for the latest'
                    .' day that has entries. Amounts are in NPR.',
                // One date, because that is what the screen takes. Offering a
                // range the screen does not read would look like it worked
                // and answer about the wrong days.
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'The day to show (YYYY-MM-DD). Omit for the latest day that has entries.',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                module: 'daily_cash',
                action: 'view',
                permission: null,
                handler: function (array $args) {
                    $date = isset($args['date'])
                        ? self::day($args['date'], 'date')->toDateString()
                        : null;

                    return $this->dailyCash($date);
                },
            ),
            new McpTool(
                name: 'advances_outstanding',
                title: 'Staff advances',
                description: 'Advances paid to staff and what is still to be recovered from each.'
                    .' Amounts are in NPR.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional. Restrict to one person, matched on part of the name.',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                module: 'advances',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->fromController(
                    AdvancePaymentController::class, 'index', [
                        'search' => $args['staff_name'] ?? null,
                        'per_page' => self::SCREEN_PAGE_CAP,
                    ],
                ),
            ),
        ];
    }

    // ── Shaping the operational reads ───────────────────────────────────────

    /**
     * What a nested record must never carry out through a connector.
     *
     * The screens these tools share eager-load whole user and staff rows:
     * whoever entered a line, whoever it is for. A screen shows a name and
     * drops the rest. A connector sends all of it to a model — a person's
     * email, the IP they last logged in from, a rider's phone, bank account
     * and citizenship number — none of which any question about money needs.
     */
    private const PRIVATE_KEYS = [
        'email', 'phone', 'address', 'permanent_address', 'emergency_contact',
        'bank_name', 'bank_account', 'citizenship_no',
        'password', 'password_hash', 'remember_token', 'can_login',
        'totp_secret', 'totp_enabled_at', 'failed_login_count', 'locked_until',
        'must_change_password', 'password_changed_at',
        'last_login_at', 'last_login_ip', 'slack_user_id', 'current_company_id',
    ];

    /** Records nested under these keys are people, whose pay has its own grant. */
    private const PERSON_KEYS = ['staff', 'creator', 'created_by_user', 'approver', 'approved_by_user', 'user'];

    private function withoutPrivateDetails(mixed $data, ?string $parent = null): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::PRIVATE_KEYS, true)) {
                continue;
            }
            // staff_directory shows pay only to someone who may see it. A
            // staff record riding along on an advance is not the way round.
            if ($key === 'salary' && in_array($parent, self::PERSON_KEYS, true)) {
                continue;
            }
            $clean[$key] = $this->withoutPrivateDetails($value, is_string($key) ? $key : $parent);
        }

        return $clean;
    }

    /**
     * Income or expense entries: uncapped totals, then the entries a page at
     * a time.
     *
     * The screen this used to borrow returns one page of whole rows, with
     * their creator and category nested inside, and nothing else — a month
     * of COD service charges is several hundred of them, so the answer was
     * either too large to send or the first hundred passed off as the lot.
     */
    private function entries(string $type, array $args): array
    {
        [$from, $to] = $this->range($args);
        $offset = $this->offset($args);

        $status = $args['status'] ?? null;
        if ($status !== null && ! in_array($status, ['pending', 'approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('"status" is pending, approved or rejected.');
        }

        $base = fn () => Transaction::where('company_id', $this->company()->id)
            ->where('type', $type)
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString());

        $grouped = fn (string $column) => $base()
            ->groupBy($column)
            ->selectRaw("{$column} as grouped_by, COUNT(*) as n, COALESCE(SUM(amount), 0) as amount_total")
            ->toBase()
            ->get();

        $bucket = fn ($row) => ['count' => (int) $row->n, 'amount' => round((float) $row->amount_total, 2)];

        $byCategory = $grouped('category_id');
        $categoryNames = Category::whereIn('id', $byCategory->pluck('grouped_by')->filter()->all())
            ->pluck('name', 'id');

        $listed = $base()->when($status, fn ($q) => $q->where('status', $status));
        $matching = (clone $listed)->count();
        $rows = $listed->with('category:id,name', 'creator:id,name', 'staff:id,name', 'vendor:id,name')
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->offset($offset)
            ->limit(self::ROW_CAP)
            ->get();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'summary' => [
                'all' => [
                    'count' => $base()->count(),
                    'amount' => round((float) $base()->sum('amount'), 2),
                ],
                'by_status' => $grouped('status')
                    ->mapWithKeys(fn ($r) => [$r->grouped_by ?? 'pending' => $bucket($r)])->all(),
                'by_category' => $byCategory
                    ->map(fn ($r) => ['category' => $categoryNames[$r->grouped_by] ?? '(none)'] + $bucket($r))
                    ->sortByDesc('amount')->values()->all(),
                'by_source' => $grouped('source')
                    ->mapWithKeys(fn ($r) => [$r->grouped_by ?? 'manual' => $bucket($r)])->all(),
            ],
            'matching' => $matching,
            'offset' => $offset,
            'showing' => $rows->count(),
            'next_offset' => $offset + $rows->count() < $matching ? $offset + $rows->count() : null,
            'entries' => $rows->map(fn (Transaction $t) => [
                'date' => optional($t->date)->toDateString(),
                'amount' => round((float) $t->amount, 2),
                'category' => $t->category?->name,
                'particulars' => $t->particulars,
                'status' => $t->status,
                'source' => $t->source,
                'payment_method' => $t->payment_method,
                'staff' => $t->staff?->name,
                'vendor' => $t->vendor?->name,
                'entered_by' => $t->creator?->name,
            ])->all(),
        ];
    }

    /**
     * Daily cash for one day, with what each person handed in or paid out.
     *
     * With no date it is the latest day that has entries, not every entry
     * ever, which is what the screen's own default came to with no date.
     */
    private function dailyCash(?string $date): array
    {
        $companyId = $this->company()->id;
        $date ??= DailyCashPayment::where('company_id', $companyId)->max('date');
        $date = $date ? substr((string) $date, 0, 10) : null;

        if ($date === null) {
            return ['date' => null, 'note' => 'No daily cash has been entered yet.', 'entries' => []];
        }

        $rows = DailyCashPayment::with('staff:id,name', 'createdByUser:id,name')
            ->where('company_id', $companyId)
            ->whereDateOn('date', $date)
            ->orderBy('created_at')
            ->get();

        $bucket = fn ($group) => [
            'count' => $group->count(),
            'amount' => round((float) $group->sum('amount'), 2),
        ];

        return [
            'date' => $date,
            'summary' => [
                'all' => $bucket($rows),
                'by_status' => collect(['pending', 'approved', 'rejected'])
                    ->mapWithKeys(fn ($s) => [$s => $bucket($rows->where('status', $s))])->all(),
                'by_category' => $rows->groupBy(fn ($r) => $r->category ?: '(none)')
                    ->map(fn ($g, $category) => ['category' => $category] + $bucket($g))
                    ->sortByDesc('amount')->values()->all(),
                'by_person' => $rows->groupBy(fn ($r) => $r->staff?->name ?? '(nobody)')
                    ->map(fn ($g, $person) => ['person' => $person] + $bucket($g))
                    ->sortByDesc('amount')->values()->all(),
            ],
            'showing' => min($rows->count(), self::ROW_CAP),
            'truncated' => $rows->count() > self::ROW_CAP,
            'entries' => $rows->take(self::ROW_CAP)->map(fn (DailyCashPayment $r) => [
                'person' => $r->staff?->name,
                'amount' => round((float) $r->amount, 2),
                'category' => $r->category,
                'description' => $r->description,
                'payment_method' => $r->payment_method,
                'status' => $r->status,
                'entered_by' => $r->createdByUser?->name,
            ])->values()->all(),
        ];
    }

    /**
     * The COD position, from whichever side of it this company is on.
     *
     * The screen it came from is a vendor portal's card: parcels collected
     * for that one vendor, less what was settled to it. Asked of the courier,
     * the same sum sets the parcels the DMS feed happens to hold — never all
     * of them — against every cashout to every vendor, and answers tens of
     * millions below zero. What the courier owes is what its unsettled
     * cashouts say it owes, so that is what it is told.
     */
    private function codPosition(array $args): array
    {
        $since = isset($args['since']) ? self::day($args['since'], 'since')->toDateString() : null;

        if ($this->company()->isVendorPortal()) {
            return $this->fromController(DmsVendorController::class, 'codPosition', [])
                + ['note' => 'For a vendor portal this covers every parcel the portal holds; `since` does not narrow it.'];
        }

        $pending = CodCashout::where('company_id', $this->company()->id)
            ->where('status', 'pending')
            ->when($since, fn ($q) => $q->whereDateFrom('date', $since))
            ->get();

        $charges = fn (CodCashout $c) => array_sum(array_map(
            fn ($f) => (float) $c->{$f},
            ProfitLossReport::CHARGE_FIELDS,
        ));
        $totals = fn ($group) => [
            'cashouts' => $group->count(),
            'collected' => round((float) $group->sum(fn (CodCashout $c) => (float) ($c->collection_amount ?: $c->total_cod_payment)), 2),
            'service_charges' => round((float) $group->sum($charges), 2),
            'net_payable' => round((float) $group->sum(fn (CodCashout $c) => $c->net_payable), 2),
        ];

        $byVendor = $pending->groupBy(fn ($c) => $c->vendor_name ?: '(unnamed)')
            ->map(fn ($group, $vendor) => ['vendor' => $vendor] + $totals($group) + [
                'oldest' => optional($group->min('date'))->toDateString(),
            ])
            ->sortByDesc('net_payable')
            ->values();

        return [
            'perspective' => 'courier',
            'since' => $since,
            'owed_to_vendors' => $totals($pending) + [
                'oldest' => optional($pending->min('date'))->toDateString(),
            ],
            'vendors' => $byVendor->count(),
            'showing_vendors' => min($byVendor->count(), self::ROW_CAP),
            'truncated' => $byVendor->count() > self::ROW_CAP,
            'by_vendor' => $byVendor->take(self::ROW_CAP)->all(),
            'note' => 'Read from the pending COD cashouts: what has been collected for each vendor and not yet settled.'
                .' Settled cashouts are in cod_cashouts.',
        ];
    }

    /**
     * Keep attendance pay only where it means something.
     *
     * Pay is a monthly salary spread over the days of the window it is given,
     * which is right for a calendar month and nothing else: one day is paid
     * as a whole month, and two months as one. The counts hold for any
     * window, so a window that is not exactly one month keeps the counts and
     * loses the money.
     */
    private function payOnlyForAWholeMonth(mixed $summary, CarbonImmutable $from, CarbonImmutable $to): mixed
    {
        $wholeMonth = $from->day === 1
            && $to->isSameMonth($from)
            && $to->day === $to->daysInMonth;

        if ($wholeMonth || ! is_array($summary) || ! isset($summary['rows'])) {
            return $summary;
        }

        $summary['rows'] = array_map(function (array $row) {
            unset($row['per_day_rate'], $row['attendance_payable'], $row['absence_fine']);

            return $row;
        }, $summary['rows']);

        return $summary + [
            'pay_note' => 'Pay is worked out per calendar month, so it is left out for this period.'
                .' Ask for the 1st to the last day of one month to see it.',
        ];
    }

    private function staffDirectory(): McpTool
    {
        return new McpTool(
            name: 'staff_directory',
            title: 'Staff and riders',
            description: 'Who works here: name, role, joining date, and the last working day of anyone who has left.'
                .' Salary is included only if the caller may see pay. No contact details or bank details.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'include_departed' => [
                        'type' => 'boolean',
                        'description' => 'Include people who have left or been deactivated. Defaults to false.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            module: 'staff',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                $includeDeparted = (bool) ($args['include_departed'] ?? false);

                $query = Staff::where('company_id', $this->company()->id)
                    ->when(! $includeDeparted, fn ($q) => $q
                        ->where('is_active', true)
                        ->workingOn($this->today()))
                    ->orderBy('name');

                $total = (clone $query)->count();
                $rows = $query->limit(self::ROW_CAP)->get();

                /*
                 | Pay rides on the grant that already means "may see what
                 | people are paid", the same rule the staff picker uses. A
                 | connector held by somebody who cannot open salary must not
                 | be the way round it.
                 */
                $withPay = request()->user()?->hasFeatureAccess($this->company()->id, 'salary', 'view') ?? false;

                return [
                    'count' => $total,
                    'showing' => $rows->count(),
                    'truncated' => $total > $rows->count(),
                    'staff' => $rows->map(fn (Staff $s) => array_filter([
                        'name' => $s->name,
                        'position' => $s->position,
                        'join_date' => optional($s->join_date)->toDateString(),
                        'left_on' => optional($s->left_on)->toDateString(),
                        'is_active' => $s->is_active,
                        'salary' => $withPay ? round((float) $s->salary, 2) : null,
                    ], fn ($v) => $v !== null))->all(),
                ];
            },
        );
    }
}

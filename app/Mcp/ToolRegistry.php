<?php

namespace App\Mcp;

use App\Http\Middleware\EnsureFeatureAccess;
use App\Models\Company;
use App\Models\DmsCodReportRow;
use App\Models\ExpenseVoucher;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\BalanceSheetService;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\IncomeStatementService;
use App\Services\Accounting\TrialBalanceService;
use App\Services\Accounting\VatReturnService;
use App\Services\Hr\OfficeAttendanceRules;
use Carbon\CarbonImmutable;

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
    /** Rows a list tool will return before it says it stopped. */
    public const ROW_CAP = 200;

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
            $this->codReport(),
            $this->pendingExpenseVouchers(),
            $this->staffDirectory(),
        ];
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
        foreach (['from', 'to'] as $key) {
            if (! isset($args[$key]) || ! is_string($args[$key])) {
                throw new \InvalidArgumentException("\"{$key}\" is required, as YYYY-MM-DD.");
            }
        }

        try {
            $from = CarbonImmutable::parse($args['from'])->startOfDay();
            $to = CarbonImmutable::parse($args['to'])->startOfDay();
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Dates must be YYYY-MM-DD.');
        }

        if ($to->lessThan($from)) {
            throw new \InvalidArgumentException('"to" is before "from".');
        }

        return [$from, $to];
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
            description: $r[3].' Amounts are in NPR. The company\'s fiscal year starts in month 4,'
                .' so a "financial year" is not the Gregorian one — give explicit dates.',
            inputSchema: $this->dateRangeSchema('Opening balances are taken from before this date.'),
            module: 'general_ledger',
            action: 'view',
            // What GlReportController checks before it answers. Asked here too,
            // because this does not go through that controller.
            permission: 'reports.financial.view',
            handler: function (array $args) use ($r) {
                [$from, $to] = $this->range($args);

                return app($r[2])->generate($this->company(), $from, $to);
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

    // ── Operational reads ───────────────────────────────────────────────────

    /**
     * The stored COD report, never a live fetch.
     *
     * The DMS scrape signs into a courier panel and walks it page by page under
     * a four-minute budget of its own; a client gives a tool call rather less
     * than that, and a connector that hung on somebody else's slow website
     * would be worse than one that answers from what was last synced. So this
     * reads dms_cod_report_rows and says when they were fetched, which is the
     * honest answer to "how current is this?".
     */
    private function codReport(): McpTool
    {
        return new McpTool(
            name: 'cod_report',
            title: 'COD report',
            description: 'Cash-on-delivery collected per vendor from the DMS, with charges and net payable.'
                .' Reads the last synced data rather than fetching live, and says when it was synced.'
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

                $rows = DmsCodReportRow::where('company_id', $this->company()->id)
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->when(
                        filled($args['vendor_name'] ?? null),
                        fn ($q) => $q->where('vendor_name', 'like', '%'.$args['vendor_name'].'%'),
                    )
                    ->get(['vendor_name', 'cod_amount', 'charge', 'net_amount', 'fetched_at']);

                $byVendor = $rows->groupBy('vendor_name')->map(fn ($group, $vendor) => [
                    'vendor' => $vendor ?: '(unnamed)',
                    'parcels' => $group->count(),
                    'cod_amount' => round((float) $group->sum('cod_amount'), 2),
                    'charge' => round((float) $group->sum('charge'), 2),
                    'net_amount' => round((float) $group->sum('net_amount'), 2),
                ])->values();

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'synced_at' => optional($rows->max('fetched_at'))?->toDateTimeString(),
                    'parcels' => $rows->count(),
                    'totals' => [
                        'cod_amount' => round((float) $rows->sum('cod_amount'), 2),
                        'charge' => round((float) $rows->sum('charge'), 2),
                        'net_amount' => round((float) $rows->sum('net_amount'), 2),
                    ],
                    'by_vendor' => $byVendor,
                ];
            },
        );
    }

    private function pendingExpenseVouchers(): McpTool
    {
        return new McpTool(
            name: 'pending_expense_vouchers',
            title: 'Pending expense vouchers',
            description: 'Expense claims raised in the period that are still waiting on a check or an approval,'
                .' with who raised each one and what for. Amounts are in NPR.',
            inputSchema: $this->dateRangeSchema('Vouchers dated in this period.'),
            module: 'expense_vouchers',
            action: 'view',
            permission: null,
            handler: function (array $args) {
                [$from, $to] = $this->range($args);

                $query = ExpenseVoucher::with('staff:id,name')
                    ->where('company_id', $this->company()->id)
                    ->where('status', 'pending')
                    ->whereDateFrom('date', $from->toDateString())
                    ->whereDateUpTo('date', $to->toDateString())
                    ->orderBy('date');

                $total = (clone $query)->count();
                $rows = $query->limit(self::ROW_CAP)->get();

                return [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'pending_count' => $total,
                    'pending_amount' => round((float) (clone $query)->sum('amount'), 2),
                    'showing' => $rows->count(),
                    'truncated' => $total > $rows->count(),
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

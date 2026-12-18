<?php

namespace App\Mcp;

use App\Http\Controllers\Api\AdvancePaymentController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\DailyCashController;
use App\Http\Controllers\Api\DmsVendorController;
use App\Http\Controllers\Api\HrReportController;
use App\Http\Controllers\Api\TransactionController;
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
     * Rows a list tool will return before it says it stopped.
     *
     * 100, because that is what the screens allow: every controller these
     * tools reuse validates `per_page` as `between:1,100`. Asking for 200 did
     * not return 200 — it failed the request outright, so four of these tools
     * answered nothing but a validation error on every call. A cap that is
     * not the app's cap is not a cap, it is a bug waiting for its first user.
     */
    public const ROW_CAP = 100;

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

        return $response instanceof JsonResponse ? $response->getData(true) : $response;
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
        return [
            new McpTool(
                name: 'income_entries',
                title: 'Income',
                description: 'Income recorded in the period, with its categories and running totals.'
                    .' Amounts are in NPR.',
                inputSchema: $this->dateRangeSchema('Entries dated in this period.'),
                module: 'income',
                action: 'view',
                permission: null,
                handler: function (array $args) {
                    [$from, $to] = $this->range($args);

                    // `start_date`/`end_date`, which is what this controller
                    // validates. `from`/`to` would be dropped on the floor and
                    // the tool would quietly answer about all of time.
                    return $this->fromController(TransactionController::class, 'index', [
                        'type' => 'income',
                        'start_date' => $from->toDateString(),
                        'end_date' => $to->toDateString(),
                        'per_page' => self::ROW_CAP,
                    ]);
                },
            ),
            new McpTool(
                name: 'expense_entries',
                title: 'Expenses',
                description: 'Expenses recorded in the period, with their categories and running'
                    .' totals. Amounts are in NPR.',
                inputSchema: $this->dateRangeSchema('Entries dated in this period.'),
                module: 'expenses',
                action: 'view',
                permission: null,
                handler: function (array $args) {
                    [$from, $to] = $this->range($args);

                    // `start_date`/`end_date`, which is what this controller
                    // validates. `from`/`to` would be dropped on the floor and
                    // the tool would quietly answer about all of time.
                    return $this->fromController(TransactionController::class, 'index', [
                        'type' => 'expense',
                        'start_date' => $from->toDateString(),
                        'end_date' => $to->toDateString(),
                        'per_page' => self::ROW_CAP,
                    ]);
                },
            ),
            new McpTool(
                name: 'cod_position',
                title: 'COD payable and receivable',
                description: 'What is owed to each vendor and what they owe, from the COD ledger:'
                    .' collected, charged, settled and the balance left. Amounts are in NPR.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'since' => [
                            'type' => 'string',
                            'description' => 'Optional. Only movement from this date (YYYY-MM-DD).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                module: 'dms_sync',
                action: 'view',
                permission: null,
                handler: fn (array $args) => $this->fromController(
                    DmsVendorController::class, 'codPosition', ['since' => $args['since'] ?? null],
                ),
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
                    .' day off, the paid days that follow from them, and what that comes to.'
                    .' Amounts are in NPR.',
                inputSchema: $this->dateRangeSchema('The period to summarise.'),
                module: 'attendance',
                action: 'view',
                permission: null,
                handler: function (array $args) {
                    [$from, $to] = $this->range($args);

                    return $this->fromController(AttendanceController::class, 'summary', [
                        'start_date' => $from->toDateString(),
                        'end_date' => $to->toDateString(),
                    ]);
                },
            ),
            new McpTool(
                name: 'daily_cash',
                title: 'Daily cash',
                description: 'Cash handed in and paid out, per person, with what is still'
                    .' unapproved. One day at a time — this screen has no date range, so ask for'
                    .' a date or omit it for the most recent. Amounts are in NPR.',
                // One date, because that is what the screen takes. Offering a
                // range the controller does not read would look like it worked
                // and answer about the wrong days.
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'The day to show (YYYY-MM-DD). Omit for the most recent entries.',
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

                    return $this->fromController(DailyCashController::class, 'index', [
                        'date' => $date,
                        'per_page' => self::ROW_CAP,
                    ]);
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
                        'per_page' => self::ROW_CAP,
                    ],
                ),
            ),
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

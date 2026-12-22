<?php

namespace App\Mcp;

use App\Models\AdvancePayment;
use App\Models\Attendance;
use App\Models\AttendanceChangeRequest;
use App\Models\BankAccount;
use App\Models\BankSort;
use App\Models\Category;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\ExchangeOrder;
use App\Models\ExpenseVoucher;
use App\Models\ImportBatch;
use App\Models\LeaveRequest;
use App\Models\McpConnection;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What a connector may add and approve, once an admin has allowed it to.
 *
 * Off by default, per connector (`mcp_connections.can_write`), so every
 * connector issued before this existed still only reads.
 *
 * ## Nothing here has rules of its own to relax
 *
 * Each tool presses the button the screen presses: AppRoute runs the same
 * route, so the module switch, the person's grant, the role cap, the two-person
 * rule on vouchers, the funds check, the advance limit and whatever the
 * controller learns next all still decide. What is added here is only ever
 * stricter:
 *
 *  - a new entry is always pending, whatever the route would have accepted;
 *  - an approval names the amount it is approving, and is refused if the
 *    record has changed since it was looked at, or was already decided;
 *  - something that looks like an entry already there is refused, naming it;
 *  - people, categories and payment methods are matched exactly, never guessed;
 *  - an expense for a staff member has to be a voucher, so the voucher's checks
 *    cannot be stepped round by entering it as a plain expense or as cash.
 *
 * ## What is not here
 *
 * Nothing deletes or edits. Nothing posts to the ledger. And nothing marks
 * money as having left: paying a salary, completing a COD cashout, transfers
 * between accounts, loan repayments and bank matching are for the app.
 *
 * A person's own books are the exception, in `personal()`. They start from the
 * bank, with nobody to pay and nothing entered beforehand to match, so there a
 * connector may add bank lines, say what they were, and take that back. No
 * other kind of company is offered those, or can call them.
 *
 * One company's writes run one at a time, so the same request sent twice — a
 * client that timed out and tried again — finds the first one's entry.
 */
class WriteTools
{
    /** Categories of daily cash that bring money in. The rest are expenses. */
    private const CASH_IN = ['rider_collection', 'cod_collection'];

    /** @return list<McpTool> */
    public function forUser(User $user, string $companyId): array
    {
        return array_values(array_filter(
            [...$this->all(), ...$this->personal()],
            fn (McpTool $tool) => $tool->allows($user, $companyId),
        ));
    }

    public function find(string $name): ?McpTool
    {
        foreach ([...$this->all(), ...$this->personal()] as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }

    /** Why this connector may not write at all just now, or null when it may. */
    public static function refusal(McpConnection $connection): ?string
    {
        $user = $connection->user;

        return match (true) {
            ! $connection->can_write => 'This connector is read-only. A company admin can let it add and approve'
                .' entries in the app, under Settings, Claude.',
            $user->isLocked() => 'The app login this connector belongs to is locked.',
            ! $user->hasCompanyAccess($connection->company_id) => 'The person this connector belongs to no longer has'
                .' access to this company.',
            default => null,
        };
    }

    /** @return list<McpTool> */
    public function all(): array
    {
        return [
            $this->addExpenseVoucher(),
            $this->checkExpenseVoucher(),
            $this->decideExpenseVoucher(),
            $this->addEntry('income'),
            $this->addEntry('expense'),
            $this->decideEntry('income'),
            $this->decideEntry('expense'),
            $this->addRiderCash(),
            $this->decideDailyCash(),
            $this->decideRiderCollection(),
            $this->addAdvance(),
            $this->decideAdvance(),
            $this->addLeave(),
            $this->decideLeave(),
            $this->decideAttendanceCorrection(),
            $this->decideOvertime(),
            $this->decideExchangeOrder(),
        ];
    }

    /** Only for a company that is somebody's personal finances. @return list<McpTool> */
    public function personal(): array
    {
        return [$this->addBankLines(), $this->sortBankLines(), $this->undoBankLines()];
    }

    // ── Expense vouchers ────────────────────────────────────────────────────

    private function addExpenseVoucher(): McpTool
    {
        return $this->tool(
            'add_expense_voucher',
            'Add an expense voucher',
            'Raises an expense voucher, for a staff member or for the office. It starts pending: somebody has to'
                .' verify it and somebody else approve it before it becomes an expense.',
            'expense_vouchers', 'add',
            [
                'date' => self::DATE,
                'lines' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 50,
                    'description' => 'What it was for, line by line.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => ['type' => 'string', 'description' => 'What was bought, e.g. Petrol.'],
                            'amount' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'In NPR.'],
                        ],
                        'required' => ['label', 'amount'],
                        'additionalProperties' => false,
                    ],
                ],
                'staff' => ['type' => 'string', 'description' => 'Whose expense it is: full name, or staff id. Leave out only for an office expense.'],
                'category' => self::text('Optional. Expense category, by name or id.'),
                'payment_method' => self::text('Optional. What will pay it, by name or key, e.g. Cash.'),
                'notes' => self::text('Optional.'),
                'separate_from' => self::SEPARATE,
            ],
            ['date', 'lines'],
            function (array $args) {
                $date = $this->pastDay($args);
                $lines = [];
                foreach ((array) ($args['lines'] ?? []) as $line) {
                    $label = trim((string) ($line['label'] ?? ''));
                    if ($label === '') {
                        throw new \InvalidArgumentException('Every line needs a "label" and an "amount".');
                    }
                    $lines[] = ['label' => $label, 'amount' => $this->amount($line)];
                }
                if ($lines === []) {
                    throw new \InvalidArgumentException('"lines" needs at least one line.');
                }

                $total = round(array_sum(array_column($lines, 'amount')), 2);
                $staff = isset($args['staff']) ? $this->staff($args['staff']) : null;
                if (! $staff) {
                    $this->refuseAnUnnamedPerson(implode(' ', array_column($lines, 'label')).' '.($args['notes'] ?? ''), 'staff');
                }

                $this->refuseRepeat(
                    $this->on(ExpenseVoucher::class, 'date', $date)
                        ->where('status', '!=', 'rejected')
                        ->where('staff_id', $staff?->id)
                        ->where('amount', $total)
                        ->get()
                        ->filter(fn (ExpenseVoucher $v) => $this->same($v->particularsLine(), $this->lineText($lines))),
                    fn (ExpenseVoucher $v) => $v->voucher_no,
                    'voucher', $args,
                );

                $made = AppRoute::call('POST', '/expense-vouchers', [], [
                    'date' => $date,
                    'staff_id' => $staff?->id,
                    'particulars' => $lines,
                    'category_id' => isset($args['category']) ? $this->category($args['category'], 'expense')->id : null,
                    'payment_method' => isset($args['payment_method']) ? $this->method($args['payment_method'])->key : null,
                    'notes' => $args['notes'] ?? null,
                ]);

                return [
                    'done' => 'Voucher raised. It is pending until somebody verifies it and somebody else approves it.',
                    'voucher' => $this->voucher($made),
                ];
            },
        );
    }

    private function checkExpenseVoucher(): McpTool
    {
        return $this->tool(
            'check_expense_voucher',
            'Verify an expense voucher, or fail it',
            'Records that a pending voucher was checked: `verified` when the claim is genuine, `failed` when it is'
                .' not, with the reason. Whoever verifies a voucher cannot be the one who approves it, so do not'
                .' verify one that the same person means to approve.',
            'expense_vouchers', 'verify',
            [
                'voucher_no' => self::text('The voucher, e.g. EV-2026-00042.'),
                'amount' => self::EXPECTED,
                'result' => ['type' => 'string', 'enum' => ['verified', 'failed'], 'description' => 'What the check found.'],
                'reason' => self::text('Needed for failed; optional note for verified.'),
            ],
            ['voucher_no', 'amount', 'result'],
            function (array $args) {
                $voucher = $this->pendingVoucher($args);
                $failed = $this->choice($args, 'result', ['verified', 'failed']) === 'failed';

                $answer = AppRoute::call('POST', '/expense-vouchers/{id}/'.($failed ? 'fail-verification' : 'verify'),
                    ['id' => $voucher->id],
                    [$failed ? 'reason' : 'note' => $args['reason'] ?? null],
                );

                return [
                    'done' => $failed
                        ? 'Marked as failed. It cannot be approved until it is corrected and checked again.'
                        : 'Verified. Somebody else has to approve it.',
                    'voucher' => $this->voucher($answer),
                ];
            },
            final: true,
        );
    }

    private function decideExpenseVoucher(): McpTool
    {
        return $this->tool(
            'decide_expense_voucher',
            'Approve or reject an expense voucher',
            'Approves or rejects one pending voucher. Approving needs a voucher somebody else verified, a category,'
                .' and a payment method with enough in it; it writes the expense, which starts out pending.'
                .' Rejecting closes the voucher. Neither can be undone from here.',
            'expense_vouchers', 'approve',
            [
                'voucher_no' => self::text('The voucher, e.g. EV-2026-00042.'),
                'amount' => self::EXPECTED,
                'decision' => self::DECISION,
                'category' => self::text('For approving, when the voucher has none: expense category, by name or id.'),
                'payment_method' => self::text('For approving, when the voucher has none: what pays it, by name or key.'),
                'above_usual' => ['type' => 'boolean', 'description' => 'Only after being told that the claim is above what'
                    .' the rider usually spends, and the person approving has said to approve it anyway.'],
                'reason' => self::text('Why it is rejected.'),
            ],
            ['voucher_no', 'amount', 'decision'],
            function (array $args) {
                $voucher = $this->pendingVoucher($args);

                if ($this->choice($args, 'decision', ['approve', 'reject']) === 'reject') {
                    $answer = AppRoute::call('POST', '/expense-vouchers/{id}/reject', ['id' => $voucher->id],
                        ['reason' => $args['reason'] ?? null]);

                    return ['done' => 'Rejected. Nothing was posted.', 'voucher' => $this->voucher($answer)];
                }

                $this->refuseAboveUsualUnlessSaid($voucher, $args);

                // Named here rather than left to the controller, which skips
                // the funds check for a payment method it does not know.
                $method = $this->method($args['payment_method'] ?? $voucher->payment_method
                    ?? throw new \InvalidArgumentException('This voucher has no payment method yet. Say which one pays it: '
                        .$this->methodNames().'.'));

                $answer = AppRoute::call('POST', '/expense-vouchers/{id}/approve', ['id' => $voucher->id], [
                    'category_id' => isset($args['category']) ? $this->category($args['category'], 'expense')->id : null,
                    'payment_method' => $method->key,
                ]);

                return [
                    'done' => 'Approved. The expense is written and is itself pending in Expenses.',
                    'voucher' => $this->voucher($answer),
                    'expense_id' => $answer['transaction_id'] ?? null,
                ];
            },
            final: true,
        );
    }

    /**
     * A voucher above what its rider usually claims needs an admin, and the
     * voucher route enforces that. This is the other half: an admin should be
     * told before they approve one, not after, and the voucher's own record is
     * where the screen reads it from.
     */
    private function refuseAboveUsualUnlessSaid(ExpenseVoucher $voucher, array $args): void
    {
        $check = AppRoute::call('GET', '/expense-vouchers/{id}', ['id' => $voucher->id])['usual_check'] ?? null;

        if (! ($check['above_usual'] ?? false) || ($args['above_usual'] ?? false) === true) {
            return;
        }

        $why = collect($check['lines'] ?? [])
            ->filter(fn ($line) => $line['above'] ?? false)
            ->map(fn ($line) => sprintf('%s Rs %s against the usual Rs %s',
                $line['label'] ?? 'Total', number_format((float) ($line['day_total'] ?? 0), 2), number_format((float) ($line['usual'] ?? 0), 2)))
            ->implode(', ');

        throw new \InvalidArgumentException("This is above what the rider usually claims ({$why}). Tell the person"
            .' approving, and only if they still want it approved, call again with "above_usual": true.');
    }

    private function pendingVoucher(array $args): ExpenseVoucher
    {
        $no = trim((string) ($args['voucher_no'] ?? ''));
        $voucher = ExpenseVoucher::where('company_id', $this->company()->id)->where('voucher_no', $no)->first()
            ?? throw new \InvalidArgumentException("There is no voucher \"{$no}\" in this company.");

        if (! $voucher->isPending()) {
            throw new \InvalidArgumentException("Voucher {$no} was already {$voucher->status}.");
        }

        return $this->expecting($voucher, $args, (float) $voucher->amount);
    }

    private function voucher(array $v): array
    {
        return array_filter([
            'voucher_no' => $v['voucher_no'] ?? null,
            'date' => substr((string) ($v['date'] ?? ''), 0, 10),
            'staff' => $v['staff']['name'] ?? null,
            'amount' => round((float) ($v['amount'] ?? 0), 2),
            'for' => $this->lineText($v['particulars'] ?? []),
            'category' => $v['category']['name'] ?? null,
            'payment_method' => $v['payment_method'] ?? null,
            'status' => $v['status'] ?? null,
            'verification' => $v['verification_status'] ?? null,
            'verified_by' => $v['verifier']['name'] ?? null,
            'approved_by' => $v['approver']['name'] ?? null,
        ], fn ($x) => $x !== null && $x !== '');
    }

    // ── Income and expense entries ──────────────────────────────────────────

    /** @param  'income'|'expense'  $type */
    private function addEntry(string $type): McpTool
    {
        $isExpense = $type === 'expense';

        return $this->tool(
            "add_{$type}_entry",
            $isExpense ? 'Add an expense' : 'Add income',
            $isExpense
                ? 'Adds an office expense entry, pending. Not for anything a rider or staff member spent: that is'
                    .' add_expense_voucher, which has its own checks. The payment method must hold enough.'
                : 'Adds an income entry, pending. Not for COD service charges: the COD cashout writes those itself.',
            $isExpense ? 'expenses' : 'income', 'add',
            [
                'date' => self::DATE,
                'amount' => self::AMOUNT,
                'category' => self::text(ucfirst($type).' category, by name or id.'),
                'payment_method' => self::text('What it was paid '.($isExpense ? 'from' : 'into').', by name or key.'),
                'particulars' => self::text('What it was for.'),
                'reference_no' => self::text('Optional. Bill or receipt number.'),
                'separate_from' => self::SEPARATE,
            ],
            ['date', 'amount', 'category', 'payment_method', 'particulars'],
            function (array $args) use ($type, $isExpense) {
                $date = $this->pastDay($args);
                $amount = $this->amount($args);
                $what = $this->needed($args, 'particulars');

                if ($isExpense) {
                    $this->refuseAnUnnamedPerson($what, null);
                    $this->refuseRepeat(
                        $this->on(ExpenseVoucher::class, 'date', $date)
                            ->where('status', 'pending')->where('amount', $amount)->get()
                            ->filter(fn (ExpenseVoucher $v) => $this->same($v->particularsLine(), $what)
                                || collect($v->particulars)->contains(fn ($l) => $this->same($l['label'] ?? '', $what))),
                        fn (ExpenseVoucher $v) => $v->voucher_no,
                        'voucher', $args,
                    );
                }

                $reference = trim((string) ($args['reference_no'] ?? ''));
                $this->refuseRepeat(
                    $this->on(Transaction::class, 'date', $date)
                        ->where('type', $type)->where('amount', $amount)
                        ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'rejected'))
                        ->get()
                        ->filter(fn (Transaction $t) => $this->same($t->particulars, $what)
                            || ($reference !== '' && $this->same($t->reference_no, $reference))),
                    fn (Transaction $t) => $t->id,
                    'entry', $args,
                );

                $made = AppRoute::call('POST', '/transactions', [], [
                    'type' => $type,
                    'date' => $date,
                    'amount' => $amount,
                    'category_id' => $this->category($this->needed($args, 'category'), $type)->id,
                    'payment_method' => $this->method($this->needed($args, 'payment_method'))->key,
                    'particulars' => $what,
                    'reference_no' => $reference !== '' ? $reference : null,
                    'status' => 'pending',
                ]);

                return ['done' => 'Added. It is pending until somebody approves it.', 'entry' => $this->entry($made)];
            },
        );
    }

    /** @param  'income'|'expense'  $type */
    private function decideEntry(string $type): McpTool
    {
        return $this->tool(
            "decide_{$type}_entry",
            $type === 'expense' ? 'Approve or reject an expense' : 'Approve or reject income',
            "Approves or rejects one pending {$type} entry, by its id from {$type}_entries. It cannot be undone from here.",
            $type === 'expense' ? 'expenses' : 'income', 'approve',
            ['id' => self::text('The entry\'s `id`.'), 'amount' => self::EXPECTED, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'amount', 'decision'],
            function (array $args) use ($type) {
                $entry = $this->record(Transaction::class, $args, fn ($q) => $q->where('type', $type));
                $this->expecting($this->stillPending($entry, 'entry'), $args, (float) $entry->amount);

                return $this->decide($args, '/transactions/{id}', $entry->id,
                    fn (array $answer) => ['entry' => $this->entry($answer)]);
            },
            final: true,
        );
    }

    private function entry(array $t): array
    {
        return array_filter([
            'id' => $t['id'] ?? null,
            'type' => $t['type'] ?? null,
            'date' => substr((string) ($t['date'] ?? ''), 0, 10),
            'amount' => round((float) ($t['amount'] ?? 0), 2),
            'category' => $t['category']['name'] ?? null,
            'particulars' => $t['particulars'] ?? null,
            'payment_method' => $t['payment_method'] ?? null,
            'status' => $t['status'] ?? 'pending',
        ], fn ($x) => $x !== null && $x !== '');
    }

    // ── Rider cash ──────────────────────────────────────────────────────────

    private function addRiderCash(): McpTool
    {
        return $this->tool(
            'add_rider_cash',
            'Add cash a rider handed in',
            'Adds a pending daily cash entry for money a rider handed in. Only for money coming in: what a rider'
                .' spent is add_expense_voucher.',
            'daily_cash', 'add',
            [
                'staff' => self::text('The rider: full name, or staff id.'),
                'date' => self::DATE,
                'amount' => self::AMOUNT,
                'payment_method' => self::text('How it came in, by name or key.'),
                'description' => self::text('Optional.'),
                'separate_from' => self::SEPARATE,
            ],
            ['staff', 'date', 'amount', 'payment_method'],
            function (array $args) {
                $staff = $this->staff($this->needed($args, 'staff'));
                $date = $this->pastDay($args);
                $amount = $this->amount($args);

                $submitted = $this->on(DailyCollection::class, 'date', $date)
                    ->where('staff_id', $staff->id)->where('status', 'pending')->first();
                if ($submitted) {
                    throw new \InvalidArgumentException("{$staff->name} has already submitted a collection for {$date} from the"
                        ." rider app (id {$submitted->id}), waiting for approval. Approving that one writes the cash entry.");
                }

                $this->refuseRepeat(
                    $this->on(DailyCashPayment::class, 'date', $date)
                        ->where('staff_id', $staff->id)->where('amount', $amount)->where('status', '!=', 'rejected')
                        ->get(),
                    fn (DailyCashPayment $c) => $c->id,
                    'cash entry', $args,
                );

                $made = AppRoute::call('POST', '/daily-cash', [], [
                    'staff_id' => $staff->id,
                    'date' => $date,
                    'amount' => $amount,
                    'category' => self::CASH_IN[0],
                    'payment_method' => $this->method($this->needed($args, 'payment_method'))->key,
                    'description' => $args['description'] ?? null,
                    'status' => 'pending',
                ]);

                return ['done' => 'Added. It is pending until somebody approves it.', 'cash' => $this->cash($made)];
            },
        );
    }

    private function decideDailyCash(): McpTool
    {
        return $this->tool(
            'decide_daily_cash',
            'Approve or reject daily cash',
            'Approves or rejects one pending daily cash entry, by its id from daily_cash. Approved, it counts towards'
                .' the payment method\'s balance. It cannot be undone from here.',
            'daily_cash', 'approve',
            ['id' => self::text('The entry\'s `id`.'), 'amount' => self::EXPECTED, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'amount', 'decision'],
            function (array $args) {
                $cash = $this->record(DailyCashPayment::class, $args);
                $this->expecting($this->stillPending($cash, 'cash entry'), $args, (float) $cash->amount);

                return $this->decide($args, '/daily-cash/{id}', $cash->id,
                    fn (array $answer) => ['cash' => $this->cash($answer + ['staff' => ['name' => $cash->staff?->name]])]);
            },
            final: true,
        );
    }

    private function decideRiderCollection(): McpTool
    {
        return $this->tool(
            'decide_rider_collection',
            'Approve or reject a rider\'s collection',
            'Approves or rejects what a rider submitted from the rider app, by its id from cod_and_daily_cash, view'
                .' rider_collections. `amount` is the cash and Fonepay together. Approving writes the daily cash'
                .' entry. It cannot be undone from here.',
            'daily_cash', 'approve',
            ['id' => self::text('The collection\'s `id`.'), 'amount' => self::EXPECTED, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'amount', 'decision'],
            function (array $args) {
                $collection = $this->record(DailyCollection::class, $args);
                $total = round((float) $collection->cash_in + (float) $collection->fonepay_in, 2);
                $this->expecting($this->stillPending($collection, 'collection'), $args, $total);

                return $this->decide($args, '/daily-collections/{id}', $collection->id, fn (array $answer) => [
                    'collection' => [
                        'rider' => $answer['staff']['name'] ?? null,
                        'date' => substr((string) ($answer['date'] ?? ''), 0, 10),
                        'amount' => $total,
                        'status' => $answer['status'] ?? null,
                    ],
                ]);
            },
            final: true,
        );
    }

    private function cash(array $c): array
    {
        return array_filter([
            'id' => $c['id'] ?? null,
            'person' => $c['staff']['name'] ?? null,
            'date' => substr((string) ($c['date'] ?? ''), 0, 10),
            'amount' => round((float) ($c['amount'] ?? 0), 2),
            'category' => $c['category'] ?? null,
            'payment_method' => $c['payment_method'] ?? null,
            'status' => $c['status'] ?? null,
        ], fn ($x) => $x !== null && $x !== '');
    }

    // ── Advances ────────────────────────────────────────────────────────────

    private function addAdvance(): McpTool
    {
        return $this->tool(
            'add_staff_advance',
            'Add a staff advance',
            'Records an advance for a staff member, waiting for an admin to approve it. The app\'s advance limit'
                .' applies, and going over it can only be done in the app. The payment method must hold enough, and'
                .' its balance goes down as soon as the advance is recorded.',
            'advances', 'add',
            [
                'staff' => self::text('Who it is for: full name, or staff id.'),
                'date' => self::DATE,
                'amount' => self::AMOUNT,
                'payment_method' => self::text('What pays it, by name or key.'),
                'reason' => self::text('Optional.'),
                'separate_from' => self::SEPARATE,
            ],
            ['staff', 'date', 'amount', 'payment_method'],
            function (array $args) {
                $staff = $this->staff($this->needed($args, 'staff'));
                $date = $this->pastDay($args);
                $amount = $this->amount($args);

                $this->refuseRepeat(
                    $this->on(AdvancePayment::class, 'date', $date)
                        ->where('staff_id', $staff->id)->where('amount', $amount)->where('status', '!=', 'cancelled')
                        ->get(),
                    fn (AdvancePayment $a) => $a->id,
                    'advance', $args,
                );

                $made = AppRoute::call('POST', '/advance-payments', [], [
                    'staff_id' => $staff->id,
                    'date' => $date,
                    'amount' => $amount,
                    'payment_method' => $this->method($this->needed($args, 'payment_method'))->key,
                    'reason' => $args['reason'] ?? null,
                    'status' => 'pending',
                ]);

                return ['done' => 'Recorded. It is waiting for an admin to approve it.', 'advance' => $this->advance($made, $staff->name)];
            },
        );
    }

    private function decideAdvance(): McpTool
    {
        return $this->tool(
            'decide_staff_advance',
            'Approve or reject a staff advance',
            'Approves or rejects one advance nobody has approved yet, by its id from advances_outstanding. Rejecting'
                .' cancels it. It cannot be undone from here.',
            'advances', 'approve',
            ['id' => self::text('The advance\'s `id`.'), 'amount' => self::EXPECTED, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'amount', 'decision'],
            function (array $args) {
                /** @var AdvancePayment $advance */
                $advance = $this->record(AdvancePayment::class, $args);
                if ($advance->approved_at) {
                    throw new \InvalidArgumentException('This advance was already approved.');
                }
                // `pending` on an advance means not recovered yet, not
                // undecided; once anything is recovered it has plainly been paid.
                if ($advance->status !== 'pending') {
                    throw new \InvalidArgumentException("This advance is already {$advance->status}.");
                }
                $this->expecting($advance, $args, (float) $advance->amount);

                return $this->decide($args, '/advance-payments/{id}', $advance->id,
                    fn (array $answer) => ['advance' => $this->advance($answer, $advance->staff?->name)]);
            },
            final: true,
        );
    }

    private function advance(array $a, ?string $name): array
    {
        return array_filter([
            'id' => $a['id'] ?? null,
            'staff' => $name,
            'date' => substr((string) ($a['date'] ?? ''), 0, 10),
            'amount' => round((float) ($a['amount'] ?? 0), 2),
            'payment_method' => $a['payment_method'] ?? null,
            'status' => $a['status'] ?? null,
            'approved' => ! empty($a['approved_at']),
        ], fn ($x) => $x !== null && $x !== '');
    }

    // ── Leave and attendance ────────────────────────────────────────────────

    private function addLeave(): McpTool
    {
        return $this->tool(
            'add_leave_request',
            'Add a leave request',
            'Enters leave for a staff member, pending until somebody approves it.',
            'attendance', 'add',
            [
                'staff' => self::text('Who it is for: full name, or staff id.'),
                'from' => self::text('First day of leave (YYYY-MM-DD).'),
                'to' => self::text('Last day of leave (YYYY-MM-DD).'),
                'half_day' => ['type' => 'string', 'enum' => ['first_half', 'second_half'], 'description' => 'Optional, for a single day: which half.'],
                'type' => ['type' => 'string', 'enum' => ['personal', 'sick', 'emergency', 'other'], 'description' => 'Defaults to personal.'],
                'reason' => self::text('Optional.'),
            ],
            ['staff', 'from', 'to'],
            function (array $args) {
                $staff = $this->staff($this->needed($args, 'staff'));
                $from = $this->day($args, 'from');
                $to = $this->day($args, 'to');

                $clash = LeaveRequest::where('company_id', $this->company()->id)
                    ->where('staff_id', $staff->id)->where('status', '!=', 'rejected')
                    ->whereDateUpTo('start_date', $to)->whereDateFrom('end_date', $from)
                    ->first();
                if ($clash) {
                    throw new \InvalidArgumentException("{$staff->name} already has {$clash->status} leave from "
                        .$clash->start_date->toDateString().' to '.$clash->end_date->toDateString().'.');
                }

                $made = AppRoute::call('POST', '/leave-requests', [], [
                    'staff_id' => $staff->id,
                    'start_date' => $from,
                    'end_date' => $to,
                    'is_half_day' => isset($args['half_day']),
                    'half_day_period' => $args['half_day'] ?? null,
                    'leave_type' => $args['type'] ?? 'personal',
                    'reason' => $args['reason'] ?? null,
                    'status' => 'pending',
                ]);

                return ['done' => 'Added. It is pending until somebody approves it.', 'leave' => $this->leave($made)];
            },
        );
    }

    private function decideLeave(): McpTool
    {
        return $this->tool(
            'decide_leave_request',
            'Approve or reject leave',
            'Approves or rejects one pending leave request, by its id from people_and_pay, view leave_requests.'
                .' Approving marks those days as leave on the attendance sheet. It cannot be undone from here.',
            'attendance', 'approve',
            ['id' => self::text('The request\'s `id`.'), 'staff' => self::WHOSE, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'staff', 'decision'],
            function (array $args) {
                /** @var LeaveRequest $leave */
                $leave = $this->record(LeaveRequest::class, $args);
                $this->stillPending($leave, 'leave request');
                $this->belongingTo($leave->staff_id, $args);

                return $this->decide($args, '/leave-requests/{id}', $leave->id,
                    fn (array $answer) => ['leave' => $this->leave($answer)]);
            },
            final: true,
        );
    }

    private function leave(array $l): array
    {
        return array_filter([
            'id' => $l['id'] ?? null,
            'staff' => $l['staff']['name'] ?? null,
            'from' => substr((string) ($l['start_date'] ?? ''), 0, 10),
            'to' => substr((string) ($l['end_date'] ?? ''), 0, 10),
            'days' => isset($l['days_count']) ? (float) $l['days_count'] : null,
            'type' => $l['leave_type'] ?? null,
            'status' => $l['status'] ?? null,
        ], fn ($x) => $x !== null && $x !== '');
    }

    private function decideAttendanceCorrection(): McpTool
    {
        return $this->tool(
            'decide_attendance_correction',
            'Approve or reject an attendance correction',
            'Approves or rejects one pending correction, by its id from people_and_pay, view attendance_corrections.'
                .' Approving changes that day on the attendance sheet. It cannot be undone from here.',
            'attendance', 'approve',
            ['id' => self::text('The correction\'s `id`.'), 'staff' => self::WHOSE, 'decision' => self::DECISION,
                'reason' => self::text('Why it is rejected.')],
            ['id', 'staff', 'decision'],
            function (array $args) {
                /** @var AttendanceChangeRequest $change */
                $change = $this->record(AttendanceChangeRequest::class, $args);
                $this->stillPending($change, 'correction');
                $this->belongingTo($change->attendance?->staff_id, $args);

                return $this->decide($args, '/attendance/change-requests/{id}', $change->id, fn (array $answer) => [
                    'correction' => [
                        'staff' => $answer['attendance']['staff']['name'] ?? null,
                        'date' => substr((string) ($answer['attendance']['date'] ?? ''), 0, 10),
                        'changes' => $answer['requested_changes'] ?? null,
                        'status' => $answer['status'] ?? null,
                    ],
                ]);
            },
            final: true,
        );
    }

    private function decideOvertime(): McpTool
    {
        return $this->tool(
            'decide_overtime',
            'Approve or reject overtime',
            'Approves or rejects the overtime on one day, by that day\'s id from people_and_pay, view attendance_days.'
                .' Approved overtime is paid with the salary.',
            'attendance', 'approve',
            [
                'id' => self::text('The attendance day\'s `id`.'),
                'staff' => self::WHOSE,
                'overtime_minutes' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The overtime minutes that day shows. Refused if it has changed.'],
                'decision' => self::DECISION,
                'approve_minutes' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional, to approve only part of it.'],
            ],
            ['id', 'staff', 'overtime_minutes', 'decision'],
            function (array $args) {
                /** @var Attendance $day */
                $day = $this->record(Attendance::class, $args);
                $this->belongingTo($day->staff_id, $args);
                if ((int) $day->overtime_minutes !== (int) ($args['overtime_minutes'] ?? 0)) {
                    throw new \InvalidArgumentException("That day now shows {$day->overtime_minutes} overtime minutes. Look again before deciding.");
                }
                if (in_array($day->overtime_status, ['approved', 'rejected'], true)) {
                    throw new \InvalidArgumentException("The overtime on that day was already {$day->overtime_status}.");
                }

                $approve = $this->choice($args, 'decision', ['approve', 'reject']) === 'approve';
                $answer = AppRoute::call('POST', '/attendance/{id}/overtime', ['id' => $day->id], [
                    'action' => $approve ? 'approve' : 'reject',
                    'minutes' => $approve ? ($args['approve_minutes'] ?? null) : null,
                ]);

                return [
                    'done' => $approve ? 'Approved.' : 'Rejected.',
                    'overtime' => [
                        'staff' => $answer['staff']['name'] ?? null,
                        'date' => substr((string) ($answer['date'] ?? ''), 0, 10),
                        'approved_minutes' => $answer['overtime_approved_minutes'] ?? 0,
                        'status' => $answer['overtime_status'] ?? null,
                    ],
                ];
            },
            final: true,
        );
    }

    // ── Exchange orders ─────────────────────────────────────────────────────

    private function decideExchangeOrder(): McpTool
    {
        return $this->tool(
            'decide_exchange_order',
            'Verify or reject an exchange order',
            'Verifies or rejects one pending exchange parcel a rider logged, by its code from dms_and_ncm, view'
                .' exchange_orders. It cannot be undone from here.',
            'exchange_orders', 'approve',
            [
                'code' => self::text('The exchange code the rider was given.'),
                'decision' => ['type' => 'string', 'enum' => ['verify', 'reject'], 'description' => 'What was decided.'],
                'reason' => self::text('Optional comment.'),
            ],
            ['code', 'decision'],
            function (array $args) {
                $code = $this->needed($args, 'code');
                $order = ExchangeOrder::where('company_id', $this->company()->id)->where('code', $code)->first()
                    ?? throw new \InvalidArgumentException("There is no exchange order \"{$code}\" in this company.");
                $this->stillPending($order, 'exchange order');

                $decision = $this->choice($args, 'decision', ['verify', 'reject']);
                $answer = AppRoute::call('POST', "/exchange-orders/{id}/{$decision}", ['id' => $order->id],
                    ['review_comment' => $args['reason'] ?? null]);

                return [
                    'done' => $decision === 'verify' ? 'Verified.' : 'Rejected.',
                    'exchange_order' => [
                        'code' => $answer['code'] ?? $code,
                        'vendor' => $answer['vendor_name'] ?? null,
                        'rider' => $answer['staff']['name'] ?? null,
                        'status' => $answer['status'] ?? null,
                    ],
                ];
            },
            final: true,
        );
    }

    // ── Bank lines, for books that start from the bank ──────────────────────

    private function addBankLines(): McpTool
    {
        return $this->tool(
            'add_bank_lines',
            'Add bank statement lines',
            'Puts lines on a bank account as the bank reported them, up to 200 a call. A line already there is'
                .' skipped, so the same days can be sent again. Give the balance after each line where the bank does.'
                .' It adds no income or expense: sort_bank_lines does that.',
            'bank_recon', 'add',
            [
                'bank_account' => self::text('The bank account, by name or id.'),
                'name' => self::text('Optional. Where the lines came from, e.g. Bank mails, December.'),
                'lines' => [
                    'type' => 'array', 'minItems' => 1, 'maxItems' => 200,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'date' => self::DATE,
                            'description' => ['type' => 'string', 'description' => 'As the bank wrote it.'],
                            'out' => ['type' => 'number', 'minimum' => 0, 'description' => 'What left the account.'],
                            'in' => ['type' => 'number', 'minimum' => 0, 'description' => 'What came into it.'],
                            'balance' => ['type' => 'number', 'description' => 'Optional. The balance after it.'],
                        ],
                        'required' => ['date', 'description'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            ['bank_account', 'lines'],
            function (array $args) {
                $account = $this->bankAccount($this->needed($args, 'bank_account'));
                $lines = (array) ($args['lines'] ?? []);
                if (count($lines) > 200) {
                    throw new \InvalidArgumentException('At most 200 lines at a time. Nothing was added.');
                }

                $made = AppRoute::call('POST', '/bank-reconciliation/lines', [], [
                    'bank_account_id' => $account->id,
                    'name' => $args['name'] ?? 'Added through a connector',
                    'lines' => array_map(fn ($line) => [
                        'date' => $this->pastDay((array) $line),
                        'description' => $this->needed((array) $line, 'description'),
                        'debit' => $line['out'] ?? null,
                        'credit' => $line['in'] ?? null,
                        'balance' => $line['balance'] ?? null,
                    ], array_values($lines)),
                ]);

                return [
                    'done' => "{$made['added']} added, {$made['already_there']} were already there.",
                    'import' => $made['import_batch_id'],
                ];
            },
            personal: true,
        );
    }

    private function sortBankLines(): McpTool
    {
        return $this->tool(
            'sort_bank_lines',
            'Say what bank lines were for',
            'Turns every open line on one bank account that fits into income or expense under one category, or into'
                .' transfers with another account of the same owner. Call it first without `lines` and `total`: it'
                .' changes nothing and answers how many fit, what they add up to, and examples. Show the person those,'
                .' and call again with both figures. Lines that look like an entry typed in by hand are left open and'
                .' listed apart, so that nothing counts twice.',
            'bank_recon', 'edit',
            [
                'bank_account' => self::text('The bank account, by name or id.'),
                'direction' => ['type' => 'string', 'enum' => ['in', 'out'], 'description' => 'Money coming in, or going out.'],
                'contains' => self::text('Words in the line, e.g. a shop\'s name as the bank writes it. Leave out for every line of those days.'),
                'from' => self::text('Optional. First day, YYYY-MM-DD.'),
                'to' => self::text('Optional. Last day, YYYY-MM-DD.'),
                'category' => self::text('The income or expense category, by name or id.'),
                'transfer_with' => self::text('Instead of a category: the account at the other end, by payment method.'),
                'lines' => ['type' => 'integer', 'minimum' => 1, 'description' => 'How many lines the person was shown.'],
                'total' => ['type' => 'number', 'description' => 'What they add up to, in NPR, as the person was shown.'],
                'approve' => ['type' => 'boolean', 'description' => 'Enter them as approved rather than pending, when the person asked for that.'],
            ],
            ['bank_account', 'direction'],
            function (array $args) {
                $direction = $this->choice($args, 'direction', ['in', 'out']);
                $which = [
                    'bank_account_id' => $this->bankAccount($this->needed($args, 'bank_account'))->id,
                    'direction' => $direction,
                    'contains' => $args['contains'] ?? null,
                    'from' => isset($args['from']) ? $this->day($args, 'from') : null,
                    'to' => isset($args['to']) ? $this->day($args, 'to') : null,
                ];
                if (isset($args['category'], $args['transfer_with'])) {
                    throw new \InvalidArgumentException('A line is either under a category or a transfer, not both.');
                }

                if (! isset($args['lines'], $args['total'])) {
                    return ['done' => 'Nothing was changed. These are the open lines that fit.']
                        + AppRoute::call('GET', '/bank-reconciliation/sort-preview', [], $which);
                }

                $as = isset($args['transfer_with'])
                    ? ['other_method' => $this->method($args['transfer_with'])->key]
                    : ['category_id' => $this->category($this->needed($args, 'category'), $direction === 'in' ? 'income' : 'expense')->id];

                $sort = AppRoute::call('POST', '/bank-reconciliation/sort', [], $which + $as + [
                    'lines' => $args['lines'], 'total' => $args['total'], 'approve' => $args['approve'] ?? null,
                ]);

                return [
                    'done' => "{$sort['line_count']} lines sorted. undo_bank_lines with this id takes them back.",
                    'sort' => $sort['id'], 'kind' => $sort['kind'], 'total' => (float) $sort['total'],
                ];
            },
            personal: true,
        );
    }

    /**
     * The one thing here that removes anything, and only what the two above
     * put there: a sort's own entries, or lines nobody has used yet.
     */
    private function undoBankLines(): McpTool
    {
        return $this->tool(
            'undo_bank_lines',
            'Take back sorted or added bank lines',
            'Takes back one sort_bank_lines (its entries go and its lines are open again) or one add_bank_lines or'
                .' statement upload (its lines go, as long as none is sorted or matched). It takes nothing else back.',
            'bank_recon', 'delete',
            [
                'sort' => self::text('The id sort_bank_lines gave.'),
                'import' => self::text('Or the id add_bank_lines gave.'),
                'lines' => ['type' => 'integer', 'description' => 'How many lines it covers. Refused if it is another number.'],
            ],
            ['lines'],
            function (array $args) {
                if (isset($args['sort']) === isset($args['import'])) {
                    throw new \InvalidArgumentException('Give either "sort" or "import".');
                }
                $isSort = isset($args['sort']);
                $batch = $isSort
                    ? $this->record(BankSort::class, ['id' => $args['sort']])
                    : $this->record(ImportBatch::class, ['id' => $args['import']]);
                $covers = $isSort ? $batch->line_count : $batch->bankTransactions()->count();
                if ((int) ($args['lines'] ?? 0) !== $covers) {
                    throw new \InvalidArgumentException("This covers {$covers} lines. Nothing was changed; look again.");
                }

                $isSort
                    ? AppRoute::call('DELETE', '/bank-reconciliation/sorts/{sortId}', ['sortId' => $batch->id])
                    : AppRoute::call('DELETE', '/bank-reconciliation/imports/{batchId}', ['batchId' => $batch->id]);

                return ['done' => $isSort ? "Taken back. {$covers} lines are open again." : "Taken back. {$covers} lines are gone."];
            },
            final: true,
            personal: true,
        );
    }

    private function bankAccount(string $which): BankAccount
    {
        return $this->oneOf(BankAccount::where('company_id', $this->company()->id)->get(), $which, 'bank account',
            fn (BankAccount $a) => [$a->id, $a->account_name, $a->bank_name], fn (BankAccount $a) => "{$a->account_name} ({$a->id})");
    }

    // ── Shared pieces ───────────────────────────────────────────────────────

    private const DATE = ['type' => 'string', 'description' => 'The day it happened (YYYY-MM-DD). Not in the future.'];

    private const AMOUNT = ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'In NPR.'];

    private const EXPECTED = ['type' => 'number', 'description' => 'The amount in NPR as the record shows it. Refused if the record says otherwise.'];

    private const DECISION = ['type' => 'string', 'enum' => ['approve', 'reject'], 'description' => 'What was decided.'];

    private const WHOSE = ['type' => 'string', 'description' => 'Whose it is: full name, or staff id. Refused if it is somebody else\'s.'];

    private const SEPARATE = ['type' => 'string', 'description' => 'Only after being refused because one like it exists, and the'
        .' person has said this is a second one: the reference the refusal gave.'];

    private static function text(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @param  Closure(array<string, mixed>): array<string, mixed>  $work
     */
    private function tool(string $name, string $title, string $about, string $module, string $action,
        array $properties, array $required, Closure $work, bool $final = false, bool $personal = false): McpTool
    {
        return new McpTool(
            name: $name,
            title: $title,
            description: $about.' Amounts are in NPR. '.($personal ? 'Show' : 'One record a call: show').' the person what will be'
                .' changed and get their yes for this one before calling. It is recorded in the audit log as done through'
                .' this connector.',
            inputSchema: [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
            module: $module,
            action: $action,
            permission: null,
            handler: fn (array $args) => $this->oneAtATime(function () use ($args, $properties, $work) {
                if ($unknown = array_diff(array_keys($args), array_keys($properties))) {
                    throw new \InvalidArgumentException('There is no "'.implode('", "', $unknown).'" here, so nothing was changed.');
                }

                return $work(array_filter($args, fn ($v) => $v !== null && $v !== ''));
            }),
            writes: true,
            final: $final,
            onlyFor: $personal ? 'personal' : null,
        );
    }

    private function oneAtATime(Closure $work): array
    {
        try {
            return Cache::lock('mcp-writes:'.$this->company()->id, 60)->block(15, $work);
        } catch (LockTimeoutException) {
            throw new \InvalidArgumentException('Another change is still being made. Nothing was changed; try again in a minute.');
        }
    }

    /** Approve or reject through the route that ends in the word. */
    private function decide(array $args, string $uri, string $id, Closure $describe): array
    {
        $decision = $this->choice($args, 'decision', ['approve', 'reject']);
        $answer = AppRoute::call('POST', "{$uri}/{$decision}", ['id' => $id],
            $decision === 'reject' ? ['reason' => $args['reason'] ?? null] : []);

        return ['done' => $decision === 'approve' ? 'Approved.' : 'Rejected.'] + $describe($answer);
    }

    private function company(): Company
    {
        return app('currentCompany');
    }

    /**
     * One day's records, newest first.
     *
     * @param  class-string<Model>  $model
     */
    private function on(string $model, string $column, string $day): mixed
    {
        return $model::where('company_id', $this->company()->id)->whereDateOn($column, $day)
            ->latest('created_at')->orderByDesc('id');
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    private function record(string $model, array $args, ?Closure $narrow = null): Model
    {
        $id = $this->needed($args, 'id');
        $query = $model::where('company_id', $this->company()->id)->whereKey($id);

        return ($narrow ? $narrow($query) : $query)->first()
            ?? throw new \InvalidArgumentException("There is nothing with the id \"{$id}\" here.");
    }

    /** The app's own approve buttons will re-approve a decided row. This does not. */
    private function stillPending(Model $record, string $what): Model
    {
        $status = $record->getAttribute('status');

        if ($status !== null && $status !== 'pending') {
            throw new \InvalidArgumentException("This {$what} was already {$status}.");
        }

        return $record;
    }

    /**
     * @template T of Model
     *
     * @param  T  $record
     * @return T
     */
    private function expecting(Model $record, array $args, float $actual): Model
    {
        if (! is_numeric($args['amount'] ?? null)) {
            throw new \InvalidArgumentException('"amount" is needed: the amount being decided on.');
        }
        if (abs((float) $args['amount'] - $actual) > 0.005) {
            throw new \InvalidArgumentException('This is for Rs '.number_format($actual, 2).', not Rs '
                .number_format((float) $args['amount'], 2).'. Nothing was changed; look again before deciding.');
        }

        return $record;
    }

    private function belongingTo(mixed $staffId, array $args): void
    {
        $staff = $this->staff($this->needed($args, 'staff'), mayHaveLeft: true);

        if ((string) $staff->id !== (string) $staffId) {
            throw new \InvalidArgumentException("This is not {$staff->name}'s. Nothing was changed; look again before deciding.");
        }
    }

    private function needed(array $args, string $key): string
    {
        $value = $args[$key] ?? null;

        if (! is_scalar($value) || trim((string) $value) === '') {
            throw new \InvalidArgumentException("\"{$key}\" is needed.");
        }

        return trim((string) $value);
    }

    /** @param  list<string>  $choices */
    private function choice(array $args, string $key, array $choices): string
    {
        $value = $args[$key] ?? null;

        if (! in_array($value, $choices, true)) {
            throw new \InvalidArgumentException("\"{$key}\" is ".implode(' or ', $choices).'.');
        }

        return $value;
    }

    private function amount(array $args): float
    {
        $amount = $args['amount'] ?? null;

        if (! is_numeric($amount) || round((float) $amount, 2) <= 0) {
            throw new \InvalidArgumentException('"amount" has to be more than zero.');
        }

        return round((float) $amount, 2);
    }

    private function day(array $args, string $key = 'date'): string
    {
        $value = $args[$key] ?? null;
        $parsed = is_string($value) ? \DateTime::createFromFormat('!Y-m-d', $value) : false;

        if (! $parsed || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException("\"{$key}\" must be a date as YYYY-MM-DD.");
        }

        return $value;
    }

    private function pastDay(array $args): string
    {
        $day = $this->day($args);

        if ($day > $this->company()->today()->toDateString()) {
            throw new \InvalidArgumentException("{$day} has not happened yet.");
        }

        return $day;
    }

    /**
     * Matched whole, or not at all. "Ram" for one of three Rams would put
     * somebody else's money on somebody's record, so a near miss lists who
     * there is instead of choosing.
     */
    private function staff(string $who, bool $mayHaveLeft = false): Staff
    {
        $people = Staff::where('company_id', $this->company()->id)
            ->when(! $mayHaveLeft, fn ($q) => $q->where('is_active', true))
            ->get(['id', 'name', 'position', 'is_active']);

        return $this->oneOf($people, $who, 'staff member', fn (Staff $s) => [$s->id, $s->name], fn (Staff $s) => "{$s->name} ({$s->id})");
    }

    private function category(string $which, string $type): Category
    {
        $categories = Category::where('company_id', $this->company()->id)->where('type', $type)->get();

        return $this->oneOf($categories, $which, "{$type} category", fn (Category $c) => [$c->id, $c->name], fn (Category $c) => $c->name);
    }

    private function method(string $which): PaymentMethod
    {
        return $this->oneOf($this->methods(), $which, 'payment method',
            fn (PaymentMethod $m) => [$m->key, $m->label], fn (PaymentMethod $m) => $m->label);
    }

    /** @return Collection<int, PaymentMethod> */
    private function methods(): Collection
    {
        return PaymentMethod::where('company_id', $this->company()->id)->where('is_active', true)->orderBy('label')->get();
    }

    private function methodNames(): string
    {
        return $this->methods()->pluck('label')->implode(', ');
    }

    /**
     * @template T of Model
     *
     * @param  Collection<int, T>  $all
     * @return T
     */
    private function oneOf(Collection $all, string $which, string $what, Closure $names, Closure $show): Model
    {
        $exact = $all->filter(fn ($m) => collect($names($m))->contains(fn ($name) => $this->same($name, $which)));

        if ($exact->count() === 1) {
            return $exact->first();
        }

        $near = $exact->isNotEmpty()
            ? $exact
            : $all->filter(fn ($m) => collect($names($m))->contains(
                fn ($name) => str_contains($this->plain($name), $this->plain($which))
            ));
        $near = $near->isEmpty() && $all->count() <= 40 ? $all : $near;

        throw new \InvalidArgumentException(
            ($exact->isNotEmpty() ? "More than one {$what} is called \"{$which}\"" : "There is no {$what} called exactly \"{$which}\"")
            .($near->isNotEmpty() ? '. There is: '.$near->take(40)->map($show)->implode(', ') : '').'. Nothing was changed.'
        );
    }

    /**
     * A person named in the text but not in the field is how a rider's petrol
     * would become an office expense, past the voucher's checks.
     */
    private function refuseAnUnnamedPerson(string $text, ?string $field): void
    {
        $text = ' '.$this->plain($text).' ';

        $named = Staff::where('company_id', $this->company()->id)->where('is_active', true)->get(['id', 'name'])
            ->first(fn (Staff $s) => str_contains($this->plain($s->name), ' ') && str_contains($text, ' '.$this->plain($s->name).' '));

        if ($named) {
            throw new \InvalidArgumentException($field
                ? "This names {$named->name}. Put them in \"{$field}\", so the voucher is checked as theirs."
                : "This names {$named->name}, so it is a staff expense. Raise it with add_expense_voucher instead.");
        }
    }

    /**
     * @param  Collection<int, Model>  $alike  newest first
     * @param  Closure(mixed): string  $reference
     */
    private function refuseRepeat(Collection $alike, Closure $reference, string $what, array $args): void
    {
        if ($alike->isEmpty()) {
            return;
        }

        // The newest has to be the one named, so that a request sent twice with
        // the same exemption is caught by the entry the first of them made.
        $newest = (string) $reference($alike->first());
        if ($newest !== '' && ($args['separate_from'] ?? null) === $newest) {
            return;
        }

        throw new \InvalidArgumentException("There is already a {$what} like this: {$newest}. Nothing was added. If the person"
            ." says this is a second, separate one, call again with \"separate_from\": \"{$newest}\".");
    }

    private function lineText(array $lines): string
    {
        return collect($lines)->map(fn ($l) => trim((string) ($l['label'] ?? '')))->filter()->implode(', ');
    }

    private function same(mixed $a, mixed $b): bool
    {
        return $this->plain($a) !== '' && $this->plain($a) === $this->plain($b);
    }

    private function plain(mixed $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower((string) $text)));
    }
}

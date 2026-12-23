<?php

namespace App\Services;

use App\Models\AdvancePayment;
use App\Models\Company;
use App\Models\ExpenseVoucher;
use App\Models\Transaction;
use App\Services\Accounting\ProfitLossReport;
use Illuminate\Support\Collection;

/**
 * One company's profit, expenses, waiting vouchers and advances, for a phone.
 *
 * Read by whoever holds a phone link, so every field is named one by one:
 * staff names are here, because "who" is the point of an advance or a voucher,
 * but no note, reason, particulars, phone or account number is.
 */
class PhoneMoneyFigures
{
    /** The latest rows sent of each list. The totals always cover every row. */
    private const ROWS = 15;

    private const PEOPLE = 40;

    public function __construct(private readonly ProfitLossReport $report) {}

    /** @return array{profit: array, expenses: array, vouchers: array, advances: array} */
    public function for(Company $company): array
    {
        // "This month" as the Profit & Loss page means it: the 1st to today, in Nepal.
        $today = now('Asia/Kathmandu');
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->toDateString();

        return [
            'profit' => $this->profit($company, $from, $to),
            'expenses' => $this->expenses($company, $from, $to),
            'vouchers' => $this->vouchers($company),
            'advances' => $this->advances($company),
        ];
    }

    /** The same class the Profit & Loss page asks, so the two cannot disagree. */
    private function profit(Company $company, string $from, string $to): array
    {
        $page = $this->report->summary($company->id, $from, $to);

        return [
            'from' => $from,
            'to' => $to,
            'income' => round((float) $page['income']['total'], 2),
            'expenses' => round((float) $page['expense']['total'], 2),
            'advances' => round((float) $page['deductions']['advances'], 2),
            'salaries' => round((float) $page['deductions']['salaries'], 2),
            'net' => round((float) $page['net_profit'], 2),
        ];
    }

    private function expenses(Company $company, string $from, string $to): array
    {
        $rows = fn () => Transaction::where('company_id', $company->id)
            ->where('type', 'expense')
            ->whereBetween('date', [$from, $to]);

        return [
            'count' => $rows()->count(),
            'total' => round((float) $rows()->sum('amount'), 2),
            'latest' => $rows()->with('category:id,name')
                ->orderByDesc('date')->orderByDesc('created_at')->limit(self::ROWS)->get()
                ->map(fn (Transaction $t) => [
                    'id' => $t->id,
                    'on' => $t->date->toDateString(),
                    'name' => $t->category?->name ?? 'Expense',
                    'amount' => round((float) $t->amount, 2),
                    'status' => $t->status,
                ])->all(),
        ];
    }

    /** Every voucher still pending, however old: a forgotten one is the one to see. */
    private function vouchers(Company $company): array
    {
        $rows = fn () => ExpenseVoucher::where('company_id', $company->id)->where('status', 'pending');
        $stages = $rows()->toBase()
            ->selectRaw('verification_status as stage, COUNT(*) as n, COALESCE(SUM(amount), 0) as total')
            ->groupBy('verification_status')->get()
            ->groupBy(fn ($r) => $this->stage($r->stage));
        $of = fn (?Collection $group) => [
            'count' => (int) ($group?->sum('n') ?? 0),
            'total' => round((float) ($group?->sum('total') ?? 0), 2),
        ];

        return [
            ...$of($stages->flatten(1)),
            'verify' => $of($stages->get('verify')),
            'approve' => $of($stages->get('approve')),
            'failed' => $of($stages->get('failed')),
            'latest' => $rows()->with('staff:id,name')
                ->orderByDesc('date')->orderByDesc('created_at')->limit(self::ROWS)->get()
                ->map(fn (ExpenseVoucher $v) => [
                    'id' => $v->id,
                    'on' => $v->date?->toDateString(),
                    'name' => $v->staff?->name ?? 'Office',
                    'amount' => round((float) $v->amount, 2),
                    'stage' => $this->stage($v->verification_status),
                ])->all(),
        ];
    }

    /** What a pending voucher waits for: a check, an approval, or a correction. */
    private function stage(?string $verification): string
    {
        return match ($verification) {
            ExpenseVoucher::VERIFICATION_VERIFIED => 'approve',
            ExpenseVoucher::VERIFICATION_FAILED => 'failed',
            default => 'verify',
        };
    }

    /** What each person still owes, staff who have left included: they owe it too. */
    private function advances(Company $company): array
    {
        $people = AdvancePayment::where('company_id', $company->id)
            ->whereIn('status', ['pending', 'partial'])->with('staff:id,name')->get()
            ->groupBy('staff_id')
            ->map(fn (Collection $own) => [
                'id' => $own->first()->staff_id,
                'name' => $own->first()->staff?->name ?? 'Unknown',
                'left' => round((float) $own->sum(fn (AdvancePayment $a) => $a->remaining), 2),
                'on' => $own->max(fn (AdvancePayment $a) => $a->date->toDateString()),
            ])
            ->filter(fn (array $p) => $p['left'] > 0)
            ->sort(fn (array $a, array $b) => [$b['left'], $a['name']] <=> [$a['left'], $b['name']])
            ->values();

        return [
            'count' => $people->count(),
            'total' => round((float) $people->sum('left'), 2),
            'people' => $people->take(self::PEOPLE)->all(),
        ];
    }

    /** Made-up figures in the same shape. It reads nothing from the database. */
    public function example(float $size = 1): array
    {
        $today = now('Asia/Kathmandu');
        $on = fn (int $daysAgo) => $today->copy()->subDays($daysAgo)->toDateString();
        $n = fn (float $amount) => round($amount * $size, 2);
        $sum = fn (int $count, float $total) => ['count' => $count, 'total' => $n($total)];
        $expense = fn (string $id, int $ago, string $name, float $amount, string $status = 'approved') => [
            'id' => $id, 'on' => $on($ago), 'name' => $name, 'amount' => $n($amount), 'status' => $status,
        ];
        $voucher = fn (string $id, int $ago, string $name, float $amount, string $stage) => [
            'id' => $id, 'on' => $on($ago), 'name' => $name, 'amount' => $n($amount), 'stage' => $stage,
        ];
        $person = fn (string $id, int $ago, string $name, float $left) => [
            'id' => $id, 'name' => $name, 'left' => $n($left), 'on' => $on($ago),
        ];

        return [
            'profit' => [
                'from' => $today->copy()->startOfMonth()->toDateString(), 'to' => $today->toDateString(),
                'income' => $n(412600), 'expenses' => $n(96450), 'advances' => $n(18000),
                'salaries' => $n(145000), 'net' => $n(153150),
            ],
            'expenses' => [
                ...$sum(6, 96450),
                'latest' => [
                    $expense('e1', 0, 'Fuel', 6450, 'pending'), $expense('e2', 0, 'Packing material', 12800),
                    $expense('e3', 0, 'Office rent', 45000), $expense('e4', 0, 'Internet', 2200),
                    $expense('e5', 0, 'Vehicle repair', 18500), $expense('e6', 0, 'Marketing', 11500, 'pending'),
                ],
            ],
            'vouchers' => [
                ...$sum(4, 5350),
                'verify' => $sum(2, 2150), 'approve' => $sum(1, 2400), 'failed' => $sum(1, 800),
                'latest' => [
                    $voucher('v1', 0, 'Example Rider', 650, 'verify'), $voucher('v2', 1, 'Sample Rider', 1500, 'verify'),
                    $voucher('v3', 2, 'Example Rider', 2400, 'approve'), $voucher('v4', 4, 'Test Rider', 800, 'failed'),
                ],
            ],
            'advances' => [
                ...$sum(3, 27500),
                'people' => [
                    $person('p1', 5, 'Example Rider', 15000), $person('p2', 12, 'Sample Rider', 8500),
                    $person('p3', 33, 'Test Rider', 4000),
                ],
            ],
        ];
    }
}

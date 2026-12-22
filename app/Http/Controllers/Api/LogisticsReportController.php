<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\DailyCashPayment;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Logistics-specific reports: COD reconciliation (vendor + rider),
 * delivery profitability, and per-vehicle running costs.
 */
class LogisticsReportController extends Controller
{
    /**
     * COD reconciliation — ties together what riders collected, what was
     * cashed out to vendors (with the charges the company kept), and the
     * receivable still sitting with the company.
     */
    public function codReconciliation(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $chargesExpr = '
            COALESCE(SUM(commission), 0) as commission,
            COALESCE(SUM(inside_valley_charges), 0) as inside_valley_charges,
            COALESCE(SUM(outside_valley_charges), 0) as outside_valley_charges,
            COALESCE(SUM(banking_charges), 0) as banking_charges,
            COALESCE(SUM(cancellation_charges), 0) as cancellation_charges,
            COALESCE(SUM(additional_charges), 0) as additional_charges';

        $cashoutBase = fn () => CodCashout::where('company_id', $companyId)
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->when($start, fn ($q) => $q->whereDateFrom('date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('date', $end));

        // Per-vendor settlement summary.
        $byVendor = $cashoutBase()
            ->selectRaw("vendor_name, status, COUNT(*) as entries,
                COALESCE(SUM(total_cod_payment), 0) as total_cod_payment,
                COALESCE(SUM(cashout_amount), 0) as cashout_amount, $chargesExpr")
            ->groupBy('vendor_name', 'status')
            ->get()
            ->groupBy('vendor_name')
            ->map(function ($rows, $vendorName) {
                $sum = fn (string $col) => (float) $rows->sum($col);
                $charges = $sum('commission') + $sum('inside_valley_charges')
                    + $sum('outside_valley_charges') + $sum('banking_charges')
                    + $sum('cancellation_charges') + $sum('additional_charges');

                return [
                    'vendor_name' => $vendorName,
                    'entries' => (int) $rows->sum('entries'),
                    'total_cod_payment' => $sum('total_cod_payment'),
                    'total_charges' => round($charges, 2),
                    'net_cashout' => $sum('cashout_amount'),
                    'completed_cashout' => (float) $rows->where('status', 'completed')->sum('cashout_amount'),
                    'pending_cashout' => (float) $rows->where('status', 'pending')->sum('cashout_amount'),
                ];
            })
            ->sortByDesc('total_cod_payment')
            ->values();

        // Per person: COD collected (approved daily cash) vs the cashouts
        // attributed to them. NCM is one of the people: it collects COD
        // outside the valley and hands it over like a rider does.
        $collectedByStaff = DB::table('daily_cash_payments')
            ->leftJoin('staff', 'staff.id', '=', 'daily_cash_payments.staff_id')
            ->where('daily_cash_payments.company_id', $companyId)
            ->whereIn('daily_cash_payments.category', DailyCashPayment::COD_IN_CATEGORIES)
            ->where('daily_cash_payments.status', 'approved')
            ->when($start, fn ($q) => $q->whereDateFrom('daily_cash_payments.date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('daily_cash_payments.date', $end))
            ->selectRaw('daily_cash_payments.staff_id, staff.name as staff_name,
                COUNT(*) as collection_entries, COALESCE(SUM(daily_cash_payments.amount), 0) as collected')
            ->groupBy('daily_cash_payments.staff_id', 'staff.name')
            ->get();

        $cashoutByStaff = CodCashout::where('cod_cashouts.company_id', $companyId)
            ->whereNotIn('cod_cashouts.status', ['cancelled', 'rejected'])
            ->when($start, fn ($q) => $q->whereDateFrom('cod_cashouts.date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('cod_cashouts.date', $end))
            ->whereNotNull('cod_cashouts.staff_id')
            ->leftJoin('staff', 'staff.id', '=', 'cod_cashouts.staff_id')
            ->selectRaw('cod_cashouts.staff_id, staff.name as staff_name,
                COUNT(*) as cashout_entries,
                COALESCE(SUM(total_cod_payment), 0) as total_cod_payment,
                COALESCE(SUM(cashout_amount), 0) as cashout_amount')
            ->groupBy('cod_cashouts.staff_id', 'staff.name')
            ->get();

        $byRider = [];
        foreach ($collectedByStaff as $r) {
            $key = $r->staff_id ?? 'unassigned';
            $byRider[$key] = [
                'staff_id' => $r->staff_id,
                'staff_name' => $r->staff_name ?? 'Unassigned',
                'collected' => (float) $r->collected,
                'collection_entries' => (int) $r->collection_entries,
                'cashout_entries' => 0,
                'cod_payment_attributed' => 0.0,
                'cashout_attributed' => 0.0,
            ];
        }
        foreach ($cashoutByStaff as $r) {
            $key = $r->staff_id;
            $byRider[$key] ??= [
                'staff_id' => $r->staff_id,
                'staff_name' => $r->staff_name ?? 'Unassigned',
                'collected' => 0.0,
                'collection_entries' => 0,
                'cashout_entries' => 0,
                'cod_payment_attributed' => 0.0,
                'cashout_attributed' => 0.0,
            ];
            $byRider[$key]['cashout_entries'] = (int) $r->cashout_entries;
            $byRider[$key]['cod_payment_attributed'] = (float) $r->total_cod_payment;
            $byRider[$key]['cashout_attributed'] = (float) $r->cashout_amount;
        }
        $byRider = collect($byRider)->sortByDesc('collected')->values();

        // Overall position: collected in → paid out (completed) → still
        // pending → what remains with the company as charges + float.
        $collected = (float) $collectedByStaff->sum('collected');
        $totCodPayment = (float) $byVendor->sum('total_cod_payment');
        $totCharges = (float) $byVendor->sum('total_charges');
        $completedOut = (float) $byVendor->sum('completed_cashout');
        $pendingOut = (float) $byVendor->sum('pending_cashout');

        return response()->json([
            'period' => ['start' => $start, 'end' => $end],
            'summary' => [
                'cod_collected' => round($collected, 2),
                'total_cod_payment' => round($totCodPayment, 2),
                'total_charges_earned' => round($totCharges, 2),
                'completed_cashout' => round($completedOut, 2),
                'pending_cashout' => round($pendingOut, 2),
                // Cash still held: everything collected minus what already
                // left (completed). Pending cashouts are committed but not
                // yet released, so they're shown separately, not subtracted.
                'held_balance' => round($collected - $completedOut, 2),
            ],
            'by_vendor' => $byVendor,
            'by_rider' => $byRider,
        ]);
    }

    /**
     * Delivery profitability — COD charge revenue (plus directly booked
     * delivery income) against direct delivery-cost expenses, as totals
     * and a time series.
     *
     * Cost categories default to expense categories whose name looks
     * delivery-related; pass cost_category_ids[] to control it.
     */
    public function deliveryProfitability(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'period' => 'nullable|in:daily,weekly,monthly',
            'cost_category_ids' => 'nullable|array',
            'cost_category_ids.*' => 'string',
        ]);
        $start = $validated['start_date'];
        $end = $validated['end_date'];
        $period = $validated['period'] ?? 'monthly';

        $costCategories = Category::where('company_id', $companyId)
            ->where('type', 'expense')
            ->when(
                ! empty($validated['cost_category_ids']),
                fn ($q) => $q->whereIn('id', $validated['cost_category_ids']),
                fn ($q) => $q->where(function ($q2) {
                    foreach (['%delivery%', '%fuel%', '%courier%', '%packaging%', '%rider%', '%vehicle%', '%valley%'] as $pattern) {
                        $q2->orWhereRaw('LOWER(name) LIKE ?', [$pattern]);
                    }
                }),
            )
            ->get(['id', 'name']);
        $costCategoryIds = $costCategories->pluck('id')->all();

        $driver = DB::connection()->getDriverName();
        $dateExpr = match ($period) {
            'daily' => match ($driver) {
                'pgsql' => "to_char(date, 'YYYY-MM-DD')",
                'sqlite' => "strftime('%Y-%m-%d', date)",
                default => "DATE_FORMAT(date, '%Y-%m-%d')",
            },
            'weekly' => match ($driver) {
                'pgsql' => "to_char(date_trunc('week', date), 'YYYY-MM-DD')",
                'sqlite' => "strftime('%Y-%m-%d', date, '-6 days', 'weekday 1')",
                default => "DATE_FORMAT(DATE_SUB(date, INTERVAL WEEKDAY(date) DAY), '%Y-%m-%d')",
            },
            'monthly' => match ($driver) {
                'pgsql' => "to_char(date, 'YYYY-MM')",
                'sqlite' => "strftime('%Y-%m', date)",
                default => "DATE_FORMAT(date, '%Y-%m')",
            },
        };

        $codRows = CodCashout::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->selectRaw("$dateExpr as bucket,
                COALESCE(SUM(commission), 0) + COALESCE(SUM(inside_valley_charges), 0) +
                COALESCE(SUM(outside_valley_charges), 0) + COALESCE(SUM(banking_charges), 0) +
                COALESCE(SUM(cancellation_charges), 0) + COALESCE(SUM(additional_charges), 0)
                as revenue")
            ->groupBy('bucket')
            ->get();

        // Delivery income booked directly (not the cod_cashout mirror rows
        // — those duplicate the charges summed above).
        $incomeRows = Transaction::where('company_id', $companyId)
            ->whereBetween('date', [$start, $end])
            ->where('type', 'income')
            ->where(function ($q) {
                $q->where('source', '!=', 'cod_cashout')->orWhereNull('source');
            })
            ->whereHas('category', fn ($q) => $q->whereRaw("LOWER(name) LIKE '%delivery%'"))
            ->selectRaw("$dateExpr as bucket, SUM(amount) as revenue")
            ->groupBy('bucket')
            ->get();

        $costRows = empty($costCategoryIds)
            ? collect()
            : Transaction::where('company_id', $companyId)
                ->whereBetween('date', [$start, $end])
                ->where('type', 'expense')
                ->whereIn('category_id', $costCategoryIds)
                ->selectRaw("$dateExpr as bucket, SUM(amount) as costs")
                ->groupBy('bucket')
                ->get();

        $buckets = [];
        $blank = fn (string $b) => ['bucket' => $b, 'cod_charges' => 0.0, 'other_delivery_income' => 0.0, 'revenue' => 0.0, 'direct_costs' => 0.0, 'gross_profit' => 0.0];
        foreach ($codRows as $r) {
            $buckets[$r->bucket] ??= $blank($r->bucket);
            $buckets[$r->bucket]['cod_charges'] = (float) $r->revenue;
        }
        foreach ($incomeRows as $r) {
            $buckets[$r->bucket] ??= $blank($r->bucket);
            $buckets[$r->bucket]['other_delivery_income'] = (float) $r->revenue;
        }
        foreach ($costRows as $r) {
            $buckets[$r->bucket] ??= $blank($r->bucket);
            $buckets[$r->bucket]['direct_costs'] = (float) $r->costs;
        }
        foreach ($buckets as &$b) {
            $b['revenue'] = round($b['cod_charges'] + $b['other_delivery_income'], 2);
            $b['gross_profit'] = round($b['revenue'] - $b['direct_costs'], 2);
        }
        unset($b);
        ksort($buckets);

        $revenue = round(array_sum(array_column($buckets, 'revenue')), 2);
        $costs = round(array_sum(array_column($buckets, 'direct_costs')), 2);

        return response()->json([
            'period' => ['start' => $start, 'end' => $end, 'group' => $period],
            'cost_categories' => $costCategories,
            'totals' => [
                'cod_charges' => round(array_sum(array_column($buckets, 'cod_charges')), 2),
                'other_delivery_income' => round(array_sum(array_column($buckets, 'other_delivery_income')), 2),
                'revenue' => $revenue,
                'direct_costs' => $costs,
                'gross_profit' => round($revenue - $costs, 2),
                'margin_pct' => $revenue > 0 ? round(($revenue - $costs) / $revenue * 100, 1) : null,
            ],
            'series' => array_values($buckets),
        ]);
    }

    /**
     * Per-vehicle running costs — expense transactions tagged with a
     * vehicle (fixed asset), with a per-category breakdown per vehicle.
     */
    public function vehicleCosts(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $rows = Transaction::where('transactions.company_id', $companyId)
            ->where('transactions.type', 'expense')
            ->whereNotNull('transactions.vehicle_id')
            ->when($start, fn ($q) => $q->whereDateFrom('transactions.date', $start))
            ->when($end, fn ($q) => $q->whereDateUpTo('transactions.date', $end))
            ->join('fixed_assets', 'fixed_assets.id', '=', 'transactions.vehicle_id')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.category_id')
            ->selectRaw('transactions.vehicle_id, fixed_assets.name as vehicle_name, fixed_assets.code as vehicle_code,
                categories.name as category_name,
                COUNT(*) as entries, COALESCE(SUM(transactions.amount), 0) as total')
            ->groupBy('transactions.vehicle_id', 'fixed_assets.name', 'fixed_assets.code', 'categories.name')
            ->get();

        $vehicles = $rows->groupBy('vehicle_id')->map(function ($items) {
            return [
                'vehicle_id' => $items[0]->vehicle_id,
                'vehicle_name' => $items[0]->vehicle_name,
                'vehicle_code' => $items[0]->vehicle_code,
                'entries' => (int) $items->sum('entries'),
                'total' => round((float) $items->sum('total'), 2),
                'by_category' => $items->map(fn ($i) => [
                    'category' => $i->category_name ?? 'Uncategorised',
                    'total' => round((float) $i->total, 2),
                ])->sortByDesc('total')->values(),
            ];
        })->sortByDesc('total')->values();

        return response()->json([
            'period' => ['start' => $start, 'end' => $end],
            'total' => round((float) $rows->sum('total'), 2),
            'vehicles' => $vehicles,
        ]);
    }
}

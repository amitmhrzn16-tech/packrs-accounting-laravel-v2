<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ScheduledPayment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class ScheduledPaymentController extends Controller
{
    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => 'nullable|string',
            'status' => 'nullable|in:active,paused,completed,cancelled',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = ScheduledPayment::where('company_id', $companyId)
            ->with('vendor:id,name');

        if (! empty($validated['vendor_id'])) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json(
            $query->orderBy('next_run_date')->paginate($validated['per_page'] ?? 20)
        );
    }

    public function store(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        Company::findOrFail($companyId);

        $validated = $request->validate([
            'vendor_id' => 'required|string|exists:vendors,id',
            'amount' => 'required|numeric|min:0.01',
            'frequency' => 'required|in:one_time,daily,weekly,monthly,quarterly,yearly',
            'payment_day' => 'nullable|in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'payment_days' => 'nullable|array|max:7',
            'payment_days.*' => 'in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'payment_method' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:2000',
            'status' => 'sometimes|in:active,paused,completed,cancelled',
        ]);

        $days = self::normalizeDays($validated['payment_days'] ?? null, $validated['payment_day'] ?? null);
        unset($validated['payment_days']);
        $validated['payment_day'] = $days ? implode(',', $days) : null;

        $validated['company_id'] = $companyId;
        $validated['next_run_date'] = self::alignToEarliestDay(
            $validated['start_date'],
            $days
        );
        $validated['status'] = $validated['status'] ?? 'active';
        $validated['created_by'] = $request->user()->id;

        return response()->json(
            ScheduledPayment::create($validated)->load('vendor:id,name'),
            201
        );
    }

    /**
     * Dedupe + reorder the weekday list in standard Sunday-first order.
     *
     * @param  array<int, string>|null  $days
     * @return string[]
     */
    private static function normalizeDays(?array $days, ?string $single): array
    {
        $in = $days ?? ($single ? [$single] : []);
        $order = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $set = array_values(array_intersect($order, array_unique($in)));

        return $set;
    }

    /**
     * Snap a YYYY-MM-DD date forward to the soonest occurrence of any of the
     * given weekday names. Returns the date unchanged when no days are given.
     *
     * @param  string[]  $dayNames
     */
    private static function alignToEarliestDay(string $date, array $dayNames): string
    {
        if (empty($dayNames)) {
            return $date;
        }
        $map = [
            'Sunday' => CarbonImmutable::SUNDAY,
            'Monday' => CarbonImmutable::MONDAY,
            'Tuesday' => CarbonImmutable::TUESDAY,
            'Wednesday' => CarbonImmutable::WEDNESDAY,
            'Thursday' => CarbonImmutable::THURSDAY,
            'Friday' => CarbonImmutable::FRIDAY,
            'Saturday' => CarbonImmutable::SATURDAY,
        ];
        $start = CarbonImmutable::parse($date);
        $candidates = [];
        foreach ($dayNames as $name) {
            if (! isset($map[$name])) {
                continue;
            }
            $candidates[] = $start->dayOfWeek === $map[$name]
                ? $start
                : $start->next($map[$name]);
        }
        if (empty($candidates)) {
            return $date;
        }
        usort($candidates, fn ($a, $b) => $a <=> $b);

        return $candidates[0]->format('Y-m-d');
    }

    public function update(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schedule = ScheduledPayment::where('company_id', $companyId)->findOrFail($id);

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'frequency' => 'sometimes|in:one_time,daily,weekly,monthly,quarterly,yearly',
            'payment_day' => 'sometimes|nullable|in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'payment_days' => 'sometimes|nullable|array|max:7',
            'payment_days.*' => 'in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'start_date' => 'sometimes|date_format:Y-m-d',
            'next_run_date' => 'sometimes|date_format:Y-m-d',
            'end_date' => 'sometimes|nullable|date_format:Y-m-d',
            'payment_method' => 'sometimes|nullable|string|max:50',
            'description' => 'sometimes|nullable|string|max:2000',
            'status' => 'sometimes|in:active,paused,completed,cancelled',
        ]);

        if (array_key_exists('payment_days', $validated) || array_key_exists('payment_day', $validated)) {
            $days = self::normalizeDays(
                $validated['payment_days'] ?? null,
                $validated['payment_day'] ?? null
            );
            $validated['payment_day'] = $days ? implode(',', $days) : null;
            unset($validated['payment_days']);
        }

        $schedule->update($validated);
        $schedule->load('vendor:id,name');

        return response()->json($schedule);
    }

    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        ScheduledPayment::where('company_id', $companyId)->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted']);
    }

    /**
     * Advance the next_run_date by one period. Useful when marking a scheduled
     * run as executed — frontend calls this after recording the actual payment.
     */
    public function advance(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schedule = ScheduledPayment::where('company_id', $companyId)->findOrFail($id);
        $current = CarbonImmutable::parse($schedule->next_run_date);

        $next = match ($schedule->frequency) {
            'daily' => $current->addDay(),
            'weekly' => $current->addWeek(),
            'monthly' => $current->addMonth(),
            'quarterly' => $current->addMonths(3),
            'yearly' => $current->addYear(),
            default => null,
        };

        if (! $next || ($schedule->end_date && $next->gt($schedule->end_date))) {
            $schedule->update(['status' => 'completed']);
        } else {
            $schedule->update(['next_run_date' => $next->format('Y-m-d')]);
        }

        return response()->json($schedule->fresh());
    }
}

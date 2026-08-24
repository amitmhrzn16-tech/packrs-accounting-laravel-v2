<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Services\Accounting\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiscalPeriodController extends Controller
{
    public function __construct(private readonly FiscalPeriodService $service) {}

    public function years(Request $request): JsonResponse
    {
        $this->authorizeFor($request, 'gl.period.view');

        return response()->json([
            'data' => FiscalYear::query()
                ->with(['periods' => fn ($q) => $q->orderBy('period_no')])
                ->orderByDesc('start_date')
                ->get(),
        ]);
    }

    public function storeYear(Request $request): JsonResponse
    {
        if (! $request->user()?->can('gl.period.view')) {
            abort(403);
        }

        $data = $request->validate([
            'date' => ['required', 'date'],
        ]);

        $company = app('currentCompany');
        $year = $this->service->ensureYearForDate($company, CarbonImmutable::parse($data['date']));
        $periods = $this->service->createPeriodsForYear($year);

        return response()->json([
            'year' => $year,
            'periods' => $periods,
        ], 201);
    }

    public function lock(Request $request, string $companyId, int $periodId): JsonResponse
    {
        if (! $request->user()?->can('gl.period.lock')) {
            abort(403);
        }
        $period = FiscalPeriod::query()->findOrFail($periodId);

        return response()->json($this->service->lock($period, $request->user()));
    }

    public function unlock(Request $request, string $companyId, int $periodId): JsonResponse
    {
        if (! $request->user()?->can('gl.period.unlock')) {
            abort(403);
        }
        $period = FiscalPeriod::query()->findOrFail($periodId);

        return response()->json($this->service->unlock($period));
    }

    private function authorizeFor(Request $request, string $permission): void
    {
        if (! $request->user()?->can($permission)) {
            abort(403);
        }
    }
}

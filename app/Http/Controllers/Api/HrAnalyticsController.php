<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Hr\HrAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HrAnalyticsController extends Controller
{
    public function show(Request $request, string $companyId, HrAnalytics $analytics): JsonResponse
    {
        $months = (int) ($request->validate(['months' => ['nullable', 'integer', 'in:3,6,12,24']])['months'] ?? 12);

        return response()->json($analytics->for(
            app('currentCompany'), $months, $request->user()->hasFeatureAccess($companyId, 'salary', 'view'),
        ));
    }
}

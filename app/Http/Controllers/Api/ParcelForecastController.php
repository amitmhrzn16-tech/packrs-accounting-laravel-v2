<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureFeatureAccess;
use App\Models\Company;
use App\Models\ParcelForecastSetting;
use App\Services\Dms\Forecast\DispatchHours;
use App\Services\Dms\Forecast\ForecastPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Busy days ahead, the riders for them, and how a day of deliveries runs. */
class ParcelForecastController extends Controller
{
    /** GET /api/companies/{companyId}/parcel-forecast */
    public function index(string $companyId): JsonResponse
    {
        return response()->json(ForecastPage::forCompany(Company::findOrFail($companyId)));
    }

    /** GET …/parcel-forecast/daily: the day's prediction in short, for the morning message. */
    public function daily(string $companyId): JsonResponse
    {
        return response()->json(ForecastPage::daily(Company::findOrFail($companyId)));
    }

    /** GET …/parcel-forecast/hours. Riders are named only to those who may open Live Locations. */
    public function hours(Request $request, string $companyId): JsonResponse
    {
        $nameRiders = EnsureFeatureAccess::moduleEnabledForCompany('live_locations')
            && $request->user()->hasFeatureAccess($companyId, 'live_locations', 'view');

        return response()->json(DispatchHours::forCompany(Company::findOrFail($companyId), $nameRiders));
    }

    /** PUT …/parcel-forecast: read the DMS for it, or stop. */
    public function update(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $setting = ParcelForecastSetting::for($companyId);
        $setting->fill($data + ['note' => null])->save();

        return response()->json(['enabled' => $setting->enabled]);
    }
}

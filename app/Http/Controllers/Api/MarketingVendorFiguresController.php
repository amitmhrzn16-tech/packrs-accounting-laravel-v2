<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Vendors\FiguresForMarketing;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/marketing/vendor-figures: each vendor's parcels and COD, for the
 * marketing site (MarketingApiTokenMiddleware). Totals per vendor only: no
 * customer, no parcel number, no bank details.
 */
class MarketingVendorFiguresController extends Controller
{
    public function __invoke(FiguresForMarketing $figures): JsonResponse
    {
        return response()->json($figures->answer(app('currentCompany')));
    }
}

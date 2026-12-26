<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Vendors\FiguresForMarketing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/marketing/vendor-figures: each vendor's parcels and COD, for the
 * marketing site (MarketingApiTokenMiddleware). Totals per vendor only: no
 * customer and no bank details. With ?problems=1 also what clients raised in
 * their WhatsApp groups: the kind, the time and the parcel numbers they gave.
 */
class MarketingVendorFiguresController extends Controller
{
    public function __invoke(Request $request, FiguresForMarketing $figures): JsonResponse
    {
        return response()->json($figures->answer(app('currentCompany'), $request->boolean('problems')));
    }
}

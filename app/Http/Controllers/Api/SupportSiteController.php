<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Vendors\FiguresForMarketing;
use App\Services\Vendors\ParcelsForSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the support system reads (SupportSiteMiddleware). No customer, no
 * address, no bank details, and nothing here writes to the books or the DMS.
 */
class SupportSiteController extends Controller
{
    /** Every vendor's parcels and COD of the last month, and what each raised in its WhatsApp group. */
    public function vendors(FiguresForMarketing $figures): JsonResponse
    {
        return response()->json($figures->answer(app('currentCompany'), true));
    }

    /** Where these parcels are. A number nobody knows here is left out of the answer. */
    public function parcels(Request $request, ParcelsForSupport $parcels): JsonResponse
    {
        $numbers = array_values(array_unique(array_filter(
            preg_split('/[\s,]+/', strtoupper((string) $request->string('numbers'))),
            fn (string $n) => preg_match('/^[A-Z0-9]{8}$/', $n) === 1,
        )));

        return response()->json(['parcels' => $parcels->find(app('currentCompany')->id, array_slice($numbers, 0, ParcelsForSupport::MOST))]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Vendors\Parcels\CodStanding;
use App\Services\Vendors\Parcels\MonthlyParcels;
use App\Services\Vendors\Parcels\ParcelsForMarketing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A vendor's parcels, one parcel with its log, its COD and its months, for the
 * marketing site (MarketingSiteMiddleware). All of it is only read. Marketing
 * decides who there sees customers and money.
 */
class MarketingParcelController extends Controller
{
    /** GET /api/marketing/parcels?vendors[]=&from=&to=&page= */
    public function index(Request $request, ParcelsForMarketing $parcels): JsonResponse
    {
        $data = $request->validate($this->vendorRules() + [
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'], 'page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        abort_if((int) date_create($data['from'])->diff(date_create($data['to']))->days > ParcelsForMarketing::MOST_DAYS, 422, 'Ask for a year at most.');

        return $this->answer(fn () => $parcels->some($this->company(), $data['vendors'], $data['from'], $data['to'], (int) ($data['page'] ?? 1)));
    }

    /** GET /api/marketing/parcels/{number} */
    public function show(string $number, ParcelsForMarketing $parcels): JsonResponse
    {
        return $this->answer(function () use ($number, $parcels) {
            return $parcels->one($this->company(), strtoupper($number)) ?? abort(404, 'The DMS has no parcel with this number.');
        }, fn () => ['known' => $parcels->lastKnown($this->company(), $number)]);
    }

    /** GET /api/marketing/vendor-cod?vendors[]= */
    public function cod(Request $request, CodStanding $cod): JsonResponse
    {
        return response()->json($cod->of($this->company(), $request->validate($this->vendorRules())['vendors']));
    }

    /** GET /api/marketing/vendor-months?vendors[]= */
    public function months(Request $request, MonthlyParcels $months): JsonResponse
    {
        return response()->json($months->answer($this->company(), $request->validate($this->vendorRules())['vendors']));
    }

    private function vendorRules(): array
    {
        return ['vendors' => ['required', 'array', 'min:1', 'max:10'], 'vendors.*' => ['required', 'string', 'max:255']];
    }

    private function answer(\Closure $do, ?\Closure $also = null): JsonResponse
    {
        // Signing in and two or three pages, one after the other.
        set_time_limit(100);
        try {
            return response()->json($do());
        } catch (ConnectionException $e) {
            report($e);
            $why = 'The DMS did not answer. Try again in a minute.';
        } catch (RuntimeException $e) {
            // Only our own sentences go to another system.
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }
            report($e);
            $why = $e->getMessage();
        }

        return response()->json(['message' => $why] + ($also ? $also() : []), 503);
    }

    private function company(): Company
    {
        return app('currentCompany');
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Vendors\ActivityForMarketing;
use App\Services\Vendors\Rebates\ChangedMeanwhile;
use App\Services\Vendors\Rebates\RebateBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * The marketing site's side of vendor rebates and vendor activity, behind
 * MarketingSiteMiddleware. It sets the same amounts and vendors accounting's page sets.
 * Switching rebates on, approving a month and giving it stay in accounting.
 */
class MarketingRebateController extends Controller
{
    public function __construct(private readonly RebateBook $book) {}

    /** GET /api/marketing/vendor-activity */
    public function activity(ActivityForMarketing $activity): JsonResponse
    {
        return response()->json($activity->answer($this->company()));
    }

    /** GET /api/marketing/rebates?month=2026-12 */
    public function index(Request $request): JsonResponse
    {
        return $this->show($request);
    }

    /** PUT /api/marketing/rebates/amounts */
    public function amounts(Request $request): JsonResponse
    {
        $data = $request->validate(VendorRebateController::amountRules() + ['by' => ['required', 'string', 'max:160']]);

        return $this->try($request, fn () => $this->book->set($this->company(), $data['version'], $data['unit'], $data['steps'], $data['by'], 'marketing'));
    }

    /** PUT /api/marketing/rebates/vendor */
    public function vendor(Request $request): JsonResponse
    {
        $data = $request->validate(VendorRebateController::vendorRules() + ['by' => ['required', 'string', 'max:160']]);

        return $this->try($request, fn () => $this->book->setFor($this->company(), $data['version'], $data['vendor'], $data['own'], $data['by'], 'marketing'));
    }

    /** PUT /api/marketing/rebates/vendors */
    public function vendors(Request $request): JsonResponse
    {
        $data = $request->validate(VendorRebateController::chooseRules() + ['by' => ['required', 'string', 'max:160']]);

        return $this->try($request, fn () => $this->book->choose($this->company(), $data['version'], $data['vendors'], $data['on'], $data['by'], 'marketing'));
    }

    private function try(Request $request, \Closure $do): JsonResponse
    {
        try {
            $do();
        } catch (ChangedMeanwhile $e) {
            return $this->show($request, 409, $e->getMessage());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return $this->show($request);
    }

    private function show(Request $request, int $status = 200, ?string $message = null): JsonResponse
    {
        $book = $this->book->month($this->company(), $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null);
        // Invoice numbers, our ids and the team's notes are not marketing's to see.
        $book['rows'] = array_map(fn (array $r) => Arr::except($r, ['invoices', 'id', 'approved_by', 'given_note']), $book['rows']);

        return response()->json(($message ? ['message' => $message] : []) + $book, $status);
    }

    private function company(): Company
    {
        return app('currentCompany');
    }
}

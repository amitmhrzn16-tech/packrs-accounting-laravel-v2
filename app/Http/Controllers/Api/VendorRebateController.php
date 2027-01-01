<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\VendorRebate;
use App\Models\VendorRebateSetting;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Vendors\Rebates\ChangedMeanwhile;
use App\Services\Vendors\Rebates\RebateBook;
use App\Services\Vendors\Rebates\RebateRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Vendors' monthly rebates: the amounts, the month worked out, and approving it. Pays nobody and books nothing. */
class VendorRebateController extends Controller
{
    public function __construct(private readonly RebateBook $book) {}

    /** GET …/vendor-rebates?month=2026-12 */
    public function index(Request $request, string $companyId): JsonResponse
    {
        return $this->show(Company::findOrFail($companyId), $this->asked($request));
    }

    /** PUT …/vendor-rebates/settings: on or off */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        abort_if($data['enabled'] && CashoutsFromInvoices::courierConfig($companyId) === null, 422, 'This company has no DMS connection to read invoices from.');
        VendorRebateSetting::updateOrCreate(['company_id' => $companyId], $data);

        return $this->show($company, $this->asked($request));
    }

    /** PUT …/vendor-rebates/amounts: for every vendor */
    public function amounts(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(self::amountRules());

        return $this->try($company, $request, fn () => $this->book->set($company, $data['version'], $data['unit'], $data['steps'], $request->user()->name, 'accounting'));
    }

    /** PUT …/vendor-rebates/vendor: one vendor's own amount, or null for the same as everybody */
    public function vendor(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(self::vendorRules());

        return $this->try($company, $request, fn () => $this->book->setFor($company, $data['version'], $data['vendor'], $data['unit'] ?? null, $data['rate'] ?? null, $request->user()->name, 'accounting'));
    }

    /** POST …/vendor-rebates/read: this month again, from the DMS */
    public function read(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $month = $this->asked($request) ?? $company->today()->format('Y-m');
        $s = VendorRebateSetting::where('company_id', $companyId)->where('enabled', true)->first();
        abort_if($s === null, 422, 'Vendor rebates are switched off.');
        $s->note($month, ['wanted_at' => now()->toIso8601String(), 'problem' => null]);

        return $this->show($company, $month);
    }

    /** POST …/vendor-rebates/approve */
    public function approve(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'version' => ['required', 'integer'], 'vendors' => ['required', 'array', 'max:2000'], 'vendors.*' => ['string', 'max:255']]);

        return $this->try($company, $request, fn () => $this->book->approve($company, $data['month'], $data['version'], $data['vendors'], $request->user()->id));
    }

    /** DELETE …/vendor-rebates/{id}: take an approval back, as long as the vendor doesn't have it */
    public function undo(Request $request, string $companyId, string $id): JsonResponse
    {
        $rebate = VendorRebate::where('company_id', $companyId)->findOrFail($id);
        abort_if($rebate->given_on !== null, 422, 'The vendor has this rebate already. Take "given" back first.');
        $rebate->delete();

        return $this->show(Company::findOrFail($companyId), $rebate->month->format('Y-m'));
    }

    /** PUT …/vendor-rebates/{id}/given: written down that the vendor got it, or taken back with no day */
    public function given(Request $request, string $companyId, string $id): JsonResponse
    {
        $rebate = VendorRebate::where('company_id', $companyId)->findOrFail($id);
        $data = $request->validate(['given_on' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:255']]);
        $day = $data['given_on'] ?? null;
        $rebate->update(['given_on' => $day, 'given_note' => $day ? ($data['note'] ?? null) : null, 'given_by' => $day ? $request->user()->id : null]);

        return $this->show(Company::findOrFail($companyId), $rebate->month->format('Y-m'));
    }

    public static function amountRules(): array
    {
        return ['version' => ['required', 'integer'], 'unit' => ['required', Rule::in([RebateRule::PARCEL, RebateRule::PERCENT])],
            'steps' => ['present', 'array', 'max:8'], 'steps.*.from' => ['required', 'integer', 'min:1', 'max:1000000', 'distinct'],
            'steps.*.rate' => ['required', 'numeric', 'min:0', self::most()]];
    }

    public static function vendorRules(): array
    {
        return ['version' => ['required', 'integer'], 'vendor' => ['required', 'string', 'max:255'], 'unit' => ['nullable', 'required_with:rate', Rule::in([RebateRule::PARCEL, RebateRule::PERCENT])],
            'rate' => ['nullable', 'numeric', 'min:0', self::most()]];
    }

    /** A percentage ends at 100, and no parcel costs Rs 1,000 to deliver. */
    private static function most(): \Closure
    {
        return function (string $field, mixed $value, \Closure $fail) {
            $most = request('unit') === RebateRule::PERCENT ? 100 : 1000;
            if ((float) $value > $most) {
                $fail($most === 100 ? 'A percentage can be 100 at most.' : 'That is more than a parcel costs to deliver.');
            }
        };
    }

    private function asked(Request $request): ?string
    {
        return $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;
    }

    private function show(Company $company, ?string $month, int $status = 200, ?string $message = null): JsonResponse
    {
        return response()->json(['company' => $company->name] + ($message ? ['message' => $message] : []) + $this->book->month($company, $month), $status);
    }

    private function try(Company $company, Request $request, \Closure $do): JsonResponse
    {
        $month = $this->asked($request);
        try {
            $do();
        } catch (ChangedMeanwhile $e) {
            return $this->show($company, $month, 409, $e->getMessage());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return $this->show($company, $month);
    }
}

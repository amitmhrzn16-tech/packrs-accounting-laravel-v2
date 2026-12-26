<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashoutInvoiceSetting;
use App\Models\Company;
use App\Models\DmsCodReportVendor;
use App\Models\DmsInvoiceRequest;
use App\Models\Vendor;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\InvoiceMaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Vendors whose parcels wait for a DMS invoice, and making that invoice from here. */
class ReadyToInvoiceController extends Controller
{
    public function __construct(private readonly InvoiceMaker $maker) {}

    /** GET …/ready-to-invoice */
    public function index(string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $setting = CashoutInvoiceSetting::for($companyId);
        $available = $setting->enabled && config('services.dms.live_sync') && CashoutsFromInvoices::courierConfig($companyId) !== null;
        $on = $available && $setting->making_enabled;

        return response()->json([
            'available' => $available,
            'enabled' => $on,
            'read_at' => $on && $setting->report_to ? DmsCodReportVendor::where('company_id', $companyId)
                ->whereDateOn('from_date', $setting->report_from->toDateString())
                ->whereDateOn('to_date', $setting->report_to->toDateString())->max('fetched_at') : null,
            'reading' => $setting->requested_at !== null,
            'note' => $setting->bills_note,
            'banking_charge' => $setting->banking_charge,
            'today' => $company->today()->toDateString(),
            'learnt_at' => $setting->days_learnt_at?->toIso8601String(),
            'vendors' => $on ? $this->maker->ready($setting) : [],
            // A press whose answer got lost needs a person to look in the DMS.
            'unsure' => $on ? DmsInvoiceRequest::where('company_id', $companyId)->whereIn('state', ['sent', 'unsure'])
                ->where('created_at', '>', now()->subDays(2))->latest()->get()
                ->map(fn (DmsInvoiceRequest $r) => [
                    'vendor_name' => $r->vendor_name, 'parcels' => count($r->parcels), 'at' => $r->created_at->toIso8601String(),
                ]) : [],
        ]);
    }

    /** PUT …/ready-to-invoice/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $setting = CashoutInvoiceSetting::where('company_id', $companyId)->where('enabled', true)->first();
        if (! $setting) {
            return response()->json(['message' => 'Switch on filling cashouts from DMS invoices first. This uses the same reading.'], 422);
        }
        $setting->fill(['making_enabled' => $data['enabled']]);
        if ($data['enabled'] && $setting->isDirty('making_enabled')) {
            $setting->fill(['bills_tried_at' => null, 'requested_at' => now()]);
        }
        $setting->save();

        return $this->index($companyId);
    }

    /** GET …/ready-to-invoice/parcels?vendor=: asked of the DMS now. It is shown and not kept. */
    public function parcels(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'vendor' => ['required', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->answer(fn () => $this->maker->parcels(CashoutInvoiceSetting::for($companyId), $data['vendor'], $data['from'] ?? null, $data['to'] ?? null));
    }

    /** GET …/ready-to-invoice/dates?vendor=: when its parcels were created. Asked apart, because the DMS takes longer over it. */
    public function dates(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate(['vendor' => ['required', 'string', 'max:255']]);

        return $this->answer(fn () => ['dates' => (object) $this->maker->dates(Company::findOrFail($companyId), CashoutInvoiceSetting::for($companyId), $data['vendor'])]);
    }

    /** POST …/ready-to-invoice: one invoice, for one vendor's picked parcels. */
    public function store(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'vendor' => ['required', 'string', 'max:255'],
            'parcels' => ['required', 'array', 'min:1', 'max:500'],
            'parcels.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9]{4,20}$/'],
            'cancelled' => ['sometimes', 'array', 'max:500'],
            'cancelled.*' => ['string', 'distinct', 'regex:/^\d{1,20}$/'],
            'hold_amount' => ['nullable', 'numeric', 'min:0.01'],
            'hold_reason' => ['required_with:hold_amount', 'nullable', 'string', 'max:255'],
        ]);
        // The person may close the page. The DMS was asked by then, so finish and write down what came of it.
        ignore_user_abort(true);
        set_time_limit(400);

        return $this->answer(function () use ($request, $companyId, $data) {
            $made = $this->maker->make(
                Company::findOrFail($companyId), CashoutInvoiceSetting::for($companyId), $data['vendor'], $data['parcels'],
                isset($data['hold_amount']) ? ['amount' => round((float) $data['hold_amount'], 2), 'reason' => $data['hold_reason']] : null,
                $request->user()->id, $data['cancelled'] ?? [],
            );

            return ['invoice' => $made['invoice']?->present()] + $made;
        });
    }

    private function answer(\Closure $do): JsonResponse
    {
        try {
            return response()->json($do());
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ConnectionException $e) {
            report($e);

            return response()->json(['message' => 'The DMS did not answer. Try again in a minute.'], 502);
        }
    }
}

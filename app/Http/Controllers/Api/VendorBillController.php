<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsInvoice;
use App\Models\VendorBill;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\VendorBills;
use App\Services\Dms\VendorName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;

/** Bills for delivery charges that a vendor's COD does not cover. Nothing here sends one. */
class VendorBillController extends Controller
{
    public function __construct(private readonly VendorBills $bills) {}

    /** GET …/vendor-bills: what to bill, the bills waiting, and what the COD report says. */
    public function index(string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $setting = CashoutInvoiceSetting::for($companyId);
        $available = $setting->enabled && CashoutsFromInvoices::courierConfig($companyId) !== null;
        $settings = [
            'enabled' => $available && $setting->bills_enabled,
            'from' => $setting->bills_from?->toDateString(),
            'read_on' => $setting->report_to?->toDateString(),
            'reading' => $setting->requested_at !== null,
            'note' => $setting->bills_note,
        ];
        if (! $settings['enabled']) {
            return response()->json(['available' => $available, 'company' => $company->name, 'settings' => $settings, 'to_bill' => [], 'not_invoiced' => [], 'bills' => []]);
        }

        $report = $this->bills->report($setting);
        $toBill = $this->bills->unbilled($setting, $company)
            ->groupBy(fn (DmsInvoice $i) => VendorName::key($i->vendor_name))
            ->map(fn (Collection $all, string $key) => [
                'vendor_name' => $all->first()->vendor_name,
                'amount' => round($all->sum(fn (DmsInvoice $i) => $i->owed()), 2),
                'parcels' => $all->sum('parcels'),
                'zero_cod' => $all->every(fn (DmsInvoice $i) => $i->cod == 0),
                'report' => $report['vendors'][$key] ?? null,
                'invoices' => $all->map(fn (DmsInvoice $i) => $i->present() + ['owed' => $i->owed(), 'charges' => $i->charges()])->values(),
            ])->sortByDesc('amount')->values();

        $bills = VendorBill::where('company_id', $companyId)->with(['payment', 'cashout', 'invoices'])
            ->orderByDesc('bill_no')->limit(200)->get();
        $waiting = CodCashout::where('company_id', $companyId)->where('status', 'pending')->whereNull('payment_method')->get();

        return response()->json([
            'available' => true,
            'company' => $company->name,
            'settings' => $settings,
            'to_bill' => $toBill,
            'not_invoiced' => $report['not_invoiced'],
            'bills' => $bills->map(fn (VendorBill $b) => $this->present($b, $waiting)),
        ]);
    }

    /** PUT …/vendor-bills/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $setting = CashoutInvoiceSetting::where('company_id', $companyId)->where('enabled', true)->first();
        if (! $setting) {
            return response()->json(['message' => 'Switch on filling cashouts from DMS invoices first. The bills use the same reading.'], 422);
        }

        $setting->fill(['bills_enabled' => $data['enabled']]);
        if ($data['enabled'] && $setting->isDirty('bills_enabled')) {
            $setting->fill([
                'bills_from' => $setting->bills_from ?? $company->today()->subDays(VendorBills::DAYS_BACK)->toDateString(),
                'bills_tried_at' => null, 'bills_note' => null, 'requested_at' => now(),
            ]);
        }
        $setting->save();

        return $this->index($companyId);
    }

    /** POST …/vendor-bills */
    public function store(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'invoice_ids' => ['required', 'array', 'min:1', 'max:50'],
            'invoice_ids.*' => ['uuid', 'distinct'],
            'extras' => ['sometimes', 'array', 'max:20'],
            'extras.*.label' => ['required', 'string', 'max:100'],
            'extras.*.amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
        ]);

        return $this->answer(fn () => $this->bills->make(
            Company::findOrFail($companyId), $data['invoice_ids'], $data['extras'] ?? [], $request->user()->id,
        ), 201);
    }

    /** POST …/vendor-bills/{id}/payment */
    public function pay(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Company::findOrFail($companyId)->today()->toDateString()],
            'payment_method' => ['required', 'string', 'max:100'],
            'reference_no' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->answer(fn () => $this->bills->pay(
            $this->find($companyId, $id), $data['date'], $data['payment_method'], $data['reference_no'] ?? null, $request->user()->id,
        ));
    }

    /** POST …/vendor-bills/{id}/cashout */
    public function takeOff(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['cashout_id' => ['required', 'uuid']]);

        return $this->answer(fn () => $this->bills->takeOff($this->find($companyId, $id), $data['cashout_id']));
    }

    /** POST …/vendor-bills/{id}/cancel */
    public function cancel(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->answer(fn () => $this->bills->cancel($this->find($companyId, $id), $data['reason']));
    }

    private function find(string $companyId, string $id): VendorBill
    {
        return VendorBill::where('company_id', $companyId)->findOrFail($id);
    }

    /** @param  \Closure(): VendorBill  $work */
    private function answer(\Closure $work, int $status = 200): JsonResponse
    {
        try {
            return response()->json($this->present($work(), collect()), $status);
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * @param  Collection<int, CodCashout>  $waiting
     * @return array<string, mixed>
     */
    private function present(VendorBill $bill, Collection $waiting): array
    {
        $state = $bill->state();
        $now = $bill->invoices->keyBy('number');

        return $bill->only(['id', 'bill_no', 'vendor_name', 'amount', 'lines', 'cancel_reason']) + [
            'billed_on' => $bill->billed_on->toDateString(),
            'state' => $state,
            // The DMS changed or deleted an invoice after it was billed.
            'differs' => $state === 'open' && collect($bill->lines)->contains(fn (array $l) => isset($l['number'])
                && (($i = $now->get($l['number'])) === null || $i->gone_at !== null || abs($i->owed() - $l['amount']) > 0.01)),
            'paid' => $state === 'paid' ? [
                'date' => $bill->payment->date->toDateString(), 'method' => $bill->payment->payment_method, 'status' => $bill->payment->status,
            ] : null,
            'cashout_no' => $state === 'taken_off' ? $bill->cashout->invoice_no : null,
            'cashouts' => $state === 'open' ? $waiting->filter(fn (CodCashout $c) => $this->bills->canTake($bill, $c))
                ->map(fn (CodCashout $c) => ['id' => $c->id, 'invoice_no' => $c->invoice_no, 'date' => $c->date->toDateString(), 'amount' => (float) $c->cashout_amount])->values() : [],
        ];
    }
}

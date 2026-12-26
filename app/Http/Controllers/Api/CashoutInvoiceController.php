<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashoutInvoiceSetting;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\DmsInvoice;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\Invoices\InvoiceLookup;
use App\Services\Dms\Invoices\InvoiceNotFound;
use App\Services\Dms\Invoices\InvoiceNumbers;
use App\Services\Dms\Invoices\InvoiceReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** COD cashouts filled from the DMS's invoices: the switch, what was read, and the invoice to look at. */
class CashoutInvoiceController extends Controller
{
    /** How far back the page lists invoices that wait for a person. */
    private const LIST_DAYS = 45;

    /** GET …/cashout-invoices: the switch, and the invoices without a cashout. */
    public function index(string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $setting = CashoutInvoiceSetting::for($companyId);

        $waiting = $setting->enabled
            ? DmsInvoice::where('company_id', $companyId)->with('cashout:id')
                ->whereDateFrom('issued_on', max($company->today()->subDays(self::LIST_DAYS)->toDateString(), $setting->start_from?->toDateString() ?? ''))
                ->whereNull('gone_at')->orderByDesc('issued_on')->orderByDesc('number')->get()
                ->filter(fn (DmsInvoice $i) => $i->cashout === null)
                // Those the vendor owes on are listed with the bills instead.
                ->reject(fn (DmsInvoice $i) => $i->vendor_bill_id !== null
                    || ($setting->bills_enabled && $i->owed() > 0 && ! $setting->skips($i->vendor_name)))
                ->map(fn (DmsInvoice $i) => $i->present() + ['why' => $this->why($setting, $i)])->values()
            : [];

        return response()->json([
            // Shops see their own cashouts here too, and have no DMS of their own to read.
            'available' => CashoutsFromInvoices::courierConfig($companyId) !== null && (bool) config('services.dms.live_sync'),
            'settings' => $this->present($setting),
            'waiting' => $waiting,
        ]);
    }

    /** PUT …/cashout-invoices/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            // A start long past would fill the page with invoices already paid by hand.
            'start_from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:'.$company->today()->subDays(14)->toDateString(), 'before_or_equal:'.$company->today()->toDateString()],
            'banking_charge' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'skip_vendors' => ['sometimes', 'array', 'max:50'],
            'skip_vendors.*' => ['required', 'string', 'max:255'],
        ]);

        if (($data['enabled'] ?? false) && CashoutsFromInvoices::courierConfig($companyId) === null) {
            return response()->json(['message' => 'This company has no DMS connection of its own to read invoices from.'], 422);
        }

        $setting = CashoutInvoiceSetting::for($companyId);
        if (($data['enabled'] ?? false) && ! $setting->enabled) {
            // Switched on again after a break, it starts afresh and not where it stopped.
            $data += ['start_from' => $company->today()->toDateString()];
            $data += ['enabled_by' => $request->user()->id, 'requested_at' => now(), 'note' => null];
        }
        $setting->fill($data)->save();

        return response()->json($this->present($setting));
    }

    /** POST …/cashout-invoices/read: within a minute, by the scheduler. */
    public function read(string $companyId): JsonResponse
    {
        $setting = CashoutInvoiceSetting::where('company_id', $companyId)->where('enabled', true)->first();
        if (! $setting) {
            return response()->json(['message' => 'Switch it on first.'], 422);
        }
        $setting->update(['requested_at' => now()]);

        return response()->json($this->present($setting), 202);
    }

    /** POST …/cashout-invoices/{id}/cashout: for one that was deleted, or left out by its vendor. */
    public function make(Request $request, CashoutsFromInvoices $filler, string $companyId, string $id): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        $setting = CashoutInvoiceSetting::for($companyId);

        try {
            $cashout = DB::transaction(function () use ($filler, $company, $setting, $id) {
                $invoice = DmsInvoice::where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
                if ($first = InvoiceNumbers::paidBy($company->id, [$invoice->number])) {
                    throw new RuntimeException("Invoice {$invoice->number} already has a cashout, {$first->invoice_no}.");
                }
                if ($invoice->bill) {
                    throw new RuntimeException("Invoice {$invoice->number} is on bill {$invoice->bill->bill_no}.");
                }
                $cashout = $filler->make($setting, $company, $invoice);
                $invoice->fill(['made_here' => true])->save();

                return $cashout;
            });
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($cashout->load('dmsInvoices'), 201);
    }

    /** POST …/cod-cashouts/{id}/combine: one payment for several invoices. */
    public function combine(Request $request, CashoutsFromInvoices $filler, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['cashout_ids' => ['required', 'array', 'min:1', 'max:10'], 'cashout_ids.*' => ['uuid', 'distinct']]);

        try {
            $cashout = DB::transaction(function () use ($filler, $companyId, $id, $data) {
                $into = CodCashout::where('company_id', $companyId)->lockForUpdate()->findOrFail($id);
                $others = CodCashout::where('company_id', $companyId)->whereKeyNot($id)
                    ->whereIn('id', $data['cashout_ids'])->lockForUpdate()->get();
                if ($others->isEmpty()) {
                    throw new RuntimeException('Pick another waiting cashout of this vendor.');
                }

                return $filler->combine($into, $others);
            });
        } catch (RuntimeException $e) {
            if ($e::class !== RuntimeException::class) {
                throw $e;
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($cashout->load('dmsInvoices'));
    }

    /**
     * GET …/cashout-invoices/{number}/pdf: the invoice as the DMS prints it.
     *
     * Only for a number on one of this company's own cashouts or invoices, so
     * the link cannot be counted through. It is passed on and not kept: it
     * has the names, phones and addresses of the people who got the parcels.
     */
    public function pdf(InvoiceReader $reader, string $companyId, string $number): Response|JsonResponse
    {
        $config = CashoutsFromInvoices::courierConfig($companyId);
        if ($config === null || ! config('services.dms.live_sync')) {
            return response()->json(['message' => 'There is no DMS connection here to read the invoice from.'], 404);
        }
        if (! DmsInvoice::where('company_id', $companyId)->where('number', $number)->exists()
            && ! InvoiceNumbers::paidBy($companyId, [$number])) {
            return response()->json(['message' => 'No cashout here has that invoice number.'], 404);
        }

        try {
            $pdf = $reader->pdf($config, $number);
        } catch (InvoiceNotFound $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The DMS did not send the invoice. Try again in a minute.'], 502);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"invoice-{$number}.pdf\"",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * GET …/cashout-invoices/lookup?reference=27757/27758: the invoices behind
     * a reference, so the form can fill in their figures and name what is missing.
     */
    public function lookup(Request $request, InvoiceLookup $lookup, CashoutsFromInvoices $filler, string $companyId): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:100']]);
        if (! InvoiceLookup::required($companyId)) {
            return response()->json(['message' => 'Cashouts here are not tied to DMS invoices.'], 404);
        }
        $numbers = array_slice(InvoiceNumbers::in($data['reference']), 0, 10);

        try {
            $found = $lookup->find($companyId, $numbers);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The DMS did not answer. Try again in a minute.'], 502);
        }

        return response()->json([
            'invoices' => array_map(fn (DmsInvoice $i) => $i->present() + ['books_name' => $filler->vendorName($companyId, $i->vendor_name)], array_values($found)),
            'missing' => array_values(array_diff($numbers, array_map('strval', array_keys($found)))),
            'banking_charge' => CashoutInvoiceSetting::for($companyId)->banking_charge,
        ]);
    }

    private function why(CashoutInvoiceSetting $setting, DmsInvoice $invoice): string
    {
        return match (true) {
            $invoice->cod_cashout_id !== null => 'deleted',
            $setting->skips($invoice->vendor_name) => 'left_out',
            $invoice->total() <= $setting->banking_charge => 'nothing_to_pay',
            default => 'next_reading',
        };
    }

    /** @return array<string, mixed> */
    private function present(CashoutInvoiceSetting $s): array
    {
        return [
            'enabled' => $s->enabled,
            'start_from' => $s->start_from?->toDateString(),
            'banking_charge' => $s->banking_charge,
            'skip_vendors' => $s->skip_vendors ?? [],
            'reading' => $s->requested_at !== null,
            'last_read_at' => $s->last_read_at?->toIso8601String(),
            'note' => $s->note,
        ];
    }
}

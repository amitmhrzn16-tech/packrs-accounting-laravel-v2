<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\Vendor;
use Illuminate\Http\Request;

/**
 * Read-only COD-cashout lookup for an external marketing site, gated by
 * MarketingApiTokenMiddleware (static MARKETING_API_TOKEN + bound company).
 *
 * The marketing site holds its own vendor records keyed by name + phone
 * number. This endpoint lets it reconcile a vendor against THIS system's COD
 * cashouts: it resolves the vendor by name + phone within the bound company,
 * then returns every cod_cashouts row booked under that vendor's name.
 *
 * Matching is deliberate: cod_cashouts only stores a free-text vendor_name, so
 * the phone "number" can only be matched via the vendors directory. We require
 * BOTH name and phone to agree on a real vendor before returning anything, so
 * a wrong/guessed number never leaks another vendor's settlement history.
 */
class MarketingCodCashoutController extends Controller
{
    public function lookup(Request $request)
    {
        $companyId = app('currentCompany')->id;

        $validated = $request->validate([
            'vendor_name' => 'required|string|max:255',
            'phone' => 'required|string|max:50',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
            'status' => 'nullable|in:pending,completed,cancelled',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $vendorName = trim($validated['vendor_name']);
        $phone = trim($validated['phone']);

        // The "number" check: only vendors whose phone matches exactly AND whose
        // name matches (case-insensitive) are eligible. No match → no data, so a
        // bad number can't surface someone else's cashouts.
        $vendor = Vendor::where('company_id', $companyId)
            ->where('phone', $phone)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($vendorName)])
            ->first();

        if (! $vendor) {
            return response()->json([
                'message' => 'No vendor found matching the given name and phone number.',
                'vendor' => null,
                'cashouts' => null,
            ], 404);
        }

        // cod_cashouts.vendor_name is free text; join on the vendor's canonical
        // name (case-insensitive) rather than an id, since cashouts carry no
        // vendor_id.
        $query = CodCashout::where('company_id', $companyId)
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower($vendor->name)]);

        if (! empty($validated['start_date'])) {
            $query->whereDate('date', '>=', $validated['start_date']);
        }

        if (! empty($validated['end_date'])) {
            $query->whereDate('date', '<=', $validated['end_date']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $perPage = $validated['per_page'] ?? 20;
        $cashouts = $query->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json([
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'contact_person' => $vendor->contact_person,
                'phone' => $vendor->phone,
                'email' => $vendor->email,
                'address' => $vendor->address,
                'pan_vat' => $vendor->pan_vat,
                'vendor_type' => $vendor->vendor_type,
                'notes' => $vendor->notes,
                'payment_days' => $vendor->payment_days_list,
                'is_active' => (bool) $vendor->is_active,
                'created_at' => optional($vendor->created_at)->toIso8601String(),
                // NOTE: banking + KYC fields (bank_account_number, khalti_number,
                // citizenship_*) are intentionally NOT exposed to the external
                // marketing site. Add them here only if that integration is
                // contractually allowed to receive vendor financial/KYC data.
            ],
            'cashouts' => $cashouts,
        ]);
    }
}

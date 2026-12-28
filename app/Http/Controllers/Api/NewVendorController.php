<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NewVendorRequest;
use App\Models\NewVendorSetting;
use App\Services\Vendors\NewVendor\VendorFlow;
use App\Support\MarketingCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Vendors that come from marketing: the switch, and how far each one is. */
class NewVendorController extends Controller
{
    /** GET /api/companies/{companyId}/new-vendors */
    public function index(string $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        return response()->json([
            'settings' => $this->settings(NewVendorSetting::for($companyId)),
            'vendors' => NewVendorRequest::where('company_id', $companyId)->latest()->limit(200)->get()
                ->map(fn (NewVendorRequest $r) => [
                    'id' => $r->id, 'shop' => $r->vendor['shop'] ?? '', 'owner' => trim(($r->vendor['firstName'] ?? '').' '.($r->vendor['lastName'] ?? '')),
                    'phone' => $r->vendor['phone'] ?? '', 'approved_by' => $r->approved_by, 'created_at' => $r->created_at->toIso8601String(),
                    'state' => $r->state, 'kyc_state' => $r->kyc_state, 'cod_days' => $r->details['cod_days'] ?? [], 'has_bank' => filled($r->details['bank']['number'] ?? null), 'steps' => $r->forMarketing()['steps'],
                ]),
        ]);
    }

    /** PUT …/new-vendors/settings */
    public function updateSettings(Request $request, string $companyId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin', 403, 'Only a company admin can change this.');
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in([VendorFlow::OFF, VendorFlow::PRACTICE, VendorFlow::LIVE])],
            'dms_messages' => ['sometimes', 'boolean'],
        ]);
        // Marketing's vendors go into one company. Anywhere else this switch would do nothing.
        abort_if(($data['mode'] ?? VendorFlow::OFF) !== VendorFlow::OFF && MarketingCompany::find()?->id !== $companyId, 422,
            'Marketing is not connected to this company.');
        $setting = NewVendorSetting::for($companyId);
        $setting->fill($data + ['changed_by' => $request->user()->id, 'changed_at' => now()])->save();

        return response()->json($this->settings($setting));
    }

    private function settings(NewVendorSetting $s): array
    {
        return ['mode' => $s->mode, 'dms_messages' => $s->dms_messages, 'last_run_at' => $s->last_run_at?->toIso8601String()];
    }
}

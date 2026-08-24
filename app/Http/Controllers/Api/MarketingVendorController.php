<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Inbound: upsert vendors pushed FROM the marketing CRM (its clients) into the
 * company bound by MarketingApiTokenMiddleware (MARKETING_API_DEFAULT_COMPANY_ID).
 *
 * Dedupe key is the normalized phone (PhoneNormalizer) scoped to the company,
 * so re-sends and differing phone formats never create duplicates. New records
 * land as vendor_type='client' (they are marketing customers); existing records
 * keep their type and are updated in place.
 *
 * Writes go through Vendor::withoutEvents so the VendorObserver does NOT fire
 * and bounce the same record straight back to marketing — this is the loop
 * guard for the bidirectional sync. We set phone_normalized explicitly since
 * the model's saving hook is skipped under withoutEvents.
 */
class MarketingVendorController extends Controller
{
    public function upsert(Request $request): JsonResponse
    {
        $company = app('currentCompany');
        $companyId = $company->id;

        $data = $request->validate([
            'clients' => 'present|array|max:500',
            'clients.*.name' => 'required|string|max:255',
            'clients.*.phone' => 'required|string|max:40',
            'clients.*.email' => 'nullable|email|max:255',
            'clients.*.address' => 'nullable|string|max:1000',
            'clients.*.business_type' => 'nullable|string|max:120',
        ]);

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($data['clients'] as $row) {
            $canonical = PhoneNormalizer::canonical($row['phone']);
            if ($canonical === null) {
                $skipped++; // unusable phone → can't dedupe safely, skip

                continue;
            }

            $existing = Vendor::where('company_id', $companyId)
                ->where('phone_normalized', $canonical)
                ->first();

            $attributes = [
                'name' => $row['name'],
                'phone' => $row['phone'],
                'phone_normalized' => $canonical,
                'email' => $row['email'] ?? ($existing->email ?? null),
                'address' => $row['address'] ?? ($existing->address ?? null),
                // Industry category mirrored from marketing; distinct from
                // vendor_type. Keep the existing value when the push omits it.
                'business_type' => $row['business_type'] ?? ($existing->business_type ?? null),
            ];

            Vendor::withoutEvents(function () use ($existing, $companyId, $company, $attributes, &$created, &$updated) {
                if ($existing) {
                    $existing->update($attributes);
                    $updated++;
                } else {
                    Vendor::create($attributes + [
                        'company_id' => $companyId,
                        'vendor_type' => 'client',
                        'is_active' => true,
                        // No acting user on a token-authed sync; attribute the
                        // record to the company's owner (created_by is NOT NULL).
                        'created_by' => $company->created_by_id,
                    ]);
                    $created++;
                }
            });
        }

        Log::info('marketing.vendor_upsert', compact('created', 'updated', 'skipped'));

        return response()->json([
            'ok' => true,
            'received' => count($data['clients']),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }
}

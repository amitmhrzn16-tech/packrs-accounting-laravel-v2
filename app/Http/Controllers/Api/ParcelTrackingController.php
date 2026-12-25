<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Services\Dms\Tracking\ParcelStep;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tracking by mobile number for the company's website.
 *
 * `find` is asked by the website's server, never by a visitor's browser: the
 * key proves the caller, and the website limits how often one visitor asks.
 * Anyone can type anyone's number there, so the answer names the shop and the
 * step and nothing about the person, the address or the money.
 */
class ParcelTrackingController extends Controller
{
    private const MOST = 10;

    /** A delivered parcel is news for this long. */
    private const DELIVERED_DAYS = 14;

    public function find(Request $request): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow'];

        $link = ParcelTrackingLink::bySecret($request->bearerToken());
        if (! $link) {
            return response()->json(['message' => 'Not found.'], 404, $headers);
        }

        $typed = $request->input('phone');
        $phone = is_scalar($typed) ? PhoneNormalizer::canonical((string) $typed) : null;
        if ($phone === null) {
            return response()->json(['message' => 'Give a 10-digit mobile number.'], 422, $headers);
        }

        $fresh = now()->subDays(self::DELIVERED_DAYS)->format('Y-m-d');
        $parcels = TrackedParcel::where('company_id', $link->company_id)->where('phone', $phone)
            ->orderByDesc('changed_on')->orderByDesc('booked_on')->limit(50)->get()
            ->map(fn (TrackedParcel $p) => [
                'shop' => $p->shop,
                'step' => ParcelStep::of($p->status),
                'since' => $p->since?->format('Y-m-d'),
                'booked_on' => $p->booked_on?->format('Y-m-d'),
                'changed_on' => $p->changed_on->format('Y-m-d'),
            ])
            ->reject(fn (array $p) => $p['step'] === ParcelStep::DELIVERED && ($p['since'] ?? $p['changed_on']) < $fresh)
            // Named one by one: nothing added to the table later can end up here by accident.
            ->map(fn (array $p) => array_diff_key($p, ['changed_on' => 1]))
            ->take(self::MOST)->values();

        return response()->json([
            'read_at' => $link->read_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'parcels' => $parcels,
        ], 200, $headers);
    }

    public function show($companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        $link = ParcelTrackingLink::where('company_id', $companyId)->first();

        return response()->json(['link' => $link ? $this->present($link) : null]);
    }

    /** Make the link, or replace it. The only time the full link is returned. */
    public function issue($companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        $link = ParcelTrackingLink::firstOrNew(['company_id' => $companyId]);
        $url = $link->issue();

        return response()->json(['link' => $this->present($link->fresh()), 'url' => $url]);
    }

    public function update(Request $request, $companyId): JsonResponse
    {
        Company::findOrFail($companyId);
        $link = ParcelTrackingLink::where('company_id', $companyId)->firstOrFail();
        $link->fill($request->validate(['enabled' => 'required|boolean']))->save();

        return response()->json(['link' => $this->present($link->fresh())]);
    }

    /** As the page sees it: never the key, which is not kept. */
    private function present(ParcelTrackingLink $link): array
    {
        return $link->only(['enabled', 'read_at', 'problem', 'issued_at']) + [
            'parcels' => TrackedParcel::where('company_id', $link->company_id)->distinct()->count('package_number'),
        ];
    }
}

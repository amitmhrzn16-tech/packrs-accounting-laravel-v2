<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NcmOrder;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Services\Dms\Tracking\ParcelStep;
use App\Services\VendorMessages\EveningCount;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tracking by mobile number for the company's website.
 *
 * `find` is asked by the website's server, never by a visitor's browser: the
 * key proves the caller, and the website limits how often one visitor asks.
 * Anyone can type anyone's number there, so the answer names the shop and the
 * DMS's status and nothing about the person, the address or the money.
 */
class ParcelTrackingController extends Controller
{
    private const MOST = 10;

    /** A delivered parcel is news for this long. */
    private const DELIVERED_DAYS = 14;

    public function find(Request $request, EveningCount $evening): JsonResponse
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
        $found = TrackedParcel::where('company_id', $link->company_id)->where('phone', $phone)
            ->orderByDesc('changed_on')->orderByDesc('booked_on')->limit(50)->get();
        $numbers = $found->pluck('package_number')->all();
        $ncm = $numbers === [] ? [] : $evening->ncm($link->company_id, $numbers);
        $handed = $this->handedToNcm($link->company_id, $numbers);
        $parcels = $found
            ->map(fn (TrackedParcel $p) => $this->parcel($p, $ncm[$p->package_number]['status'] ?? null) + ($handed[$p->package_number] ?? ['ncm_id' => null, 'ncm_branch' => null, 'ncm_status' => null, 'ncm_on' => null]))
            ->reject(fn (array $p) => $p['delivered_on'] !== null && $p['delivered_on'] < $fresh)
            // Named one by one: nothing added to the table later can end up here by accident.
            ->map(fn (array $p) => array_diff_key($p, ['delivered_on' => 1]))
            ->take(self::MOST)->values();

        return response()->json([
            'read_at' => $link->read_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'parcels' => $parcels,
        ], 200, $headers);
    }

    /**
     * Nepal Can Move's own number for each parcel, the branch it goes to, so the
     * customer can call that branch, and the order's status in NCM's words.
     *
     * A parcel on its way back has a second order under the same number with
     * "-RTV" added. The number stays the plain one; the status is the return's.
     *
     * @return array<string, array{ncm_id: string, ncm_branch: ?string, ncm_status: ?string, ncm_on: ?string}>
     */
    private function handedToNcm(string $companyId, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        $orders = NcmOrder::where('company_id', $companyId)->whereIn('vendor_order_ref', $numbers)->orderBy('created_at')
            ->get(['ncm_order_id', 'vendor_order_ref', 'destination_branch', 'ncm_status'])
            ->reject(fn (NcmOrder $o) => preg_match('/cancel|return stopped/i', (string) $o->ncm_status));
        $returns = $orders->filter(fn (NcmOrder $o) => preg_match('/-RTV$/i', $o->ncm_order_id))
            ->keyBy(fn (NcmOrder $o) => substr($o->ncm_order_id, 0, -4));

        return $orders->filter(fn (NcmOrder $o) => ctype_digit((string) $o->ncm_order_id))
            ->keyBy('vendor_order_ref')
            ->map(function (NcmOrder $o) use ($returns) {
                $back = $returns->get($o->ncm_order_id);
                [$status, $on] = ParcelStep::ncmWords($back->ncm_status ?? $o->ncm_status);

                return [
                    'ncm_id' => $o->ncm_order_id,
                    'ncm_branch' => filled($o->destination_branch) ? trim($o->destination_branch) : null,
                    'ncm_status' => $back && $status !== null ? "Return: {$status}" : $status,
                    'ncm_on' => $on,
                ];
            })
            ->all();
    }

    /** Nothing here but the shop, the steps, their times and a reason from our own list. */
    private function parcel(TrackedParcel $p, ?string $ncm): array
    {
        $step = ParcelStep::of($p->status);
        $since = $p->since?->format('Y-m-d');
        $journey = $p->journey ?? [];

        // Handed to Nepal Can Move, the DMS often stays at In Transit while NCM knows more.
        // The status stays the DMS's own; what NCM knows is said beside it.
        $partner = $ncm !== null && in_array($step, ['picked_up', 'at_office', 'on_the_way', 'with_us'], true)
            ? ParcelStep::fromNcm($ncm) : null;

        // Kept before the DMS's words were, and not read again yet.
        $at = array_key_last($journey);
        if ($at !== null && $journey[$at]['step'] === $step) {
            $journey[$at]['status'] ??= ParcelStep::words($p->status);
        }
        $journey = array_map(fn (array $s) => ['step' => $s['step'], 'status' => $s['status'] ?? null] + $s, $journey);
        if ($p->booked_on && ($journey[0]['step'] ?? null) !== 'booked') {
            array_unshift($journey, ['step' => 'booked', 'status' => null, 'at' => $p->booked_on->format('Y-m-d'), 'why' => null, 'until' => null]);
        }
        $last = $journey === [] ? null : end($journey);
        $delivered = collect($journey)->firstWhere('step', ParcelStep::DELIVERED);

        return [
            'shop' => $p->shop,
            'step' => $step,
            'status' => ParcelStep::words($p->status),
            'partner' => $partner === $step ? null : $partner,
            'since' => $since,
            'booked_on' => $p->booked_on?->format('Y-m-d'),
            'why' => ($last['step'] ?? null) === $step ? $last['why'] : null,
            'until' => ($last['step'] ?? null) === $step ? $last['until'] : null,
            'journey' => $journey,
            'delivered_on' => in_array(ParcelStep::DELIVERED, [$step, $partner], true)
                ? substr($delivered['at'] ?? $since ?? $p->changed_on->format('Y-m-d'), 0, 10) : null,
        ];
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

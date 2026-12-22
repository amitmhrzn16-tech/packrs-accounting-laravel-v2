<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\NcmBalanceLink;
use App\Models\NcmConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The private link a phone widget reads the NCM balance from.
 *
 * `read` is the link itself and has no sign-in: the secret in the path is what
 * proves the caller, as with the NCM webhook. It only ever returns the figures
 * last stored. Opening it never makes this server contact NCM, so nobody who
 * holds the link can use it to load NCM's portal.
 *
 * The rest is for the NCM page and takes the page's own rights.
 */
class NcmBalanceLinkController extends Controller
{
    public function read(string $secret): JsonResponse
    {
        $link = NcmBalanceLink::bySecret($secret);

        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow'];

        if (! $link) {
            // The same answer for a wrong, replaced or switched-off link.
            return response()->json(['message' => 'Not found.'], 404, $headers);
        }

        // Named one by one: nothing added to the table later can end up here
        // by accident.
        return response()->json([
            'at' => $link->read_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'goal' => $link->goal,
            'pendingCod' => $link->pending_cod,
            'codParcels' => $link->pending_cod_parcels,
            'pendingValue' => $link->pending_value,
            'valueParcels' => $link->pending_value_parcels,
        ], 200, $headers);
    }

    public function show($companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $link = NcmBalanceLink::where('company_id', $companyId)->first();

        return response()->json(['link' => $link ? $this->present($link) : null]);
    }

    /** Make the link, or replace it. The only time the full link is returned. */
    public function issue(Request $request, $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $validated = $request->validate(['goal' => 'nullable|numeric|min:1|max:99999999']);

        $config = NcmConfig::where('company_id', $companyId)->first();
        if (! $config || blank($config->portal_email) || blank($config->getRawOriginal('portal_password'))) {
            return response()->json([
                'message' => 'Save the NCM portal email and password first. The figures are read with that login.',
            ], 422);
        }

        $link = NcmBalanceLink::firstOrNew(['company_id' => $companyId], ['goal' => 700000]);
        if (isset($validated['goal'])) {
            $link->goal = $validated['goal'];
        }
        $url = $link->issue();

        return response()->json(['link' => $this->present($link->fresh()), 'url' => $url]);
    }

    /** Switch it off or on again, or change the amount it counts towards. */
    public function update(Request $request, $companyId): JsonResponse
    {
        Company::findOrFail($companyId);

        $validated = $request->validate([
            'enabled' => 'sometimes|required|boolean',
            'goal' => 'sometimes|required|numeric|min:1|max:99999999',
        ]);

        $link = NcmBalanceLink::where('company_id', $companyId)->firstOrFail();

        if (isset($validated['goal'])) {
            $link->goal = $validated['goal'];
        }

        if (array_key_exists('enabled', $validated)) {
            $request->boolean('enabled') ? $link->startAgain() : $link->enabled = false;
        }

        $link->save();

        return response()->json(['link' => $this->present($link->fresh())]);
    }

    /** As the page sees it: never the link, which is not kept. */
    private function present(NcmBalanceLink $link): array
    {
        return $link->only([
            'enabled', 'goal', 'pending_cod', 'pending_cod_parcels', 'pending_value',
            'pending_value_parcels', 'read_at', 'last_attempted_at', 'last_error',
            'stopped_at', 'issued_at',
        ]);
    }
}

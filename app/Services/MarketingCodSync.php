<?php

namespace App\Services;

use App\Models\CodCashout;
use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pushes COD cashout details to an external marketing site.
 *
 * Driven by the scheduled `marketing:sync-cod-cashouts` command. Each batch
 * carries the vendor's name + phone so the marketing site can match the
 * cashout to its own vendor record (its stated key: vendor name + number).
 *
 * Like SlackNotifier, this is a silent no-op until MARKETING_SYNC_URL is set,
 * so it is safe to ship before the marketing site's receiver exists. Once the
 * URL is configured, the next scheduled run begins pushing.
 *
 * A row is (re)sent whenever marketing_synced_at is NULL or older than
 * updated_at, so creates, edits, and approvals all propagate. The synced
 * marker is written with a raw UPDATE so it never bumps updated_at (which
 * would otherwise trigger an endless re-sync loop) or emits an EntryLog row.
 */
class MarketingCodSync
{
    /** @return array{configured: bool, found: int, sent: int, dry_run: bool} */
    public function run(int $limit = 200, bool $dryRun = false): array
    {
        $url = trim((string) config('app.marketing_sync_url'));
        $secret = trim((string) config('app.marketing_sync_secret'));

        $pending = CodCashout::query()
            ->where(function ($q) {
                $q->whereNull('marketing_synced_at')
                    ->orWhereColumn('updated_at', '>', 'marketing_synced_at');
            })
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        $result = [
            'configured' => $url !== '',
            'found' => $pending->count(),
            'sent' => 0,
            'dry_run' => $dryRun,
        ];

        if ($pending->isEmpty()) {
            return $result;
        }

        $records = $this->buildRecords($pending);

        if ($dryRun) {
            return $result; // nothing posted, nothing marked
        }

        // No destination configured yet → leave rows unmarked so they flush
        // automatically once the URL is set. Mirrors SlackNotifier's no-op.
        if ($url === '') {
            return $result;
        }

        $payload = [
            'source' => 'packrs-accounting',
            'synced_at' => now()->toIso8601String(),
            'cod_cashouts' => $records,
        ];

        try {
            $request = Http::timeout(15)->asJson();
            if ($secret !== '') {
                $request = $request->withToken($secret);
            }
            $response = $request->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('MarketingCodSync request failed', ['error' => $e->getMessage()]);

            return $result;
        }

        if (! $response->successful()) {
            Log::warning('MarketingCodSync non-2xx response', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return $result;
        }

        // Mark the batch synced via a raw UPDATE so updated_at is untouched.
        DB::table('cod_cashouts')
            ->whereIn('id', $pending->pluck('id')->all())
            ->update(['marketing_synced_at' => now()]);

        $result['sent'] = $pending->count();

        return $result;
    }

    /**
     * Shape each cashout for the marketing site, attaching the matched
     * vendor's phone + light profile. cod_cashouts has no vendor_id, so the
     * vendor is resolved by company + case-insensitive name (the same key the
     * inbound lookup endpoint uses). Resolved once per (company, name) pair.
     *
     * @param  Collection<int, CodCashout>  $cashouts
     * @return array<int, array<string, mixed>>
     */
    private function buildRecords($cashouts): array
    {
        $vendorCache = [];

        return $cashouts->map(function (CodCashout $c) use (&$vendorCache) {
            $key = $c->company_id.'|'.mb_strtolower(trim((string) $c->vendor_name));
            if (! array_key_exists($key, $vendorCache)) {
                $vendorCache[$key] = Vendor::where('company_id', $c->company_id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $c->vendor_name))])
                    ->first();
            }
            $vendor = $vendorCache[$key];

            $charges = (float) $c->commission
                + (float) $c->inside_valley_charges
                + (float) $c->outside_valley_charges
                + (float) $c->banking_charges
                + (float) $c->cancellation_charges
                + (float) $c->additional_charges;

            return [
                'id' => $c->id,
                'company_id' => $c->company_id,
                'vendor_name' => $c->vendor_name,
                'vendor_phone' => $vendor?->phone,          // match key on their side
                'vendor_email' => $vendor?->email,
                'vendor_type' => $vendor?->vendor_type,
                'date' => optional($c->date)->toDateString(),
                'collection_amount' => (float) $c->collection_amount,
                'cashout_amount' => (float) $c->cashout_amount,
                'commission' => (float) $c->commission,
                'total_charges' => round($charges, 2),
                'payment_method' => $c->payment_method,
                'reference_no' => $c->reference_no,
                'status' => $c->status,
                'updated_at' => optional($c->updated_at)->toIso8601String(),
            ];
        })->all();
    }
}

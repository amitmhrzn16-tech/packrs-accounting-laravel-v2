<?php

namespace App\Services;

use App\Models\CodCashout;
use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pushes approved COD cashouts to the marketing system's inbound webhook
 * (services.marketing.sync_url), mirroring the contract its
 * PackrsCashoutWebhookController enforces:
 *
 *   - POST JSON, Authorization: Bearer <services.marketing.sync_secret>
 *   - Body: { source, synced_at, cod_cashouts: [...] }, max 200 rows/call
 *   - The receiver upserts by `id`, so replays are safe and never duplicate
 *   - Stamp marketing_synced_at ONLY on a 2xx; leave NULL on any failure so
 *     the cod-cashouts:sync-marketing sweep can resend the miss
 *
 * Best-effort and synchronous, matching the SlackNotifier convention: a
 * failure here never throws into the caller (an approve request must still
 * succeed even if marketing is down).
 */
class MarketingCashoutSync
{
    /** HTTP timeout per request, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** Max rows per request (the receiver rejects > 200). */
    private const BATCH_SIZE = 200;

    /**
     * Push a single cashout. Returns true when it was accepted (2xx) and
     * stamped, false on any failure or when marketing sync is unconfigured.
     */
    public function push(CodCashout $cashout): bool
    {
        return $this->send(collect([$cashout])) === 1;
    }

    /**
     * Push many cashouts in batches of 200. Returns the number successfully
     * delivered and stamped.
     */
    public function pushMany(Collection $cashouts): int
    {
        return (int) $cashouts
            ->chunk(self::BATCH_SIZE)
            ->sum(fn (Collection $batch) => $this->send($batch->values()));
    }

    /**
     * Send one batch (≤ 200). Stamps marketing_synced_at on the rows only on
     * a 2xx. Returns the number of rows delivered (0 on failure/misconfig).
     */
    private function send(Collection $batch): int
    {
        if ($batch->isEmpty()) {
            return 0;
        }

        $url = (string) config('services.marketing.sync_url');
        $secret = (string) config('services.marketing.sync_secret');

        // Unconfigured → silent no-op (mirrors SlackNotifier). The sweep
        // command will keep these rows pending until it's wired up.
        if ($url === '' || $secret === '') {
            Log::warning('marketing.cod_cashout_sync.not_configured', [
                'url_set' => $url !== '',
                'secret_set' => $secret !== '',
            ]);

            return 0;
        }

        $payload = [
            'source' => 'packrs-accounting',
            'synced_at' => now()->toIso8601String(),
            'cod_cashouts' => $batch->map(fn (CodCashout $c) => $this->mapRow($c))->all(),
        ];

        try {
            $response = Http::withToken($secret)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('marketing.cod_cashout_sync.request_failed', [
                'count' => $batch->count(),
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        if (! $response->successful()) {
            Log::warning('marketing.cod_cashout_sync.non_2xx', [
                'count' => $batch->count(),
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 500),
            ]);

            return 0;
        }

        // Stamp via the base query builder so we don't bump updated_at (an
        // Eloquent mass-update would) — keeping marketing_synced_at == the
        // value we just sent, so the sweep's "updated_at > synced_at" check
        // doesn't immediately re-flag these rows.
        CodCashout::whereIn('id', $batch->pluck('id'))
            ->toBase()
            ->update(['marketing_synced_at' => now()]);

        Log::info('marketing.cod_cashout_sync.ok', [
            'count' => $batch->count(),
            'status' => $response->status(),
        ]);

        return $batch->count();
    }

    /**
     * Map an accounting CodCashout to the marketing webhook contract.
     *
     * CodCashout only carries vendor_name, so we enrich phone/email/type from
     * the company's Vendor directory — the receiver links the record to its
     * local Client by name + phone, which fails without the phone.
     *
     * @return array<string, mixed>
     */
    private function mapRow(CodCashout $c): array
    {
        $vendor = $this->resolveVendor($c);

        return [
            'id' => $c->id,
            'company_id' => $c->company_id,
            'vendor_name' => $c->vendor_name,
            'vendor_phone' => $vendor?->phone,
            'vendor_email' => $vendor?->email,
            'vendor_type' => $vendor?->vendor_type,
            'date' => optional($c->date)->toDateString(),
            'collection_amount' => (float) $c->collection_amount,
            'cashout_amount' => (float) $c->cashout_amount,
            'commission' => (float) ($c->commission ?? 0),
            'total_charges' => $this->totalCharges($c),
            'payment_method' => $c->payment_method,
            'reference_no' => $c->reference_no,
            'status' => $this->mapStatus($c->status),
            'updated_at' => optional($c->updated_at)->toIso8601String(),
        ];
    }

    private function resolveVendor(CodCashout $c): ?Vendor
    {
        if (empty($c->vendor_name)) {
            return null;
        }

        return Vendor::where('company_id', $c->company_id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($c->vendor_name))])
            ->first();
    }

    /**
     * Sum of every charge component — matches how the mirrored "Delivery
     * charges" income Transaction is computed in CodCashoutController.
     */
    private function totalCharges(CodCashout $c): float
    {
        return round(
            (float) ($c->commission ?? 0)
            + (float) ($c->inside_valley_charges ?? 0)
            + (float) ($c->outside_valley_charges ?? 0)
            + (float) ($c->banking_charges ?? 0)
            + (float) ($c->cancellation_charges ?? 0)
            + (float) ($c->additional_charges ?? 0),
            2
        );
    }

    /**
     * Normalize accounting status to the marketing enum
     * (pending | completed | cancelled). The reject flow already writes
     * 'cancelled', but map 'rejected' too for any older/edge rows.
     */
    private function mapStatus(?string $status): string
    {
        return match ($status) {
            'completed' => 'completed',
            'cancelled', 'rejected' => 'cancelled',
            default => 'pending',
        };
    }
}

<?php

namespace App\Services;

use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pushes accounting vendors to the marketing CRM's client list, keeping the
 * two directories in sync. Driven by VendorObserver (on create/update of a
 * default-company vendor) and by the marketing:backfill-vendors command.
 *
 * Marketing dedupes on the normalized phone, so re-sends are safe and never
 * create duplicates. Like SlackNotifier / MarketingCodSync this is best-effort
 * and a silent no-op until MARKETING_CLIENTS_URL is set — it never throws into
 * the caller (a vendor save must succeed even if marketing is down).
 *
 * Only the safe common subset of fields is shared (name, phone, email,
 * address, business_type) — banking/KYC fields never leave accounting, and
 * vendor_type (the accounting-internal relationship class) is not synced.
 */
class MarketingClientSync
{
    private const TIMEOUT_SECONDS = 8;

    private const BATCH_SIZE = 200;

    public function push(Vendor $vendor): bool
    {
        return $this->send(collect([$vendor])) === 1;
    }

    /** @return int number of vendors accepted by marketing */
    public function pushMany(Collection $vendors): int
    {
        return (int) $vendors
            ->chunk(self::BATCH_SIZE)
            ->sum(fn (Collection $batch) => $this->send($batch->values()));
    }

    private function send(Collection $vendors): int
    {
        if ($vendors->isEmpty()) {
            return 0;
        }

        $url = trim((string) config('app.marketing_clients_url'));
        $secret = trim((string) config('app.marketing_sync_secret'));

        if ($url === '') {
            return 0; // silent no-op until configured (mirrors MarketingCodSync)
        }

        $payload = [
            'source' => 'packrs-accounting',
            'synced_at' => now()->toIso8601String(),
            'clients' => $vendors->map(fn (Vendor $v) => [
                'name' => $v->name,
                'phone' => $v->phone,
                'email' => $v->email,
                'address' => $v->address,
                'business_type' => $v->business_type,
            ])->all(),
        ];

        try {
            $request = Http::timeout(self::TIMEOUT_SECONDS)->asJson();
            if ($secret !== '') {
                $request = $request->withToken($secret);
            }
            $response = $request->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('MarketingClientSync request failed', ['error' => $e->getMessage()]);

            return 0;
        }

        if (! $response->successful()) {
            Log::warning('MarketingClientSync non-2xx response', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return 0;
        }

        return $vendors->count();
    }
}

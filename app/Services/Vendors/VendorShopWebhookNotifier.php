<?php

namespace App\Services\Vendors;

use App\Models\CodCashout;
use App\Models\DmsPackage;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Vendor;
use App\Models\VendorShopWebhookDelivery;
use App\Support\OutboundUrl;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * The outbound half of the vendor-shop link: telling a shop that its money moved.
 *
 * ─── WHY THE WORDS ARE THEIRS ───────────────────────────────────────────────
 * The shop's receiver was written before this existed. It maps an incoming
 * event name onto one of five financial facts using a fixed vocabulary in its
 * own `config/packrs.events`, by exact match or substring — and the canonical
 * words "handover" and "settled" are NOT in those lists. Sending what we call
 * the event would land as "unrecognised, stored only", which looks like a
 * working link that posts nothing.
 *
 * So EVENT_WORDS below sends the word its matcher actually recognises. Change
 * one of these only against the shop's config, never on how it reads here.
 *
 * ─── WHY `status` REPEATS `event` ───────────────────────────────────────────
 * Its matcher consults the event name AND the status field, and takes the first
 * of the five it can match on either. Our raw DMS status is free text from the
 * courier's own screens: "Cancelled by vendor - returned" would match `returned`
 * before the loop ever reached `cancelled`, and the shop would reverse a sale it
 * should have cancelled. Sending the mapped word in both fields makes the
 * payload unambiguous by construction; the courier's own wording is carried
 * alongside as `courier_status`, which its matcher never reads.
 *
 * ─── SIGNING ────────────────────────────────────────────────────────────────
 * HMAC-SHA256 of the raw body, hex, in `X-Packrs-Signature`, with the send time
 * in `X-Packrs-Timestamp` against their 300s replay window. Their verifier does
 * not sign the timestamp header, so that window is only worth as much as the
 * header it trusts — we therefore also carry `sent_at` INSIDE the signed body,
 * where it cannot be edited. That costs nothing today and makes the check real
 * the day they bind the two.
 *
 * The body is re-serialised and re-signed on every attempt, because `sent_at`
 * moves. `event_id` does not: it is the outbox row, so their idempotency keys a
 * retry to the same event rather than to a second one.
 * ────────────────────────────────────────────────────────────────────────────
 */
class VendorShopWebhookNotifier
{
    public const SIGNATURE_HEADER = 'X-Packrs-Signature';

    public const TIMESTAMP_HEADER = 'X-Packrs-Timestamp';

    public const TIMEOUT_SECONDS = 10;

    /** Where the shop listens when the connection carries only a base URL. */
    public const DEFAULT_PATH = '/webhooks/packrs';

    /** Logged under this module so a connection's event list can be filtered. */
    public const MODULE = 'vendor_shop';

    public const EVENT_HANDOVER = 'handover';

    public const EVENT_DELIVERED = 'delivered';

    public const EVENT_RETURNED = 'returned';

    public const EVENT_CANCELLED = 'cancelled';

    public const EVENT_SETTLED = 'settled';

    public const EVENTS = [
        self::EVENT_HANDOVER,
        self::EVENT_DELIVERED,
        self::EVENT_RETURNED,
        self::EVENT_CANCELLED,
        self::EVENT_SETTLED,
    ];

    /** Our name for the event → the word the shop's matcher recognises. */
    private const EVENT_WORDS = [
        self::EVENT_HANDOVER => 'picked_up',
        self::EVENT_DELIVERED => 'delivered',
        self::EVENT_RETURNED => 'returned',
        self::EVENT_CANCELLED => 'cancelled',
        self::EVENT_SETTLED => 'remittance.settled',
    ];

    /**
     * Courier status text → event. Substring match on the lowered status.
     *
     * Order is the whole point: a parcel reading "Returned - Delivered to
     * vendor" is a return, not a delivery, so the reversing events are tested
     * before the paying one.
     */
    private const STATUS_WORDS = [
        self::EVENT_CANCELLED => ['cancel', 'void', 'rejected'],
        self::EVENT_RETURNED => ['return', 'rto'],
        self::EVENT_DELIVERED => ['delivered', 'online pay', 'cod collected', 'completed'],
        self::EVENT_HANDOVER => ['dispatch', 'in transit', 'on the way', 'picked', 'pickup', 'handover', 'received'],
    ];

    public function __construct(private readonly VendorShopStatement $statements) {}

    // ── Enqueue ─────────────────────────────────────────────────────────────

    /**
     * A package's status moved. Tell whoever is listening for that vendor.
     *
     * Called from the observer on every save, so it must be cheap when nothing
     * relevant changed — the caller checks that first.
     */
    public function packageChanged(DmsPackage $package): void
    {
        $event = $this->eventFor($package);

        if ($event === null) {
            return;
        }

        // Cheapest question first. A DMS sync walks thousands of parcels
        // through here, and on a company with no shop links this one indexed
        // query is the whole cost — resolving the vendor would double it for
        // an answer nobody is waiting for.
        $connections = $this->webhookConnections($package->company_id);

        if ($connections->isEmpty()) {
            return;
        }

        $vendor = $this->vendorFor($package);

        foreach ($this->forVendor($connections, $vendor, $event) as $connection) {
            $this->queue(
                connection: $connection,
                event: $event,
                // Once per (package, event). A sync that re-reads yesterday's
                // page re-saves the same rows unchanged, and a second
                // "delivered" would have the shop relieve one receivable twice.
                dedupeKey: "package:{$package->package_number}:{$event}",
                subjectType: 'package',
                subjectId: (string) $package->getKey(),
                payload: $this->packagePayload($package, $event, $connection),
                vendorId: $vendor?->id,
            );
        }
    }

    /**
     * A cashout completed: the money actually left. Announce the settlement.
     *
     * The shop reacts by fetching the statement by reference and posting it, so
     * the payload is the statement itself — that is what it falls back to when
     * the fetch fails, and the two must agree.
     */
    public function cashoutSettled(CodCashout $cashout): void
    {
        if ($cashout->status !== 'completed') {
            // It was queued and then withdrawn, or it never settled. Pull back
            // anything we have not handed over yet; a notification already sent
            // cannot be recalled — there is no "unsettle" in the vocabulary —
            // and the shop learns the truth from its next statement pull.
            $this->withdrawUnsent('cod_cashout', (string) $cashout->getKey());

            return;
        }

        $connections = $this->webhookConnections($cashout->company_id);

        if ($connections->isEmpty()) {
            return;
        }

        $vendor = $this->vendorByName($cashout->company_id, $cashout->vendor_name);

        foreach ($this->forVendor($connections, $vendor, self::EVENT_SETTLED) as $connection) {
            $statement = $this->statements->for($cashout, $cashout->company_id);

            $this->queue(
                connection: $connection,
                event: self::EVENT_SETTLED,
                dedupeKey: 'cod_cashout:'.$cashout->getKey().':settled',
                subjectType: 'cod_cashout',
                subjectId: (string) $cashout->getKey(),
                // array_merge, not `+`: the union operator keeps the LEFT
                // side's keys, so the statement's own status ("completed")
                // would survive — and their matcher reads "completed" as a
                // delivery. The settlement would post as one.
                payload: array_merge($statement, [
                    'event' => self::EVENT_WORDS[self::EVENT_SETTLED],
                    'status' => self::EVENT_SETTLED,
                    'cashout_status' => $cashout->status,
                    'ref_id' => $cashout->reference_no ?: (string) $cashout->getKey(),
                    'courier' => $connection->company?->name,
                ]),
                vendorId: $vendor?->id,
            );
        }
    }

    /** Drop queued-but-unsent notifications about a record that no longer says what they say. */
    public function withdrawUnsent(string $subjectType, string $subjectId): void
    {
        VendorShopWebhookDelivery::where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->unsent()
            ->delete();
    }

    // ── Delivery ────────────────────────────────────────────────────────────

    /**
     * Send one queued notification.
     *
     * Never throws: a shop that is down, slow, or answering with an HTML error
     * page is an ordinary Tuesday, and the drain has to keep going through it.
     *
     * @return bool whether the shop accepted it
     */
    public function deliver(VendorShopWebhookDelivery $delivery): bool
    {
        $connection = $delivery->connection;
        $url = $connection ? $this->webhookUrl($connection) : null;
        $secret = (string) ($connection?->signing_secret ?? '');

        // No secret is a refusal, not a downgrade: their receiver rejects
        // unsigned calls, and sending anyway would only fill both logs.
        if ($connection === null || $url === null || $secret === '') {
            $this->fail($delivery, null, match (true) {
                $connection === null => 'The connection this was queued for no longer exists.',
                $url === null => 'No webhook URL on this connection.',
                default => 'No signing secret on this connection — an unsigned call would be refused.',
            });

            return false;
        }

        // The shop names this URL itself when it claims its setup link, so it
        // is checked here as well as on the way in: a receiver that points at
        // our own network is refused, not delivered to.
        if ($reason = OutboundUrl::reasonItIsUnsafe($url)) {
            $this->fail($delivery, null, 'Webhook URL refused: '.$reason, $connection);

            return false;
        }

        $delivery->increment('attempts');

        // Stamped per attempt, inside the signed body as well as the header.
        $body = $delivery->payload + [
            'event_id' => $delivery->id,
            'sent_at' => now()->toIso8601String(),
            'attempt' => $delivery->attempts,
        ];

        $raw = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    self::SIGNATURE_HEADER => hash_hmac('sha256', $raw, $secret),
                    self::TIMESTAMP_HEADER => (string) now()->getTimestamp(),
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->withBody($raw, 'application/json')
                ->post($url);
        } catch (ConnectionException $e) {
            $this->fail($delivery, null, $e->getMessage(), $connection);

            return false;
        }

        if (! $response->successful()) {
            $this->fail($delivery, $response->status(), $response->body(), $connection);

            return false;
        }

        $delivery->forceFill([
            'status' => VendorShopWebhookDelivery::STATUS_SENT,
            'http_status' => $response->status(),
            'delivered_at' => now(),
            'next_attempt_at' => null,
            'last_error' => null,
        ])->save();

        $connection->forceFill(['last_webhook_at' => now()])->saveQuietly();

        $this->log($delivery, IntegrationEvent::STATUS_OK, $response->status(), null);

        return true;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Which of the five a package's current state represents, or null.
     *
     * A delivery date is checked before the status text because it is the
     * structural fact — status strings differ between DMS installs, but a
     * delivery date is only ever written when the parcel landed.
     */
    private function eventFor(DmsPackage $package): ?string
    {
        $status = mb_strtolower(trim((string) $package->status));

        foreach (self::STATUS_WORDS as $event => $words) {
            foreach ($words as $word) {
                if ($status !== '' && str_contains($status, $word)) {
                    return $event;
                }
            }
        }

        return $package->delivery_date !== null ? self::EVENT_DELIVERED : null;
    }

    /**
     * Every shop link on this company that is switched on.
     *
     * `whereNotNull('vendor_id')` for the same reason the read endpoints refuse
     * a company-wide token: each of these carries one vendor's money, and there
     * is no safe default for "which".
     *
     * @return Collection<int, IntegrationConnection>
     */
    private function webhookConnections(?string $companyId)
    {
        if ($companyId === null) {
            return collect();
        }

        return IntegrationConnection::query()
            ->where('company_id', $companyId)
            ->whereNotNull('vendor_id')
            ->where('is_active', true)
            ->where('webhook_enabled', true)
            ->with('company:id,name')
            ->get();
    }

    /**
     * @param  Collection<int, IntegrationConnection>  $connections
     * @return Collection<int, IntegrationConnection>
     */
    private function forVendor($connections, ?Vendor $vendor, string $event)
    {
        if ($vendor === null) {
            // A parcel we cannot attribute to a vendor has no shop to tell.
            return collect();
        }

        return $connections
            ->where('vendor_id', $vendor->id)
            ->filter(fn (IntegrationConnection $c) => $this->sends($c, $event));
    }

    /** Null `webhook_events` means all five; a list narrows it. */
    private function sends(IntegrationConnection $connection, string $event): bool
    {
        $wanted = $connection->webhook_events;

        return ! is_array($wanted) || $wanted === [] || in_array($event, $wanted, true);
    }

    /**
     * The shop's receiver. An explicit `webhook_url` wins; otherwise it is
     * derived from the base URL the connection already carries, since the
     * shop's path is fixed.
     */
    public function webhookUrl(IntegrationConnection $connection): ?string
    {
        $explicit = trim((string) $connection->webhook_url);
        if ($explicit !== '') {
            return $explicit;
        }

        $base = trim((string) $connection->target_url);

        return $base === '' ? null : rtrim($base, '/').self::DEFAULT_PATH;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function queue(
        IntegrationConnection $connection,
        string $event,
        string $dedupeKey,
        string $subjectType,
        string $subjectId,
        array $payload,
        ?string $vendorId,
    ): void {
        try {
            VendorShopWebhookDelivery::create([
                'connection_id' => $connection->id,
                'company_id' => $connection->company_id,
                'vendor_id' => $vendorId,
                'event' => $event,
                'dedupe_key' => $dedupeKey,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'payload' => $payload,
                'status' => VendorShopWebhookDelivery::STATUS_PENDING,
            ]);
        } catch (QueryException $e) {
            // The unique index did its job: this event is already queued or
            // already sent. Nothing to do, and nothing worth logging — a sync
            // re-reading the same page hits this on every run.
            if (! $this->isDuplicate($e)) {
                throw $e;
            }
        }
    }

    private function isDuplicate(QueryException $e): bool
    {
        // 23000 / 23505 across MySQL, SQLite and Postgres.
        return str_starts_with((string) $e->getCode(), '23');
    }

    /**
     * @return array<string, mixed>
     */
    private function packagePayload(DmsPackage $package, string $event, IntegrationConnection $connection): array
    {
        $occurred = $event === self::EVENT_DELIVERED
            ? ($package->delivery_date ?? $package->updated_at)
            : ($package->updated_at ?? $package->created_date);

        return [
            'event' => self::EVENT_WORDS[$event],
            'action' => $event,
            'status' => $event,
            // The courier's own wording, kept for display and for the day
            // somebody asks why we mapped it the way we did. Deliberately under
            // a key the shop's field matcher does not consult.
            'courier_status' => $package->status,

            'package_id' => $package->package_number,
            'package_number' => $package->package_number,
            // The shop's own order number — the join back to the sale.
            'ref_id' => $package->order_ref,
            'reference' => $package->order_ref,

            'package_amount' => round((float) $package->cod_amount, 2),
            'delivery_charge' => round((float) $package->delivery_charge, 2),

            'customer_name' => $package->customer_name,
            'branch' => $package->branch,
            'rider_name' => $package->rider_name,
            'delivered_date' => $package->delivery_date?->toDateString(),
            'timestamp' => $occurred?->toIso8601String(),

            'vendor_name' => $package->vendor_name,
            'courier' => $connection->company?->name,
        ];
    }

    private function vendorFor(DmsPackage $package): ?Vendor
    {
        $mapped = $package->vendorAccount?->vendor;

        return $mapped ?: $this->vendorByName($package->company_id, $package->vendor_name);
    }

    /** The vendor is free text on both packages and cashouts, so the match is by name. */
    private function vendorByName(?string $companyId, ?string $name): ?Vendor
    {
        $name = mb_strtolower(trim((string) $name));

        if ($companyId === null || $name === '') {
            return null;
        }

        return Vendor::where('company_id', $companyId)
            ->whereRaw('LOWER(name) = ?', [$name])
            ->first();
    }

    private function fail(
        VendorShopWebhookDelivery $delivery,
        ?int $httpStatus,
        string $message,
        ?IntegrationConnection $connection = null,
    ): void {
        $next = $delivery->nextBackoff();

        $delivery->forceFill([
            'status' => $next === null
                ? VendorShopWebhookDelivery::STATUS_DEAD
                : VendorShopWebhookDelivery::STATUS_FAILED,
            'http_status' => $httpStatus,
            'next_attempt_at' => $next,
            'last_error' => mb_substr($message, 0, 1000),
        ])->save();

        $this->log($delivery, IntegrationEvent::STATUS_FAILED, $httpStatus, $message, $connection);
    }

    private function log(
        VendorShopWebhookDelivery $delivery,
        string $status,
        ?int $httpStatus,
        ?string $message,
        ?IntegrationConnection $connection = null,
    ): void {
        IntegrationEvent::record([
            'connection_id' => $delivery->connection_id,
            'company_id' => $delivery->company_id,
            'direction' => IntegrationEvent::DIRECTION_PUSH,
            'module' => self::MODULE,
            'action' => $delivery->event,
            'record_id' => $delivery->subject_id,
            'status' => $status,
            'http_status' => $httpStatus,
            'message' => $message,
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodCashout;
use App\Models\DmsPackage;
use App\Models\ExchangeOrder;
use App\Models\IntegrationConnection;
use App\Models\Vendor;
use App\Models\VendorShopOrder;
use App\Services\Vendors\VendorShopStatement;
use App\Services\Vendors\VendorShopWebhookNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The API a vendor shop calls to reconcile its own money with ours.
 *
 * ─── WHY THESE EXACT NAMES ──────────────────────────────────────────────────
 * The shop system (ShopKing / vendor-inventory) already ships a complete client
 * for this link — PackrsClient, PackrsAccountingService, remittance tables, a
 * signed webhook receiver. Its config names the endpoints it expects and admits
 * they were written ahead of any published spec. Since both sides are ours, the
 * cheapest way to make that contract real is to serve exactly those names:
 *
 *   GET  get_user_details_by_access_token   confirm the token, name the vendor
 *   GET  get_payment_statements             settlements for a period
 *   GET  get_payment_statement/{reference}  one settlement, with its lines
 *
 * Shipment creation and tracking are deliberately NOT here: parcels live in the
 * DMS, this system holds the money. Proxying them would make a DMS outage look
 * like an accounting outage.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * ─── WHAT A STATEMENT IS ────────────────────────────────────────────────────
 * A completed `CodCashout` — the courier settling a vendor's COD. Its lines are
 * the delivered packages behind it. The shop reads this into its own ledger:
 * gross COD relieves its Packrs control account, fees post as delivery charges,
 * and the net is what actually reached its bank.
 *
 * Only `completed` cashouts are returned. A draft is a plan, not money, and a
 * shop that booked one would be recording a payment nobody made.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Auth is the connection's `inbound_secret` as a Bearer token. A connection
 * carrying a `vendor_id` may only ever see that vendor's figures — resolving
 * the token resolves the scope, so no request can widen it.
 */
class VendorShopApiController extends Controller
{
    /**
     * Exchange a one-time pairing link for this connection's credentials.
     *
     * The other system calls this once, with no prior credential — the link IS
     * the credential, which is why it is single-use and short-lived. On success
     * it is consumed; a second attempt gets the same answer as a link that never
     * existed.
     *
     * Deliberately does not distinguish "expired", "already claimed" and
     * "no such link": all three mean the same thing to the caller, and telling
     * them apart only helps somebody probing.
     */
    public function claimSetup(Request $request, string $token): JsonResponse
    {
        $connection = IntegrationConnection::where('setup_token', $token)
            ->where('is_active', true)
            ->with(['company', 'vendor'])
            ->first();

        if (! $connection || ! $connection->setupTokenIsUsable()) {
            return response()->json([
                'status' => false,
                'message' => 'This setup link is not valid. Ask for a new one.',
            ], 404);
        }

        // The shop may name its own receiver here. This is the one moment the
        // two systems are talking, and the alternative is an operator copying a
        // URL between two apps — the step that gets skipped, after which the
        // link looks connected and silently tells the shop nothing. Optional:
        // the courier can still set or override it in Settings.
        //
        // Accepting a caller-supplied URL widens nothing: whoever holds this
        // link is about to receive the read token for the same vendor's money.
        $claimed = $request->validate([
            'webhook_url' => ['nullable', 'url', 'max:2048'],
        ]);

        // Consume it before handing anything back: if the response is lost in
        // transit the link is still spent, and a fresh one is cheap. Better a
        // wasted link than one that works twice.
        $connection->forceFill([
            'setup_claimed_at' => now(),
            'setup_claimed_ip' => $request->ip(),
            'setup_token_expires_at' => now(),
        ] + array_filter([
            'webhook_url' => $claimed['webhook_url'] ?? null,
        ]))->save();

        // Signing is not optional on this path — their receiver refuses
        // unsigned calls — so pairing is where the key gets made if there
        // isn't one. Handed over exactly once, here, like every other
        // credential in this response.
        if ((string) ($connection->signing_secret ?? '') === '') {
            $connection->forceFill(['signing_secret' => IntegrationConnection::newSecret()])->save();
        }

        $base = rtrim((string) config('app.url'), '/').'/api/vendor-shop';

        return response()->json([
            'status' => true,
            'data' => [
                // Everything the other system needs to configure itself, named
                // the way its own settings expect.
                'packrs_url' => $base,
                'packrs_token' => $connection->inbound_secret,
                'courier' => $connection->company?->name,
                'vendor_name' => $connection->vendor?->name,
                'connection' => $connection->name,
                'endpoints' => [
                    'verify' => 'get_user_details_by_access_token',
                    'remittances' => 'get_payment_statements',
                    'remittance' => 'get_payment_statement/{reference}',
                    'cod_cashouts' => 'get_cod_cashouts',
                    'exchange_orders' => 'get_exchange_orders',
                    'daily_summary' => 'get_daily_summary',
                    'order_reconciliation' => 'get_order_reconciliation',
                    'push_orders' => 'orders',
                ],
                // Everything needed to accept our webhooks, named the way the
                // shop's own settings expect. `packrs_webhook_secret` is shown
                // here and nowhere else; rotating the connection replaces it.
                'packrs_webhook_secret' => $connection->signing_secret,
                'webhook_mode' => 'hmac',
                'webhook_header' => VendorShopWebhookNotifier::SIGNATURE_HEADER,
                'webhook_ts_header' => VendorShopWebhookNotifier::TIMESTAMP_HEADER,
                'webhook_tolerance' => 300,
                'webhook_events' => VendorShopWebhookNotifier::EVENTS,
                // What we will POST to, once the courier switches webhooks on.
                // Echoed so the shop can show it and say whether it matches the
                // receiver it just registered.
                'webhook_url' => app(VendorShopWebhookNotifier::class)->webhookUrl($connection),
                'webhook_active' => (bool) $connection->webhook_enabled,
            ],
        ]);
    }

    /** Confirm the token and say who it belongs to. */
    public function verify(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        return response()->json([
            'status' => true,
            'data' => [
                'vendor_id' => $vendor->id,
                'vendor_name' => $vendor->name,
                'courier' => $connection->company?->name,
                'phone' => $vendor->phone,
                'email' => $vendor->email,
                // The shop shows this on its "Test connection" screen.
                'connection' => $connection->name,
            ],
        ]);
    }

    /**
     * Settlement statements for a period.
     *
     * Wrapped in `data` — the shop's importer accepts data/statements/payments
     * or a bare list, and `data` is the one it tries first.
     */
    public function paymentStatements(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$from, $to] = $this->window($filters);

        $cashouts = CodCashout::where('company_id', $connection->company_id)
            ->where('status', 'completed')
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))])
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->orderBy('date')
            ->get();

        return response()->json([
            'status' => true,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'data' => $cashouts->map(fn (CodCashout $c) => $this->statement($c, $connection->company_id))->all(),
        ]);
    }

    /** One statement by its reference, with its package lines. */
    public function paymentStatement(Request $request, string $reference): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $cashout = CodCashout::where('company_id', $connection->company_id)
            ->where('status', 'completed')
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))])
            ->where('reference_no', $reference)
            ->first();

        // Same answer whether it doesn't exist or belongs to another vendor, so
        // the endpoint can't be used to probe other shops' references.
        if (! $cashout) {
            return response()->json(['status' => false, 'message' => 'Statement not found.'], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $this->statement($cashout, $connection->company_id),
        ]);
    }

    /**
     * Receive a batch of orders from the vendor's own shop system.
     *
     * ─── REFERENCE DATA, NOT A POSTING ──────────────────────────────────────
     * The shop is the book of record for its own sales and posts them to its
     * own ledger in more detail than we hold. Nothing accepted here reaches a
     * transaction or a journal — the same rule IntegrationModules states for
     * every inbound module, and for the same reason.
     *
     * What it buys us is the pair of things neither side can do alone: the join
     * from a settlement back to the order that earned it, and a comparison of
     * what the shop dispatched against what we delivered and paid over.
     * ────────────────────────────────────────────────────────────────────────
     *
     * The vendor comes from the token, never the payload — a shop must not be
     * able to file orders against another shop.
     *
     * Idempotent on the shop's own order number, so a retried batch updates
     * rather than duplicates. Accepts up to 500 at a time; a shop with more
     * history than that should page it.
     */
    public function receiveOrders(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:500'],
            'orders.*.order_serial_no' => ['required', 'string', 'max:191'],
            'orders.*.order_type' => ['nullable', 'string', 'max:50'],
            'orders.*.source' => ['nullable', 'string', 'max:50'],
            'orders.*.status' => ['nullable', 'string', 'max:50'],
            'orders.*.payment_method' => ['nullable', 'string', 'max:50'],
            'orders.*.payment_status' => ['nullable', 'string', 'max:50'],
            'orders.*.order_date' => ['nullable', 'date'],
            'orders.*.subtotal' => ['nullable', 'numeric'],
            'orders.*.discount' => ['nullable', 'numeric'],
            'orders.*.tax' => ['nullable', 'numeric'],
            'orders.*.shipping_charge' => ['nullable', 'numeric'],
            'orders.*.total' => ['nullable', 'numeric'],
            'orders.*.cod_amount' => ['nullable', 'numeric'],
            'orders.*.customer_name' => ['nullable', 'string', 'max:255'],
            'orders.*.customer_phone' => ['nullable', 'string', 'max:40'],
            'orders.*.package_number' => ['nullable', 'string', 'max:191'],
        ]);

        $received = 0;
        $matched = 0;

        foreach ($validated['orders'] as $row) {
            $order = VendorShopOrder::updateOrCreate(
                [
                    'company_id' => $connection->company_id,
                    'vendor_id' => $vendor->id,
                    'order_serial_no' => $row['order_serial_no'],
                ],
                [
                    'order_type' => $row['order_type'] ?? null,
                    'source' => $row['source'] ?? null,
                    'status' => $row['status'] ?? null,
                    'payment_method' => $row['payment_method'] ?? null,
                    'payment_status' => $row['payment_status'] ?? null,
                    'order_date' => isset($row['order_date'])
                        ? CarbonImmutable::parse($row['order_date'])->toDateString()
                        : null,
                    'subtotal' => $row['subtotal'] ?? 0,
                    'discount' => $row['discount'] ?? 0,
                    'tax' => $row['tax'] ?? 0,
                    'shipping_charge' => $row['shipping_charge'] ?? 0,
                    'total' => $row['total'] ?? 0,
                    'cod_amount' => $row['cod_amount'] ?? 0,
                    'customer_name' => $row['customer_name'] ?? null,
                    'customer_phone' => $row['customer_phone'] ?? null,
                    'package_number' => $row['package_number'] ?? null,
                    'raw' => $row,
                ],
            );

            $received++;

            // Close the join from this side too: if the shop knows the package
            // number but the DMS never carried the order reference, stamp it on
            // the parcel so a statement line can name the order. Shared with
            // VendorShopPuller, so a pulled order links exactly as a pushed one.
            $matched += $order->linkPackage();
        }

        $connection->forceFill(['last_push_at' => now()])->saveQuietly();

        return response()->json([
            'status' => true,
            'received' => $received,
            // Parcels that gained an order reference from this batch.
            'packages_linked' => $matched,
        ], 201);
    }

    /**
     * What the shop told us, compared with what we did about it.
     *
     * The reconciliation a shop cannot run alone: its own orders on one side,
     * our delivery and settlement on the other, and the differences named.
     */
    public function orderReconciliation(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'unmatched_only' => ['nullable', 'boolean'],
        ]);

        [$from, $to] = $this->window($filters);

        $orders = VendorShopOrder::where('company_id', $connection->company_id)
            ->forVendor($vendor->id)
            ->whereDateFrom('order_date', $from->toDateString())
            ->whereDateUpTo('order_date', $to->toDateString())
            ->orderBy('order_date')
            ->get();

        // One query for every parcel these orders could match, rather than one
        // per order — a month of trading is thousands of rows.
        $packages = DmsPackage::withoutGlobalScopes()
            ->where('company_id', $connection->company_id)
            ->where(fn ($q) => $q
                ->whereIn('package_number', $orders->pluck('package_number')->filter()->all() ?: ['-'])
                ->orWhereIn('order_ref', $orders->pluck('order_serial_no')->all() ?: ['-']))
            ->get();

        $byPackage = $packages->keyBy('package_number');
        $byOrderRef = $packages->keyBy('order_ref');

        $rows = $orders->map(function (VendorShopOrder $order) use ($byPackage, $byOrderRef) {
            $package = ($order->package_number ? $byPackage->get($order->package_number) : null)
                ?? $byOrderRef->get($order->order_serial_no);

            $expected = round((float) $order->cod_amount, 2);
            $collected = $package && $package->delivery_date
                ? round((float) $package->cod_amount, 2)
                : 0.0;

            return [
                'order_serial_no' => $order->order_serial_no,
                'order_date' => $order->order_date?->toDateString(),
                'order_type' => $order->order_type,
                'order_total' => round((float) $order->total, 2),
                'cod_expected' => $expected,

                'package_number' => $package?->package_number,
                'package_status' => $package?->status,
                'delivered_date' => $package?->delivery_date?->toDateString(),
                'cod_collected' => $collected,

                // The three states worth acting on, named rather than implied.
                'linked' => $package !== null,
                'delivered' => $package?->delivery_date !== null,
                'difference' => round($collected - $expected, 2),
            ];
        });

        if ($filters['unmatched_only'] ?? false) {
            $rows = $rows->reject(fn (array $r) => $r['linked'] && abs($r['difference']) < 0.01)->values();
        }

        return response()->json([
            'status' => true,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'totals' => [
                'orders' => $rows->count(),
                // An order we hold but cannot find a parcel for: either it never
                // went to this courier, or the reference never travelled.
                'unlinked' => $rows->where('linked', false)->count(),
                'awaiting_delivery' => $rows->where('linked', true)->where('delivered', false)->count(),
                'cod_expected' => round((float) $rows->sum('cod_expected'), 2),
                'cod_collected' => round((float) $rows->sum('cod_collected'), 2),
            ],
            'data' => $rows->all(),
        ]);
    }

    /**
     * Exchange orders raised against this vendor, with the rider who collected
     * them and who signed them off.
     *
     * A shop needs these to explain why a parcel it thought was sold came back
     * and went out again — without them an exchange looks like a delivery that
     * never settled.
     *
     * ─── VERIFIED ONLY, BY DEFAULT ──────────────────────────────────────────
     * An exchange is a rider's claim until somebody checks it. Unverified rows
     * are working state: a rider may have mistyped a code, or the goods may not
     * have come back at all. Sending those to a shop would have it reversing
     * sales that are still perfectly good.
     *
     * Pass `include_unverified=1` to see the pipeline as well — the flag exists
     * because "what is coming" is a fair question, not because unverified rows
     * are safe to book.
     * ────────────────────────────────────────────────────────────────────────
     */
    public function exchangeOrders(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', 'max:50'],
            'include_unverified' => ['nullable', 'boolean'],
            // Narrow to one rider, for a shop chasing a specific handover.
            'rider' => ['nullable', 'string', 'max:255'],
        ]);

        [$from, $to] = $this->window($filters);
        $includeUnverified = (bool) ($filters['include_unverified'] ?? false);

        $orders = ExchangeOrder::where('company_id', $connection->company_id)
            ->where(fn ($q) => $q
                ->where('vendor_id', $vendor->id)
                ->orWhereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))]))
            ->when(! $includeUnverified, fn ($q) => $q->whereNotNull('verified_at'))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['rider'] ?? null, fn ($q, $r) => $q->whereHas(
                'staff',
                fn ($s) => $s->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($r))]),
            ))
            ->whereDateFrom('created_at', $from->toDateString())
            ->whereDateUpTo('created_at', $to->toDateString())
            ->with(['staff:id,name,phone', 'verifier:id,name'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => true,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'verified_only' => ! $includeUnverified,
            'data' => $orders->map(fn ($o) => [
                'code' => $o->code,
                'status' => $o->status,
                'customer_name' => $o->customer_name,
                'customer_phone' => $o->customer_phone,
                'customer_address' => $o->customer_address,
                'notes' => $o->notes,

                // Who physically handled it. This is the rider data the shop
                // matches its own return record against.
                'rider_name' => $o->staff?->name,
                'rider_phone' => $o->staff?->phone,

                // Whether anyone has checked the rider's claim, and who.
                'verified' => $o->verified_at !== null,
                'verified_at' => $o->verified_at?->toIso8601String(),
                'verified_by' => $o->verifier?->name,
                'review_comment' => $o->review_comment,

                'created_at' => $o->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * The vendor's COD cashouts as this system holds them — every settlement
     * and every draft, so a shop can see both what it has been paid and what is
     * queued to be paid.
     *
     * Distinct from `get_payment_statements`, which is the shop's remittance
     * importer and therefore returns only settled money. This one is the
     * fuller picture a human reconciles against.
     */
    public function codCashouts(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', 'max:20'],
        ]);

        [$from, $to] = $this->window($filters);

        $cashouts = CodCashout::where('company_id', $connection->company_id)
            ->whereRaw('LOWER(vendor_name) = ?', [mb_strtolower(trim($vendor->name))])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->orderByDesc('date')
            ->get();

        return response()->json([
            'status' => true,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'totals' => [
                'collected' => round((float) $cashouts->sum(fn ($c) => (float) $c->collection_amount), 2),
                'paid_out' => round((float) $cashouts->where('status', 'completed')
                    ->sum(fn ($c) => (float) $c->total_cod_payment), 2),
                'awaiting_payment' => round((float) $cashouts->where('status', 'pending')
                    ->sum(fn ($c) => (float) $c->collection_amount), 2),
            ],
            'data' => $cashouts->map(fn (CodCashout $c) => $this->statement($c, $connection->company_id))->all(),
        ]);
    }

    /**
     * Day-by-day totals, and whether each day's COD has been settled.
     *
     * This is the reconciliation the shop can't do alone: it knows what it
     * dispatched, we know what was delivered and what we paid over. A day where
     * `cod_total` and `settled_amount` disagree is the whole point of the
     * endpoint — it is where money is still in transit, or missing.
     */
    public function dailySummary(Request $request): JsonResponse
    {
        $context = $this->authenticate($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        [$connection, $vendor] = $context;

        $filters = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$from, $to] = $this->window($filters);
        $name = mb_strtolower(trim($vendor->name));

        // Packages booked on a day, by when they were created — "how much did
        // we hand over", which is a different question from what was delivered.
        $booked = DmsPackage::where('company_id', $connection->company_id)
            ->whereRaw('LOWER(vendor_name) = ?', [$name])
            ->whereDateFrom('created_date', $from->toDateString())
            ->whereDateUpTo('created_date', $to->toDateString())
            ->selectRaw('created_date as d, COUNT(*) as packages, SUM(cod_amount) as cod_value')
            ->groupBy('created_date')
            ->get()
            ->keyBy(fn ($r) => (string) $r->d);

        // Delivered on a day — the COD actually collected, which is what a
        // settlement pays for.
        $delivered = DmsPackage::where('company_id', $connection->company_id)
            ->whereRaw('LOWER(vendor_name) = ?', [$name])
            ->delivered()
            ->whereDateFrom('delivery_date', $from->toDateString())
            ->whereDateUpTo('delivery_date', $to->toDateString())
            ->selectRaw('delivery_date as d, COUNT(*) as packages, SUM(cod_amount) as cod_total, SUM(delivery_charge) as charges')
            ->groupBy('delivery_date')
            ->get()
            ->keyBy(fn ($r) => (string) $r->d);

        $settlements = CodCashout::where('company_id', $connection->company_id)
            ->where('status', 'completed')
            ->whereRaw('LOWER(vendor_name) = ?', [$name])
            ->whereDateFrom('date', $from->toDateString())
            ->whereDateUpTo('date', $to->toDateString())
            ->get()
            ->groupBy(fn (CodCashout $c) => $c->date?->toDateString());

        $days = collect($booked->keys())
            ->merge($delivered->keys())
            ->merge($settlements->keys())
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->unique()
            ->sort()
            ->values();

        $rows = $days->map(function (string $day) use ($booked, $delivered, $settlements) {
            $b = $booked->first(fn ($r, $k) => str_starts_with((string) $k, $day));
            $d = $delivered->first(fn ($r, $k) => str_starts_with((string) $k, $day));
            $s = $settlements[$day] ?? collect();

            $codTotal = round((float) ($d->cod_total ?? 0), 2);
            $settled = round((float) $s->sum(fn (CodCashout $c) => (float) $c->collection_amount), 2);

            return [
                'date' => $day,
                // Handed to the courier that day.
                'packages_added' => (int) ($b->packages ?? 0),
                'packages_added_value' => round((float) ($b->cod_value ?? 0), 2),
                // Delivered and collected that day.
                'cod_packages' => (int) ($d->packages ?? 0),
                'cod_total' => $codTotal,
                'delivery_charges' => round((float) ($d->charges ?? 0), 2),
                // Settled against that day.
                'settled_amount' => $settled,
                'settled_net' => round((float) $s->sum(fn (CodCashout $c) => (float) $c->total_cod_payment), 2),
                'invoice_numbers' => $s->pluck('invoice_no')->filter()->values()->all(),
                // The number worth looking at: COD collected that day which no
                // settlement has covered.
                'unsettled' => round($codTotal - $settled, 2),
                'matched' => $s->isNotEmpty() && abs($codTotal - $settled) < 0.01,
            ];
        });

        return response()->json([
            'status' => true,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'totals' => [
                'packages_added' => (int) $rows->sum('packages_added'),
                'cod_packages' => (int) $rows->sum('cod_packages'),
                'cod_total' => round((float) $rows->sum('cod_total'), 2),
                'settled_amount' => round((float) $rows->sum('settled_amount'), 2),
                'unsettled' => round((float) $rows->sum('unsettled'), 2),
            ],
            'data' => $rows->all(),
        ]);
    }

    /**
     * Date window shared by the list endpoints: a month back unless asked
     * otherwise, so a daily poll stays cheap and an unbounded scan can't happen
     * by accident.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(array $filters): array
    {
        $to = isset($filters['to_date']) ? CarbonImmutable::parse($filters['to_date']) : CarbonImmutable::now();
        $from = isset($filters['from_date'])
            ? CarbonImmutable::parse($filters['from_date'])
            : $to->subDays(31);

        return [$from, $to];
    }

    /**
     * A cashout in the shape the shop's importer reads.
     *
     * Key names match what PackrsAccountingService::importRemittance looks for
     * first, so nothing depends on its alias fallbacks.
     */
    /**
     * Delegated so the `settled` webhook and this endpoint cannot drift: the
     * shop falls back to the webhook body when fetching the statement fails,
     * and two shapes would mean two different postings for the same money.
     */
    private function statement(CodCashout $cashout, string $companyId): array
    {
        return app(VendorShopStatement::class)->for($cashout, $companyId);
    }

    /**
     * Resolve the Bearer token to a connection and the vendor it speaks for.
     *
     * @return array{0: IntegrationConnection, 1: Vendor}|JsonResponse
     */
    private function authenticate(Request $request): array|JsonResponse
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json(['status' => false, 'message' => 'Missing access token.'], 401);
        }

        $connection = IntegrationConnection::where('inbound_secret_hash', hash('sha256', $token))
            ->where('is_active', true)
            ->with('company')
            ->first();

        // The hashed column is the index lookup; this is the constant-time
        // confirm against the decrypted value.
        if ($connection && ! hash_equals((string) $connection->inbound_secret, $token)) {
            $connection = null;
        }

        // One answer for an unknown token and a switched-off connection, so the
        // endpoint can't be used to enumerate live ones.
        if (! $connection) {
            return response()->json(['status' => false, 'message' => 'Invalid access token.'], 401);
        }

        $vendor = $connection->vendor_id
            ? Vendor::find($connection->vendor_id)
            : null;

        // A company-wide connection has no business here: every response is one
        // vendor's money, and there is no safe default for "which".
        if (! $vendor) {
            return response()->json([
                'status' => false,
                'message' => 'This token is not scoped to a vendor.',
            ], 403);
        }

        // Several of these endpoints match a vendor by name, because CodCashout
        // and DmsPackage hold vendor_name, not an id. If another vendor in the
        // same company shares this name, a name match could hand one vendor's
        // money to the other's token, so refuse rather than guess.
        $sharedName = Vendor::where('company_id', $connection->company_id)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim((string) $vendor->name))])
            ->count();

        if ($sharedName > 1) {
            return response()->json([
                'status' => false,
                'message' => 'This vendor name is shared by more than one vendor, so figures cannot be matched safely. Ask the courier to make the vendor name unique.',
            ], 409);
        }

        $connection->forceFill(['last_pull_at' => now()])->saveQuietly();

        return [$connection, $vendor];
    }
}

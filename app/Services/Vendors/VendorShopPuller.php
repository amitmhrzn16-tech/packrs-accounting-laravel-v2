<?php

namespace App\Services\Vendors;

use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\VendorShopAccount;
use App\Models\VendorShopJournal;
use App\Models\VendorShopOrder;
use App\Models\VendorShopPurchase;
use App\Models\VendorShopStockItem;
use App\Models\VendorShopSupplier;
use App\Support\OutboundUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads a vendor's shop system, instead of waiting for it to speak.
 *
 * ─── WHY PULL WHEN THE SHOP ALREADY PUSHES ──────────────────────────────────
 * The shop pushes its orders to /vendor-shop/orders and we push settlements
 * back. Both directions are the shop's move to make: an install where nobody
 * switched the push on tells us nothing, and neither direction has ever carried
 * purchases, stock or the shop's own ledger at all. So the courier could see
 * what a vendor collected and never what the goods cost — margin was a question
 * this system could not answer.
 *
 * Pulling closes that. The shop's admin API already exists and needs no deploy
 * on their side; what it needs is a staff token, held per connection.
 *
 * ─── REFERENCE DATA, NOT POSTINGS ───────────────────────────────────────────
 * Nothing here reaches a transaction or a journal entry — the rule the order
 * table and IntegrationModules already state. The shop runs its own double-entry
 * ledger over this data; booking it again would give one business two sets of
 * books. That applies most sharply to the journals, which arrive already
 * double-entered and would therefore be the easiest thing to wrongly post.
 *
 * ─── ONE VENDOR, ALWAYS ─────────────────────────────────────────────────────
 * A connection without `vendor_id` is refused, exactly as the inbound API
 * refuses a company-wide token: every row written here is one vendor's
 * business, and a company-wide pull would file one shop's costs under whoever
 * happened to be first.
 */
class VendorShopPuller
{
    public const DATASET_ORDERS = 'orders';

    public const DATASET_PURCHASES = 'purchases';

    public const DATASET_SUPPLIERS = 'suppliers';

    public const DATASET_STOCK = 'stock';

    public const DATASET_JOURNALS = 'journals';

    public const DATASET_TRIAL_BALANCE = 'trial_balance';

    public const DATASETS = [
        self::DATASET_ORDERS,
        self::DATASET_PURCHASES,
        self::DATASET_SUPPLIERS,
        self::DATASET_STOCK,
        self::DATASET_JOURNALS,
        self::DATASET_TRIAL_BALANCE,
    ];

    /**
     * Where each dataset lives on the shop, relative to the connection's
     * target_url.
     *
     * Paths read off the shop's own routes file rather than a published spec —
     * the same caveat its Packrs client states about ours. They are here, in one
     * table, so a shop that moves one is a single edit.
     */
    private const PATHS = [
        self::DATASET_ORDERS => 'admin/online-order',
        self::DATASET_PURCHASES => 'admin/purchase',
        self::DATASET_SUPPLIERS => 'admin/setting/supplier',
        self::DATASET_STOCK => 'admin/stock',
        self::DATASET_JOURNALS => 'admin/accounting/journals',
        self::DATASET_TRIAL_BALANCE => 'admin/accounting/trial-balance',
    ];

    /**
     * Datasets that mean "what happened between these dates".
     *
     * The rest are current state — a supplier list, stock on hand, a trial
     * balance — where a date window would silently drop most of the answer.
     */
    private const WINDOWED = [
        self::DATASET_ORDERS,
        self::DATASET_PURCHASES,
        self::DATASET_JOURNALS,
    ];

    public const TIMEOUT_SECONDS = 20;

    /** How far back a routine pull looks when nobody says otherwise. */
    public const DEFAULT_DAYS = 30;

    public const PER_PAGE = 100;

    /**
     * Pages we will walk before giving up on one dataset.
     *
     * A shop that ignores our page parameter would otherwise return page one
     * forever, and the loop would only end when the scheduler killed it.
     */
    private const MAX_PAGES = 50;

    /**
     * Fetch every enabled dataset and write what comes back.
     *
     * @return array{pulled: int, failed: int, datasets: array<string, int>, message: string|null}
     */
    public function pull(IntegrationConnection $connection, ?int $days = null, ?array $only = null): array
    {
        $result = ['pulled' => 0, 'failed' => 0, 'datasets' => [], 'message' => null];

        if ($reason = $this->refusal($connection)) {
            $this->log($connection, null, IntegrationEvent::STATUS_SKIPPED, null, $reason);
            $result['message'] = $reason;

            return $result;
        }

        [$from, $to] = $this->window($days);

        foreach ($this->datasetsFor($connection, $only) as $dataset) {
            try {
                $written = $this->pullDataset($connection, $dataset, $from, $to);
                $result['pulled'] += $written;
                $result['datasets'][$dataset] = $written;
            } catch (ConnectionException $e) {
                // The shop being down must not stop the datasets after it —
                // a slow install would otherwise mean stock never syncs because
                // orders timed out first.
                $result['failed']++;
                $this->log($connection, $dataset, IntegrationEvent::STATUS_FAILED, null, $e->getMessage());
            } catch (ShopPullFailed $e) {
                $result['failed']++;
                $this->log($connection, $dataset, IntegrationEvent::STATUS_FAILED, $e->status, $e->getMessage());
            }
        }

        $connection->forceFill(['last_shop_pull_at' => now()])->saveQuietly();

        return $result;
    }

    /**
     * Why this connection cannot be pulled, or null when it can.
     *
     * Returned as a sentence rather than a boolean because it ends up in the
     * event log, where "skipped" with no reason is the thing that makes a quiet
     * integration impossible to debug.
     */
    public function refusal(IntegrationConnection $connection): ?string
    {
        if (! $connection->is_active) {
            return 'Connection is inactive.';
        }

        if (! $connection->shop_pull_enabled) {
            return 'Shop pull is switched off for this connection.';
        }

        if ($connection->vendor_id === null) {
            return 'This connection is not scoped to a vendor, and shop data belongs to exactly one.';
        }

        if (trim((string) $connection->target_url) === '') {
            return 'No shop URL configured on this connection.';
        }

        if ((string) ($connection->shop_token ?? '') === '') {
            return 'No shop API token stored on this connection.';
        }

        return null;
    }

    /** @return string[] */
    public function datasetsFor(IntegrationConnection $connection, ?array $only = null): array
    {
        // Null means all of them: a connection that has not narrowed the list
        // wants the shop, not a subset somebody forgot to tick.
        $chosen = $connection->shop_pull_datasets ?: self::DATASETS;

        if ($only) {
            $chosen = array_intersect($chosen, $only);
        }

        return array_values(array_filter(
            $chosen,
            fn ($dataset) => is_string($dataset) && in_array($dataset, self::DATASETS, true)
        ));
    }

    /** One dataset, walked to its last page. */
    private function pullDataset(IntegrationConnection $connection, string $dataset, string $from, string $to): int
    {
        // The trial balance is a single document, not a list — one account per
        // code, computed over all time. Paging it would be meaningless.
        if ($dataset === self::DATASET_TRIAL_BALANCE) {
            $written = $this->applyTrialBalance($connection, $this->body($connection, $dataset, []));
            $this->log($connection, $dataset, IntegrationEvent::STATUS_OK, 200, "Applied {$written} account(s).");

            return $written;
        }

        $query = ['paginate' => 1, 'per_page' => self::PER_PAGE];

        if (in_array($dataset, self::WINDOWED, true)) {
            $query['from_date'] = $from;
            $query['to_date'] = $to;
        }

        $written = 0;
        $page = 1;

        do {
            $body = $this->body($connection, $dataset, $query + ['page' => $page]);
            $rows = $this->rows($body);

            foreach ($rows as $row) {
                if (is_array($row)) {
                    $written += $this->apply($connection, $dataset, $row);
                }
            }

            $lastPage = $this->lastPage($body);
            $page++;
        } while ($rows !== [] && $page <= $lastPage && $page <= self::MAX_PAGES);

        $this->log($connection, $dataset, IntegrationEvent::STATUS_OK, 200, "Applied {$written} record(s).");

        return $written;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ShopPullFailed
     */
    private function body(IntegrationConnection $connection, string $dataset, array $query): array
    {
        $url = $this->url($connection, $dataset);

        if ($reason = OutboundUrl::reasonItIsUnsafe($url)) {
            throw new ShopPullFailed('Source URL refused: '.$reason, 0);
        }

        $response = Http::timeout(self::TIMEOUT_SECONDS)
            ->withToken((string) $connection->shop_token)
            ->acceptJson()
            ->get($url, $query);

        if (! $response->successful()) {
            throw new ShopPullFailed($response->body() ?: 'Request failed.', $response->status());
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    public function url(IntegrationConnection $connection, string $dataset): string
    {
        return rtrim((string) $connection->target_url, '/').'/'.self::PATHS[$dataset];
    }

    /**
     * The list of rows, wherever this shop happened to put it.
     *
     * Three shapes come back from the same app: a resource collection wraps in
     * `data`, a controller that hands a paginator to response() nests it as
     * `data.data`, and an unpaginated call returns a bare list. Guessing wrong
     * looks like a successful pull that wrote nothing.
     *
     * @param  array<string, mixed>  $body
     * @return array<int, mixed>
     */
    private function rows(array $body): array
    {
        foreach ([$body['data']['data'] ?? null, $body['data'] ?? null, $body] as $candidate) {
            if (is_array($candidate) && array_is_list($candidate)) {
                return $candidate;
            }
        }

        return [];
    }

    /** @param array<string, mixed> $body */
    private function lastPage(array $body): int
    {
        $last = $body['meta']['last_page']
            ?? $body['data']['last_page']
            ?? $body['last_page']
            ?? 1;

        return max(1, (int) $last);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return int rows written (0 when the row carried no usable key)
     */
    private function apply(IntegrationConnection $connection, string $dataset, array $row): int
    {
        return match ($dataset) {
            self::DATASET_ORDERS => $this->applyOrder($connection, $row),
            self::DATASET_PURCHASES => $this->applyPurchase($connection, $row),
            self::DATASET_SUPPLIERS => $this->applySupplier($connection, $row),
            self::DATASET_STOCK => $this->applyStockItem($connection, $row),
            self::DATASET_JOURNALS => $this->applyJournal($connection, $row),
            default => 0,
        };
    }

    /**
     * An order, in the same table the shop's own push writes to.
     *
     * Deliberately the same rows rather than a parallel "pulled orders" table:
     * an order is the same fact however it reached us, and two tables would mean
     * the reconciliation endpoint had to pick one and be wrong on installs using
     * the other.
     *
     * @param  array<string, mixed>  $row
     */
    private function applyOrder(IntegrationConnection $connection, array $row): int
    {
        $serial = $this->text($row['order_serial_no'] ?? null);

        if ($serial === null) {
            return 0;
        }

        $order = VendorShopOrder::updateOrCreate(
            [
                'company_id' => $connection->company_id,
                'vendor_id' => $connection->vendor_id,
                'order_serial_no' => $serial,
            ],
            [
                'order_type' => $this->text($row['order_type'] ?? null, 50),
                'source' => $this->text($row['source'] ?? null, 50),
                'status' => $this->text($row['status_name'] ?? $row['status'] ?? null, 50),
                // The shop names its payment methods; the code behind them is
                // an id in its own tables and means nothing here.
                'payment_method' => $this->text($row['payment_method_name'] ?? $row['payment_method'] ?? null, 50),
                'payment_status' => $this->text($row['payment_status'] ?? null, 50),
                'order_date' => $this->date($row['order_date'] ?? $row['order_datetime'] ?? null),
                'subtotal' => $this->money($row['subtotal_currency_price'] ?? $row['subtotal'] ?? null),
                'discount' => $this->money($row['discount_currency_price'] ?? $row['discount'] ?? null),
                'tax' => $this->money($row['tax_currency_price'] ?? $row['tax'] ?? null),
                'shipping_charge' => $this->money($row['shipping_charge_currency_price'] ?? $row['shipping_charge'] ?? null),
                'total' => $this->money($row['total_amount_price'] ?? $row['total_currency_price'] ?? $row['total'] ?? null),
                // What is still to collect. The shop has no COD column — an
                // unpaid balance IS the collect-on-delivery amount, which is the
                // figure its own labels print.
                'cod_amount' => $this->money($row['cod_amount'] ?? $row['cod_currency_amount'] ?? null),
                'customer_name' => $this->text($row['user']['name'] ?? $row['customer_name'] ?? null, 255),
                'customer_phone' => $this->text($row['user']['phone'] ?? $row['customer_phone'] ?? null, 40),
                'package_number' => $this->text(
                    $row['dms_package']['number'] ?? $row['dms_package_number'] ?? $row['package_number'] ?? null,
                    191
                ),
                'raw' => $row,
            ],
        );

        // Close the join from this side too, exactly as the inbound push does.
        $order->linkPackage();

        return 1;
    }

    /** @param array<string, mixed> $row */
    private function applyPurchase(IntegrationConnection $connection, array $row): int
    {
        $externalId = $this->text($row['id'] ?? $row['reference_no'] ?? null);

        if ($externalId === null) {
            return 0;
        }

        VendorShopPurchase::updateOrCreate(
            [
                'company_id' => $connection->company_id,
                'vendor_id' => $connection->vendor_id,
                'external_id' => $externalId,
            ],
            [
                'reference_no' => $this->text($row['reference_no'] ?? null, 191),
                'supplier_external_id' => $this->text($row['supplier_id'] ?? $row['supplier']['id'] ?? null, 191),
                'supplier_name' => $this->text($row['supplier']['name'] ?? $row['supplier_name'] ?? null, 255),
                'date' => $this->date($row['date'] ?? $row['converted_date'] ?? null),
                'status' => $this->text($row['status'] ?? null, 50),
                'payment_status' => $this->text($row['payment_status'] ?? null, 50),
                'total' => $this->money($row['total'] ?? $row['total_flat_price'] ?? $row['total_currency_price'] ?? null),
                'total_quantity' => (int) ($row['total_quantity'] ?? 0),
                'note' => $this->text($row['note'] ?? null, 65535),
                'product_names' => is_array($row['product_names'] ?? null) ? array_values($row['product_names']) : null,
                'raw' => $row,
            ],
        );

        return 1;
    }

    /** @param array<string, mixed> $row */
    private function applySupplier(IntegrationConnection $connection, array $row): int
    {
        $externalId = $this->text($row['id'] ?? null);

        if ($externalId === null) {
            return 0;
        }

        VendorShopSupplier::updateOrCreate(
            [
                'company_id' => $connection->company_id,
                'vendor_id' => $connection->vendor_id,
                'external_id' => $externalId,
            ],
            [
                'name' => $this->text($row['name'] ?? null, 255),
                // The shop calls the trading entity `company`; ours is the
                // accounting company, so the column is renamed to keep the two
                // from reading as the same thing.
                'company_name' => $this->text($row['company'] ?? null, 255),
                'email' => $this->text($row['email'] ?? null, 255),
                'phone' => $this->text($row['phone'] ?? null, 40),
                'address' => $this->text($row['address'] ?? null, 255),
                'city' => $this->text($row['city'] ?? null, 255),
                'state' => $this->text($row['state'] ?? null, 255),
                'country' => $this->text($row['country'] ?? null, 255),
                'raw' => $row,
            ],
        );

        return 1;
    }

    /** @param array<string, mixed> $row */
    private function applyStockItem(IntegrationConnection $connection, array $row): int
    {
        $productId = $this->text($row['product_id'] ?? null);
        $variation = $this->text($row['variation_names'] ?? null, 191);
        $sku = $this->text($row['sku'] ?? null, 191);

        // One product has a stock row per variation, so the product id alone
        // would have each variation overwrite the last and report the stock of
        // whichever came back last as the stock of the product.
        $externalId = $this->text(implode('|', array_filter([$productId ?? $sku, $variation])), 191);

        if ($externalId === null) {
            return 0;
        }

        VendorShopStockItem::updateOrCreate(
            [
                'company_id' => $connection->company_id,
                'vendor_id' => $connection->vendor_id,
                'external_id' => $externalId,
            ],
            [
                'product_name' => $this->text($row['product_name'] ?? null, 255),
                'sku' => $sku,
                'variation_names' => $variation,
                'status' => $this->text($row['status'] ?? null, 50),
                'quantity' => $this->money($row['stock'] ?? $row['quantity'] ?? null),
                'unit_cost' => $this->nullableMoney($row['unit_cost'] ?? null),
                'unit_price' => $this->nullableMoney($row['unit_price'] ?? null),
                // The `_raw` variants are plain numbers; the others are
                // formatted for a screen. Prefer the numbers, fall back to
                // parsing, because an install predating the raw fields still
                // has the formatted ones.
                'value_cost' => $this->money($row['value_cost_raw'] ?? $row['value_cost'] ?? null),
                'value_retail' => $this->money($row['value_retail_raw'] ?? $row['value_retail'] ?? null),
                'captured_at' => now(),
                'raw' => $row,
            ],
        );

        return 1;
    }

    /** @param array<string, mixed> $row */
    private function applyJournal(IntegrationConnection $connection, array $row): int
    {
        $externalId = $this->text($row['id'] ?? $row['reference'] ?? null);

        if ($externalId === null) {
            return 0;
        }

        VendorShopJournal::updateOrCreate(
            [
                'company_id' => $connection->company_id,
                'vendor_id' => $connection->vendor_id,
                'external_id' => $externalId,
            ],
            [
                'reference' => $this->text($row['reference'] ?? null, 191),
                'date' => $this->date($row['date'] ?? null),
                'memo' => $this->text($row['memo'] ?? null, 255),
                'amount' => $this->money($row['amount'] ?? null),
                'source' => $this->text($row['source'] ?? null, 191),
                // Their answer, carried as sent. Recomputing it here would
                // quietly disagree with the ledger it came from.
                'balanced' => (bool) ($row['balanced'] ?? true),
                'lines' => is_array($row['lines'] ?? null) ? array_values($row['lines']) : null,
                'raw' => $row,
            ],
        );

        return 1;
    }

    /**
     * The trial balance, one row per account code.
     *
     * Replaces the whole snapshot rather than merging: an account that has
     * disappeared from the shop's chart has no balance any more, and leaving
     * the old row would report a figure their own trial balance no longer
     * shows.
     *
     * @param  array<string, mixed>  $body
     */
    private function applyTrialBalance(IntegrationConnection $connection, array $body): int
    {
        $accounts = $body['data']['accounts'] ?? $body['accounts'] ?? [];

        if (! is_array($accounts) || ! array_is_list($accounts)) {
            return 0;
        }

        $capturedAt = now();
        $seen = [];
        $written = 0;

        foreach ($accounts as $account) {
            if (! is_array($account)) {
                continue;
            }

            $code = $this->text($account['code'] ?? null, 191);

            if ($code === null) {
                continue;
            }

            VendorShopAccount::updateOrCreate(
                [
                    'company_id' => $connection->company_id,
                    'vendor_id' => $connection->vendor_id,
                    'code' => $code,
                ],
                [
                    'name' => $this->text($account['name'] ?? null, 255),
                    'type' => $this->text($account['type'] ?? null, 50),
                    'debit' => $this->money($account['debit'] ?? null),
                    'credit' => $this->money($account['credit'] ?? null),
                    'balance' => $this->money($account['balance'] ?? null),
                    'captured_at' => $capturedAt,
                ],
            );

            $seen[] = $code;
            $written++;
        }

        if ($seen !== []) {
            VendorShopAccount::where('company_id', $connection->company_id)
                ->where('vendor_id', $connection->vendor_id)
                ->whereNotIn('code', $seen)
                ->delete();
        }

        return $written;
    }

    /**
     * The date window, ending tomorrow rather than today.
     *
     * The shop stamps its records in its own timezone, and these installs run
     * ahead of UTC — so a sale made this evening in Kathmandu carries tomorrow's
     * date as far as this app's clock is concerned. A window ending "today"
     * dropped exactly those rows: the newest ones, the whole point of a pull,
     * and silently, because the request still returned 200 with an empty list.
     *
     * A day of headroom costs nothing. There is no data after now, so the only
     * thing a later upper bound can match is a record whose clock runs ahead of
     * ours — which is the record we were missing.
     *
     * @return array{0: string, 1: string}
     */
    private function window(?int $days): array
    {
        $days = max(1, $days ?: self::DEFAULT_DAYS);
        $now = CarbonImmutable::now();

        return [$now->subDays($days)->toDateString(), $now->addDay()->toDateString()];
    }

    private function text(mixed $value, ?int $limit = 191): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        return $limit ? mb_substr($text, 0, $limit) : $text;
    }

    /**
     * A number out of whatever the shop sent.
     *
     * Its API formats money for display — "Rs.1200.00" as readily as 1200 — and
     * the currency symbol is configurable per install, so it may be any text on
     * either side. Stripping non-digits would turn the dot in "Rs." into the
     * decimal point and report 0.12 for 1200, so the numeric run is matched
     * instead.
     */
    private function money(mixed $value): float
    {
        return $this->nullableMoney($value) ?? 0.0;
    }

    private function nullableMoney(mixed $value): ?float
    {
        if ($value === null || is_array($value) || is_bool($value)) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return round((float) $value, 2);
        }

        $text = str_replace(',', '', (string) $value);

        if (! preg_match('/-?\d+(?:\.\d+)?/', $text, $match)) {
            return null;
        }

        return round((float) $match[0], 2);
    }

    /**
     * A date out of whatever the shop sent.
     *
     * Its dates are rendered with a per-install format (`DATE_FORMAT`, "d-m-Y"
     * out of the box), so what arrives is a display string rather than an ISO
     * date. Dashed and ISO forms are unambiguous; a slashed one is not — PHP
     * reads it as m/d/Y, which is the American reading of a format most of
     * these installs write the other way round. So d/m/Y is tried first and
     * only a date that cannot be one is left to PHP.
     */
    private function date(mixed $value): ?string
    {
        $text = $this->text($value, null);

        if ($text === null) {
            return null;
        }

        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $text, $m) && (int) $m[1] <= 31 && (int) $m[2] <= 12) {
            return CarbonImmutable::createFromFormat('!d/m/Y', "{$m[1]}/{$m[2]}/{$m[3]}")->toDateString();
        }

        try {
            return CarbonImmutable::parse($text)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function log(
        IntegrationConnection $connection,
        ?string $dataset,
        string $status,
        ?int $httpStatus,
        ?string $message,
    ): void {
        IntegrationEvent::record([
            'connection_id' => $connection->id,
            'company_id' => $connection->company_id,
            'direction' => IntegrationEvent::DIRECTION_PULL,
            // Namespaced so a shop pull is distinguishable in the log from the
            // module sync, which uses bare module keys.
            'module' => $dataset ? "shop.{$dataset}" : 'shop',
            'status' => $status,
            'http_status' => $httpStatus,
            'message' => $message,
        ]);
    }
}

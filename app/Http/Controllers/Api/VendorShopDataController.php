<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VendorShopAccount;
use App\Models\VendorShopJournal;
use App\Models\VendorShopOrder;
use App\Models\VendorShopPurchase;
use App\Models\VendorShopStockItem;
use App\Models\VendorShopSupplier;
use App\Services\Vendors\VendorShopPuller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the vendor shops told us, for the courier's own screens.
 *
 * Read-only by construction — there is no write path here and there is not
 * meant to be. These tables are reference data pulled from somebody else's
 * system (see VendorShopPuller); editing our copy would only make it disagree
 * with the shop, and the next pull would overwrite the edit anyway.
 *
 * Scoped on company_id in every query, and on vendor_id wherever one is asked
 * for: this is one vendor's business, not the courier's.
 */
class VendorShopDataController extends Controller
{
    /**
     * The model and shape behind each dataset key.
     *
     * A table rather than six methods: every dataset answers the same request
     * in the same way, and the differences are which columns are worth
     * searching and which date to order by.
     *
     * @return array<string, array{model: class-string, order: string, search: string[]}>
     */
    private function sources(): array
    {
        return [
            VendorShopPuller::DATASET_ORDERS => [
                'model' => VendorShopOrder::class,
                'order' => 'order_date',
                'search' => ['order_serial_no', 'customer_name', 'package_number'],
            ],
            VendorShopPuller::DATASET_PURCHASES => [
                'model' => VendorShopPurchase::class,
                'order' => 'date',
                'search' => ['reference_no', 'supplier_name'],
            ],
            VendorShopPuller::DATASET_SUPPLIERS => [
                'model' => VendorShopSupplier::class,
                'order' => 'name',
                'search' => ['name', 'company_name', 'phone', 'email'],
            ],
            VendorShopPuller::DATASET_STOCK => [
                'model' => VendorShopStockItem::class,
                'order' => 'product_name',
                'search' => ['product_name', 'sku', 'variation_names'],
            ],
            VendorShopPuller::DATASET_JOURNALS => [
                'model' => VendorShopJournal::class,
                'order' => 'date',
                'search' => ['reference', 'memo', 'source'],
            ],
            VendorShopPuller::DATASET_TRIAL_BALANCE => [
                'model' => VendorShopAccount::class,
                'order' => 'code',
                'search' => ['code', 'name'],
            ],
        ];
    }

    /**
     * One dataset, paginated.
     *
     * `raw` is dropped from the list: it is the whole untouched row from the
     * shop, kept so a wrong mapping can be re-read from stored data, and
     * shipping it on every row would multiply the payload for something no
     * screen displays.
     */
    public function index(Request $request, string $companyId, string $dataset): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $request->validate([
            'vendor_id' => ['nullable', 'uuid', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
            'search' => 'nullable|string|max:191',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $source = $this->sources()[$dataset] ?? null;

        if ($source === null) {
            return response()->json([
                'message' => "Unknown dataset '{$dataset}'.",
                'datasets' => VendorShopPuller::DATASETS,
            ], 404);
        }

        /** @var Builder $query */
        $query = $source['model']::query()
            ->where('company_id', $companyId)
            ->when($request->query('vendor_id'), fn (Builder $q, $id) => $q->where('vendor_id', $id));

        if ($search = trim((string) $request->query('search'))) {
            $query->where(function (Builder $q) use ($source, $search) {
                foreach ($source['search'] as $column) {
                    $q->orWhere($column, 'like', "%{$search}%");
                }
            });
        }

        // Only the dated sets can be windowed. A stock count or a trial balance
        // is what is true now, and a date filter on it would return nothing and
        // read as "no stock".
        if (in_array($source['order'], ['order_date', 'date'], true)) {
            $query->when($request->query('from_date'), fn (Builder $q, $d) => $q->whereDate($source['order'], '>=', $d))
                ->when($request->query('to_date'), fn (Builder $q, $d) => $q->whereDate($source['order'], '<=', $d));

            $query->orderByDesc($source['order']);
        } else {
            $query->orderBy($source['order']);
        }

        $rows = $query->paginate((int) $request->query('per_page', 50));

        $rows->getCollection()->transform(function ($row) {
            $row->makeHidden('raw');

            return $row;
        });

        return response()->json($rows);
    }

    /**
     * Everything at a glance: how much of each dataset we hold, and how old it
     * is.
     *
     * The ages matter as much as the counts. A stock valuation from three weeks
     * ago and one from this morning look identical in a table of numbers, and
     * only one of them is worth acting on.
     */
    public function summary(Request $request, string $companyId): JsonResponse
    {
        $this->authorizeCompany($request, $companyId);

        $request->validate([
            'vendor_id' => ['nullable', 'uuid', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
        ]);

        $vendorId = $request->query('vendor_id');
        $scope = fn (Builder $query) => $query
            ->where('company_id', $companyId)
            ->when($vendorId, fn (Builder $q, $id) => $q->where('vendor_id', $id));

        $orders = $scope(VendorShopOrder::query());
        $purchases = $scope(VendorShopPurchase::query());
        $stock = $scope(VendorShopStockItem::query());
        $journals = $scope(VendorShopJournal::query());
        $accounts = $scope(VendorShopAccount::query());

        return response()->json([
            'data' => [
                'orders' => [
                    'count' => (clone $orders)->count(),
                    'total' => round((float) (clone $orders)->sum('total'), 2),
                    // What the shop still expects the courier to hand over.
                    'cod_total' => round((float) (clone $orders)->sum('cod_amount'), 2),
                    'latest' => (clone $orders)->max('order_date'),
                ],
                'purchases' => [
                    'count' => (clone $purchases)->count(),
                    'total' => round((float) (clone $purchases)->sum('total'), 2),
                    'latest' => (clone $purchases)->max('date'),
                ],
                'suppliers' => [
                    'count' => $scope(VendorShopSupplier::query())->count(),
                ],
                'stock' => [
                    'count' => (clone $stock)->count(),
                    'quantity' => round((float) (clone $stock)->sum('quantity'), 2),
                    // At cost and at retail, because the two answer different
                    // questions: what the shelf is worth, and what it would
                    // bring in.
                    'value_cost' => round((float) (clone $stock)->sum('value_cost'), 2),
                    'value_retail' => round((float) (clone $stock)->sum('value_retail'), 2),
                    'captured_at' => (clone $stock)->max('captured_at'),
                ],
                'journals' => [
                    'count' => (clone $journals)->count(),
                    // Entries their own ledger reports as not balancing. Worth
                    // surfacing on its own: it is a problem in the shop's books
                    // that nobody outside the shop could otherwise see.
                    'unbalanced' => (clone $journals)->where('balanced', false)->count(),
                    'latest' => (clone $journals)->max('date'),
                ],
                'trial_balance' => [
                    'count' => (clone $accounts)->count(),
                    'total_debit' => round((float) (clone $accounts)->sum('debit'), 2),
                    'total_credit' => round((float) (clone $accounts)->sum('credit'), 2),
                    'captured_at' => (clone $accounts)->max('captured_at'),
                ],
            ],
        ]);
    }

    private function authorizeCompany(Request $request, string $companyId): void
    {
        if (! $request->user()?->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }
    }
}

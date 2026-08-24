<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Accounting\PostingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchases\StoreBillRequest;
use App\Models\Bill;
use App\Models\Vendor;
use App\Services\Accounting\ApAgingService;
use App\Services\Accounting\BillPostingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillController extends Controller
{
    public function __construct(
        private readonly BillPostingService $posting,
        private readonly ApAgingService $aging,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ap.bill.view')) {
            abort(403);
        }

        $bills = Bill::query()
            ->with('vendor:id,name', 'currency:id,code,symbol')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('vendor_id'), fn ($q, $v) => $q->where('vendor_id', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->whereDate('bill_date', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->whereDate('bill_date', '<=', $v))
            ->orderByDesc('bill_date')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($bills);
    }

    public function show(Request $request, string $companyId, int $billId): JsonResponse
    {
        if (! $request->user()?->can('ap.bill.view')) {
            abort(403);
        }
        $bill = Bill::query()
            ->with('vendor', 'lines.taxRate', 'lines.expenseAccount:id,code,name_en', 'currency')
            ->findOrFail($billId);

        return response()->json($bill);
    }

    public function store(StoreBillRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = app('currentCompany');
        $vendor = Vendor::query()->findOrFail($data['vendor_id']);

        $bill = $this->posting->createBill(
            company: $company,
            vendor: $vendor,
            billDate: CarbonImmutable::parse($data['bill_date']),
            lines: $data['lines'],
            currencyId: (int) $data['currency_id'],
            exchangeRate: (string) ($data['exchange_rate'] ?? '1'),
            dueDate: isset($data['due_date']) ? CarbonImmutable::parse($data['due_date']) : null,
            vendorBillNo: $data['vendor_bill_no'] ?? null,
            memo: $data['memo'] ?? null,
            post: (bool) ($data['post'] ?? false),
            by: $request->user(),
        );

        return response()->json($bill->load('lines'), 201);
    }

    public function post(Request $request, string $companyId, int $billId): JsonResponse
    {
        if (! $request->user()?->can('ap.bill.create')) {
            abort(403);
        }
        $bill = Bill::query()->findOrFail($billId);
        try {
            $bill = $this->posting->post($bill, $request->user());
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($bill->fresh(['lines']));
    }

    public function void(Request $request, string $companyId, int $billId): JsonResponse
    {
        if (! $request->user()?->can('ap.bill.void')) {
            abort(403);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $bill = Bill::query()->findOrFail($billId);
        try {
            $bill = $this->posting->void($bill, $data['reason'], $request->user());
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($bill->fresh());
    }

    public function aging(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ap.bill.view')) {
            abort(403);
        }
        $data = $request->validate(['as_of' => ['nullable', 'date']]);
        $asOf = isset($data['as_of']) ? CarbonImmutable::parse($data['as_of']) : CarbonImmutable::now();

        return response()->json($this->aging->generate(app('currentCompany'), $asOf));
    }
}

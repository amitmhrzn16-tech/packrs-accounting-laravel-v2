<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Accounting\PostingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreInvoiceRequest;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\Accounting\ArAgingService;
use App\Services\Accounting\InvoicePostingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoicePostingService $posting,
        private readonly ArAgingService $aging,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ar.invoice.view')) {
            abort(403);
        }

        $status = $request->query('status');
        $customerId = $request->query('customer_id');
        $from = $request->query('from');
        $to = $request->query('to');

        $invoices = Invoice::query()
            ->with('customer:id,name,code', 'currency:id,code,symbol')
            ->when($status, fn ($q, $v) => $q->where('status', $v))
            ->when($customerId, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($from, fn ($q, $v) => $q->whereDate('issue_date', '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate('issue_date', '<=', $v))
            ->orderByDesc('issue_date')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($invoices);
    }

    public function show(Request $request, string $companyId, int $invoiceId): JsonResponse
    {
        if (! $request->user()?->can('ar.invoice.view')) {
            abort(403);
        }
        $invoice = Invoice::query()
            ->with('customer', 'lines.taxRate', 'lines.revenueAccount:id,code,name_en', 'currency')
            ->findOrFail($invoiceId);

        return response()->json($invoice);
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = app('currentCompany');
        $customer = Customer::query()->findOrFail($data['customer_id']);

        $invoice = $this->posting->createInvoice(
            company: $company,
            customer: $customer,
            issueDate: CarbonImmutable::parse($data['issue_date']),
            lines: $data['lines'],
            currencyId: (int) $data['currency_id'],
            exchangeRate: (string) ($data['exchange_rate'] ?? '1'),
            dueDate: isset($data['due_date']) ? CarbonImmutable::parse($data['due_date']) : null,
            invoiceType: $data['invoice_type'] ?? null,
            memo: $data['memo'] ?? null,
            terms: $data['terms'] ?? null,
            post: (bool) ($data['post'] ?? false),
            by: $request->user(),
        );

        return response()->json($invoice->load('lines'), 201);
    }

    public function post(Request $request, string $companyId, int $invoiceId): JsonResponse
    {
        if (! $request->user()?->can('ar.invoice.create')) {
            abort(403);
        }
        $invoice = Invoice::query()->findOrFail($invoiceId);
        try {
            $invoice = $this->posting->post($invoice, $request->user());
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($invoice->fresh(['lines']));
    }

    public function void(Request $request, string $companyId, int $invoiceId): JsonResponse
    {
        if (! $request->user()?->can('ar.invoice.void')) {
            abort(403);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $invoice = Invoice::query()->findOrFail($invoiceId);
        try {
            $invoice = $this->posting->void($invoice, $data['reason'], $request->user());
        } catch (PostingException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($invoice->fresh());
    }

    public function aging(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ar.invoice.view')) {
            abort(403);
        }
        $data = $request->validate(['as_of' => ['nullable', 'date']]);
        $asOf = isset($data['as_of']) ? CarbonImmutable::parse($data['as_of']) : CarbonImmutable::now();

        return response()->json($this->aging->generate(app('currentCompany'), $asOf));
    }
}

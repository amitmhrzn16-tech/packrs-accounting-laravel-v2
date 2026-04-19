<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreCustomerPaymentRequest;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\Accounting\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerPaymentController extends Controller
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ar.payment.view')) {
            abort(403);
        }

        $payments = Payment::query()
            ->where('party_type', 'customer')
            ->with('allocations')
            ->orderByDesc('payment_date')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($payments);
    }

    public function store(StoreCustomerPaymentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = app('currentCompany');
        $customer = Customer::query()->findOrFail($data['customer_id']);

        try {
            $payment = $this->allocations->recordCustomerPayment(
                company: $company,
                customer: $customer,
                paymentDate: CarbonImmutable::parse($data['payment_date']),
                method: $data['method'],
                amount: (string) $data['amount'],
                currencyId: (int) $data['currency_id'],
                exchangeRate: (string) ($data['exchange_rate'] ?? '1'),
                allocations: $data['allocations'] ?? [],
                bankAccountId: isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
                referenceNo: $data['reference_no'] ?? null,
                memo: $data['memo'] ?? null,
                by: $request->user(),
            );
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($payment->load('allocations'), 201);
    }
}

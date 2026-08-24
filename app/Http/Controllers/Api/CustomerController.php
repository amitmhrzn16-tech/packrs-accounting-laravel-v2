<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreCustomerRequest;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->can('ar.customer.view')) {
            abort(403);
        }

        $customers = Customer::query()
            ->with('currency:id,code,symbol')
            ->when($request->query('q'), fn ($q, $term) => $q->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%"))
            ->orderBy('name')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json($customers);
    }

    public function show(Request $request, string $companyId, int $customerId): JsonResponse
    {
        if (! $request->user()?->can('ar.customer.view')) {
            abort(403);
        }

        $customer = Customer::query()->with('currency:id,code,symbol')->findOrFail($customerId);

        return response()->json($customer);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $data = $request->validated();
        $customer = Customer::create($data + ['is_active' => $data['is_active'] ?? true]);

        return response()->json($customer, 201);
    }

    public function update(StoreCustomerRequest $request, string $companyId, int $customerId): JsonResponse
    {
        if (! $request->user()?->can('ar.customer.edit')) {
            abort(403);
        }
        $customer = Customer::query()->findOrFail($customerId);
        $customer->fill($request->validated())->save();

        return response()->json($customer);
    }

    public function destroy(Request $request, string $companyId, int $customerId): JsonResponse
    {
        if (! $request->user()?->can('ar.customer.delete')) {
            abort(403);
        }
        $customer = Customer::query()->findOrFail($customerId);
        if ($customer->invoices()->exists()) {
            return response()->json(['error' => 'Customer has invoices; deactivate instead.'], 422);
        }
        $customer->delete();

        return response()->json(['deleted' => true]);
    }
}

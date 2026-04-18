<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use Illuminate\Http\Request;

class VendorController extends Controller
{
    /**
     * List vendors with filters.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'vendor_type' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = Vendor::where('company_id', $companyId)
            ->with('createdByUser');

        if (!empty($validated['vendor_type'])) {
            $query->where('vendor_type', $validated['vendor_type']);
        }

        if (isset($validated['is_active'])) {
            $query->where('is_active', $validated['is_active']);
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $vendors = $query->orderBy('name', 'asc')
            ->paginate($perPage);

        return response()->json($vendors);
    }

    /**
     * Create a new vendor.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'pan_vat' => 'nullable|string|max:100',
            'vendor_type' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
            'is_active' => 'required|boolean',
        ]);

        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        $vendor = Vendor::create($validated);
        $vendor->load('createdByUser');

        return response()->json($vendor, 201);
    }

    /**
     * Get a specific vendor.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->with('createdByUser')
            ->findOrFail($id);

        return response()->json($vendor);
    }

    /**
     * Update a vendor.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'contact_person' => 'sometimes|nullable|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'email' => 'sometimes|nullable|email|max:255',
            'address' => 'sometimes|nullable|string|max:500',
            'pan_vat' => 'sometimes|nullable|string|max:100',
            'vendor_type' => 'sometimes|nullable|string|max:100',
            'notes' => 'sometimes|nullable|string|max:1000',
            'is_active' => 'sometimes|required|boolean',
        ]);

        $vendor->update($validated);
        $vendor->load('createdByUser');

        return response()->json($vendor);
    }

    /**
     * Delete a vendor.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)
            ->findOrFail($id);

        $vendor->delete();

        return response()->json(['message' => 'Vendor deleted successfully']);
    }
}

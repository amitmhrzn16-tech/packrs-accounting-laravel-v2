<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use Illuminate\Http\Request;

class StaffController extends Controller
{
    /**
     * List staff with optional filters for active status and search.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'is_active' => 'nullable|boolean',
            'include_inactive' => 'nullable|boolean',
            'search' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $query = Staff::where('company_id', $companyId);

        if (isset($validated['is_active'])) {
            $query->where('is_active', $validated['is_active']);
        } elseif (empty($validated['include_inactive'])) {
            $query->where('is_active', true);
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $staff = $query->orderBy('name')
            ->paginate($perPage);

        return response()->json($staff);
    }

    /**
     * Create a new staff entry.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'position' => 'nullable|string|max:255',
            'designation' => 'nullable|string|max:255',
            'salary' => 'nullable|numeric|min:0',
            'join_date' => 'nullable|date_format:Y-m-d',
            'emergency_contact' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'bank_account' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:2000',
        ]);

        $validated['company_id'] = $companyId;
        $validated['is_active'] = true;
        $validated['created_by'] = $request->user()->id;

        $staff = Staff::create($validated);

        return response()->json($staff, 201);
    }

    /**
     * Get a specific staff member's details.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)
            ->with('salaryPayments', 'advances', 'dailyCash')
            ->findOrFail($id);

        return response()->json($staff);
    }

    /**
     * Update staff details.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'email' => 'sometimes|nullable|email|max:255',
            'position' => 'sometimes|nullable|string|max:255',
            'designation' => 'sometimes|nullable|string|max:255',
            'salary' => 'sometimes|nullable|numeric|min:0',
            'join_date' => 'sometimes|nullable|date_format:Y-m-d',
            'is_active' => 'sometimes|boolean',
            'emergency_contact' => 'sometimes|nullable|string|max:255',
            'bank_name' => 'sometimes|nullable|string|max:255',
            'bank_account' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:1000',
            'notes' => 'sometimes|nullable|string|max:2000',
        ]);

        $staff->update($validated);

        return response()->json($staff);
    }

    /**
     * Soft-delete a staff member (set is_active to false).
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)
            ->findOrFail($id);

        $staff->update(['is_active' => false]);

        return response()->json(['message' => 'Staff member deactivated successfully']);
    }
}

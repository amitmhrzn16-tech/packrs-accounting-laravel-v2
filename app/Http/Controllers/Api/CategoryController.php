<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    /**
     * List categories by type (income/expense), including children.
     */
    public function index(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'type' => 'nullable|in:income,expense',
        ]);

        $query = Category::where('company_id', $companyId)
            ->with(['children' => fn ($q) => $q->withCount('transactions')])
            ->withCount('transactions')
            ->whereNull('parent_id');

        if (!empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        $categories = $query->orderBy('name')->get();

        return response()->json($categories);
    }

    /**
     * Create a new category with optional parent_id.
     */
    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|in:income,expense',
            'parent_id' => 'nullable|string|exists:categories,id',
        ]);

        // Verify parent_id belongs to the same company if provided
        if (!empty($validated['parent_id'])) {
            $parentExists = Category::where('id', $validated['parent_id'])
                ->where('company_id', $companyId)
                ->exists();

            if (!$parentExists) {
                return response()->json([
                    'message' => 'Parent category not found in this company',
                ], 422);
            }
        }

        $validated['company_id'] = $companyId;

        $category = Category::create($validated);
        $category->load('children', 'parent');

        return response()->json($category, 201);
    }

    /**
     * Get a specific category with its children.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $category = Category::where('company_id', $companyId)
            ->with('children', 'parent', 'transactions')
            ->findOrFail($id);

        return response()->json($category);
    }

    /**
     * Update a category.
     */
    public function update(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $category = Category::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'type' => 'sometimes|required|in:income,expense',
            'parent_id' => 'sometimes|nullable|string|exists:categories,id',
        ]);

        // Verify parent_id belongs to the same company if provided
        if (isset($validated['parent_id']) && !empty($validated['parent_id'])) {
            $parentExists = Category::where('id', $validated['parent_id'])
                ->where('company_id', $companyId)
                ->where('id', '!=', $id) // Prevent self-reference
                ->exists();

            if (!$parentExists) {
                return response()->json([
                    'message' => 'Parent category not found in this company',
                ], 422);
            }
        }

        $category->update($validated);
        $category->load('children', 'parent');

        return response()->json($category);
    }

    /**
     * Delete a category.
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $category = Category::where('company_id', $companyId)
            ->findOrFail($id);

        // Block everyone except super_admin from deleting categories that
        // already have transactions linked.
        if ($category->transactions()->exists() && ! $request->user()->isSuperAdmin()) {
            return response()->json([
                'message' => 'This category has transactions linked to it. Only a super admin can delete it.',
            ], 422);
        }

        if ($category->children()->exists()) {
            return response()->json([
                'message' => 'Cannot delete category with child categories',
            ], 422);
        }

        $category->delete();

        return response()->json(['message' => 'Category deleted successfully']);
    }
}

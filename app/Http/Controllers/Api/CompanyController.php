<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyUser;
use Illuminate\Http\Request;

class CompanyController extends Controller
{
    /**
     * List all companies for the authenticated user.
     */
    public function index(Request $request)
    {
        $companies = $request->user()
            ->companies()
            ->with('creator')
            ->paginate(15);

        return response()->json($companies);
    }

    /**
     * Create a new company and add creator as company_admin.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'pan_vat' => 'nullable|string|max:50',
            'fiscal_year_start' => 'nullable|integer|between:1,12',
            'currency' => 'required|string|max:3',
            'opening_balance' => 'nullable|numeric|min:0',
            'logo_url' => 'nullable|url',
            'slack_webhook_url' => 'nullable|url',
        ]);

        $validated['created_by_id'] = $request->user()->id;

        $company = Company::create($validated);

        // Add creator as company_admin
        CompanyUser::create([
            'user_id' => $request->user()->id,
            'company_id' => $company->id,
            'role' => 'company_admin',
        ]);

        $company->load('creator');

        return response()->json($company, 201);
    }

    /**
     * Get company details with income/expense totals.
     */
    public function show(Request $request, $id)
    {
        if (!$request->user()->hasCompanyAccess($id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::with('creator', 'companyUsers.user')
            ->findOrFail($id);

        // Calculate totals
        $income = $company->transactions()
            ->where('type', 'income')
            ->sum('amount');

        $expense = $company->transactions()
            ->where('type', 'expense')
            ->sum('amount');

        $company->makeHidden(['created_at', 'updated_at']);
        $company->income_total = $income;
        $company->expense_total = $expense;
        $company->net_total = $income - $expense;

        return response()->json($company);
    }

    /**
     * Update company settings.
     */
    public function update(Request $request, $id)
    {
        if (!$request->user()->hasCompanyAccess($id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $company = Company::findOrFail($id);

        // Check if user is company_admin or super_admin
        $userRole = $request->user()->companyRole($id);
        if (!in_array($userRole, ['company_admin', 'super_admin']) && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Only admins can update company settings'], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'pan_vat' => 'sometimes|nullable|string|max:50',
            'fiscal_year_start' => 'sometimes|nullable|integer|between:1,12',
            'currency' => 'sometimes|required|string|max:3',
            'opening_balance' => 'sometimes|nullable|numeric|min:0',
            'logo_url' => 'sometimes|nullable|url',
            'slack_webhook_url' => 'sometimes|nullable|url',
            'is_archived' => 'sometimes|boolean',
        ]);

        $company->update($validated);

        $company->load('creator');

        return response()->json($company);
    }
}

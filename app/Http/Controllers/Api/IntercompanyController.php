<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\Company;

class IntercompanyController extends Controller
{
    /**
     * List intercompany transactions for a company
     * Placeholder - list transactions where source='intercompany'
     */
    public function index($companyId)
    {
        $company = Company::findOrFail($companyId);

        $transactions = Transaction::where('company_id', $companyId)
            ->where('source', 'intercompany')
            ->orderBy('created_at', 'desc')
            ->with('company', 'category', 'vendor')
            ->paginate(50);

        return response()->json($transactions);
    }
}

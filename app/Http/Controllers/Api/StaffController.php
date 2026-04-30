<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\SpreadsheetImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

        // Annotate each staff with the most recent salary paid_date + month so
        // the frontend can render a "Last Salary" column.
        $staffIds = collect($staff->items())->pluck('id')->all();
        if (!empty($staffIds)) {
            $latest = \App\Models\SalaryPayment::whereIn('staff_id', $staffIds)
                ->selectRaw('staff_id, MAX(paid_date) as last_paid_date, MAX(month) as last_month')
                ->groupBy('staff_id')
                ->get()
                ->keyBy('staff_id');
            foreach ($staff->items() as $s) {
                $row = $latest->get($s->id);
                $s->last_salary_date = $row?->last_paid_date
                    ? ($row->last_paid_date instanceof \DateTimeInterface ? $row->last_paid_date->format('Y-m-d') : (string) $row->last_paid_date)
                    : null;
                $s->last_salary_month = $row?->last_month;
            }
        }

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
            'can_login' => 'nullable|boolean',
            'password' => 'nullable|string|min:6',
        ]);

        $validated['company_id'] = $companyId;
        $validated['is_active'] = true;
        $validated['created_by'] = $request->user()->id;

        if (!empty($validated['email'])) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        if (empty($validated['password'])) {
            unset($validated['password']);
            $validated['can_login'] = false;
        } else {
            // Setting a password implies the admin wants this person to be
            // able to log in — silently saving a hashed password while
            // can_login stays false makes the rider portal reject the
            // credentials with "Invalid email or password".
            $validated['can_login'] = true;
        }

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
            'can_login' => 'sometimes|boolean',
            'password' => 'sometimes|nullable|string|min:6',
        ]);

        if (array_key_exists('email', $validated) && !empty($validated['email'])) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        if (array_key_exists('password', $validated)) {
            if (empty($validated['password'])) {
                unset($validated['password']);
            } else {
                // Match the create flow: a fresh password set by the admin
                // turns on rider-portal access, otherwise the staff guard
                // refuses the login at the can_login short-circuit.
                $validated['can_login'] = true;
            }
        }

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

    /**
     * Download a CSV template for bulk import.
     */
    public function importTemplate(Request $request, $companyId): StreamedResponse
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }

        $headers = ['name', 'phone', 'email', 'position', 'designation', 'salary', 'join_date', 'emergency_contact', 'bank_name', 'bank_account', 'address', 'notes'];
        $example = ['Jane Rider', '9812345678', 'jane@example.com', 'rider', 'Senior Rider', '25000.00', '2026-01-15', '9876543210', 'Nabil Bank', '0123456789012', 'Lalitpur', 'Assigned route A'];

        return response()->streamDownload(function () use ($headers, $example) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            fputcsv($out, $example);
            fclose($out);
        }, 'staff_import_template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Bulk-import staff from an uploaded xlsx/xls/csv file.
     * Expected headers (case-insensitive): name, phone, email, position, designation,
     * salary, join_date (YYYY-MM-DD), emergency_contact, bank_name, bank_account,
     * address, notes.
     */
    public function import(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120',
        ]);

        try {
            $parsed = SpreadsheetImporter::parse($request->file('file'));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Failed to read spreadsheet: ' . $e->getMessage()], 422);
        }

        if (empty($parsed['rows'])) {
            return response()->json(['message' => 'Spreadsheet is empty or missing a header row.'], 422);
        }

        if (!in_array('name', $parsed['headers'], true)) {
            return response()->json([
                'message' => 'Missing required "name" column. Headers found: ' . implode(', ', $parsed['headers']),
            ], 422);
        }

        $created = 0;
        $skipped = 0;
        $duplicates = 0;
        $errors = [];

        $existingKeys = Staff::where('company_id', $companyId)
            ->get(['name', 'phone'])
            ->map(fn ($s) => strtolower(trim((string) $s->name)) . '|' . strtolower(trim((string) $s->phone)))
            ->flip();
        $seenInThisFile = [];

        foreach ($parsed['rows'] as $idx => $row) {
            $lineNo = $idx + 2;

            $joinDate = $row['join_date'] ?? null;
            if (is_numeric($joinDate)) {
                try {
                    $joinDate = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $joinDate)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $joinDate = null;
                }
            }

            $payload = [
                'name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => $row['email'] ?? null,
                'position' => (string) ($row['position'] ?? 'staff'),
                'designation' => $row['designation'] ?? null,
                'salary' => is_numeric($row['salary'] ?? null) ? (float) $row['salary'] : 0,
                'join_date' => $joinDate ?: null,
                'emergency_contact' => $row['emergency_contact'] ?? null,
                'bank_name' => $row['bank_name'] ?? null,
                'bank_account' => $row['bank_account'] ?? null,
                'address' => $row['address'] ?? null,
                'notes' => $row['notes'] ?? null,
            ];

            $validator = Validator::make($payload, [
                'name' => 'required|string|max:255',
                'phone' => 'nullable|string|max:50',
                'email' => 'nullable|email|max:255',
                'position' => 'nullable|string|max:100',
                'designation' => 'nullable|string|max:100',
                'salary' => 'nullable|numeric|min:0',
                'join_date' => 'nullable|date_format:Y-m-d',
                'emergency_contact' => 'nullable|string|max:50',
                'bank_name' => 'nullable|string|max:100',
                'bank_account' => 'nullable|string|max:100',
                'address' => 'nullable|string|max:500',
                'notes' => 'nullable|string|max:1000',
            ]);

            if ($validator->fails()) {
                $errors[] = "Row {$lineNo}: " . $validator->errors()->first();
                $skipped++;
                continue;
            }

            $key = strtolower(trim($payload['name'])) . '|' . strtolower(trim($payload['phone']));
            if ($existingKeys->has($key) || isset($seenInThisFile[$key])) {
                $duplicates++;
                continue;
            }
            $seenInThisFile[$key] = true;

            Staff::create(array_merge($payload, [
                'company_id' => $companyId,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]));
            $created++;
        }

        return response()->json([
            'message' => "Imported {$created} staff, skipped {$duplicates} duplicates (" . count($errors) . ' errors).',
            'created' => $created,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'errors' => array_slice($errors, 0, 50),
        ]);
    }
}

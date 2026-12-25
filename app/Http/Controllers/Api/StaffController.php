<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderAreaPeriod;
use App\Models\SalaryPayment;
use App\Models\Staff;
use App\Services\SpreadsheetImporter;
use App\Support\CompanyFeature;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StaffController extends Controller
{
    /**
     * A staff/rider is treated as a duplicate when an existing record in the
     * same company shares the same role/position AND matches on either phone
     * or email (whichever the caller supplied as non-empty). Empty phone /
     * email don't collide — we only block real overlaps.
     *
     * Returns the offending row enriched with `matchedOn` ('phone' or 'email')
     * so the controller can surface a precise message, or null when nothing
     * collides. `$ignoreId` lets update() skip the row being edited.
     */
    public static function findDuplicate(string $companyId, ?string $phone, ?string $email, ?string $position, ?string $ignoreId = null)
    {
        $position = $position !== null ? trim((string) $position) : '';
        $phone = $phone !== null ? trim((string) $phone) : '';
        $email = $email !== null ? strtolower(trim((string) $email)) : '';

        if ($phone === '' && $email === '') {
            return null;
        }

        $query = Staff::where('company_id', $companyId);
        if ($position !== '') {
            $query->where('position', $position);
        } else {
            $query->where(function ($q) {
                $q->whereNull('position')->orWhere('position', '');
            });
        }
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($phone !== '') {
            $hit = (clone $query)->where('phone', $phone)->first();
            if ($hit) {
                $hit->matchedOn = 'phone number';

                return $hit;
            }
        }
        if ($email !== '') {
            $hit = (clone $query)->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($hit) {
                $hit->matchedOn = 'email';

                return $hit;
            }
        }

        return null;
    }

    /**
     * List staff with optional filters for active status and search.
     */
    /**
     * The staff picker: names, for every screen that needs to say who.
     *
     * Advances, attendance, daily cash, the transaction forms and the rest all
     * need a list of people to choose from or to label a row with. Asking them
     * to hold the Staff module for that made the module they were granted
     * unusable without one they were not — the request 403'd and the page came
     * up blank. So this answers to any of CompanyFeature::STAFF_PICKER_MODULES,
     * and hands back names rather than staff records: no phone, no bank
     * account, no address, and pay only to callers who hold the salary module,
     * which is already the grant that means "may see what people are paid".
     */
    public function options(Request $request, $companyId)
    {
        $user = $request->user();
        if (! $user || ! $user->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $allowed = collect(CompanyFeature::STAFF_PICKER_MODULES)
            ->contains(fn (string $module) => $user->hasFeatureAccess($companyId, $module, 'view'));

        if (! $allowed) {
            return response()->json([
                'message' => 'You do not have permission to view staff in this company.',
            ], 403);
        }

        $validated = $request->validate([
            'include_inactive' => 'nullable|boolean',
            // The date the caller is asking about. The attendance sheet passes
            // the day it is showing, so somebody who left in August is off
            // September's sheet and still on August's — the days they worked
            // stay markable instead of vanishing with the name.
            'as_of' => 'nullable|date_format:Y-m-d',
        ]);

        $query = Staff::where('company_id', $companyId);
        if (empty($validated['include_inactive'])) {
            $query->where('is_active', true);
        }
        if (! empty($validated['as_of'])) {
            $query->workingOn($validated['as_of']);
        }

        $withPay = $user->hasFeatureAccess($companyId, 'salary', 'view');

        /*
         * Names, not staff records — including the leaving date.
         *
         * This picker is readable by anyone holding Advances, Collections or
         * any of the other modules that need to name a person, specifically
         * without the Staff module. What it serves is pinned by
         * StaffPickerAccessTest, and a leaving date is employment history those
         * users were deliberately not given. `as_of` above is how the leaving
         * date reaches this endpoint's answer: it decides which rows come back,
         * without disclosing why any one of them did not.
         */
        $columns = ['id', 'name', 'position', 'is_active'];
        if ($withPay) {
            $columns[] = 'salary';
            $columns[] = 'join_date';
        }

        return response()->json([
            'data' => $query->orderBy('name')->get($columns),
        ]);
    }

    public function index(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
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

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $perPage = $validated['per_page'] ?? 20;
        $staff = $query->with('areas:delivery_areas.id,delivery_areas.name')->orderBy('name')
            ->paginate($perPage);

        // Annotate each staff with the most recent salary paid_date + month so
        // the frontend can render a "Last Salary" column.
        $staffIds = collect($staff->items())->pluck('id')->all();
        if (! empty($staffIds)) {
            $latest = SalaryPayment::whereIn('staff_id', $staffIds)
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
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'position' => 'nullable|string|max:255',
            // Whether the office rules apply to this person, and the hours they
            // are measured against. Somebody with no times is never late: the
            // company default fills in when it is set, and nothing is enforced
            // when neither is.
            'requires_office_checkin' => ['sometimes', 'boolean'],
            'check_in_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'check_out_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            // Null is the company's days off. Seven would leave no working day.
            'weekly_off_days' => ['sometimes', 'nullable', 'array', 'max:6'],
            'weekly_off_days.*' => ['integer', 'between:1,7', 'distinct'],
            // The areas a rider delivers. The parcel sorter goes by them.
            'area_ids' => ['sometimes', 'array', 'max:20'],
            'area_ids.*' => ['string', 'distinct', Rule::exists('delivery_areas', 'id')->where('company_id', $companyId)],
            // Holds no area: takes over for whoever is away.
            'is_relief_rider' => ['sometimes', 'boolean'],
            'designation' => 'nullable|string|max:255',
            'salary' => 'nullable|numeric|min:0',
            'join_date' => 'nullable|date_format:Y-m-d',
            // Their last working day, when they have one. Not the same as
            // deactivating them: see the left_on migration.
            'left_on' => 'nullable|date_format:Y-m-d|after_or_equal:join_date',
            'emergency_contact' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'bank_account' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'permanent_address' => 'nullable|string|max:1000',
            'citizenship_no' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
            'can_login' => 'nullable|boolean',
            'password' => 'nullable|string|min:6',
        ]);

        $validated['company_id'] = $companyId;
        $validated['is_active'] = true;
        $validated['created_by'] = $request->user()->id;

        if (! empty($validated['email'])) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        if ($duplicate = self::findDuplicate($companyId, $validated['phone'] ?? null, $validated['email'] ?? null, $validated['position'] ?? null)) {
            return response()->json([
                'message' => "A {$duplicate->position} with the same {$duplicate->matchedOn} already exists ({$duplicate->name}).",
            ], 422);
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

        $staff = Staff::create(Arr::except($validated, 'area_ids'));
        $this->setAreas($staff, $validated);

        return response()->json($staff, 201);
    }

    /**
     * Get a specific staff member's details.
     */
    public function show(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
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
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'email' => 'sometimes|nullable|email|max:255',
            'position' => 'sometimes|nullable|string|max:255',
            // Whether the office rules apply to this person, and the hours they
            // are measured against. Somebody with no times is never late: the
            // company default fills in when it is set, and nothing is enforced
            // when neither is.
            'requires_office_checkin' => ['sometimes', 'boolean'],
            'check_in_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'check_out_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            // Null is the company's days off. Seven would leave no working day.
            'weekly_off_days' => ['sometimes', 'nullable', 'array', 'max:6'],
            'weekly_off_days.*' => ['integer', 'between:1,7', 'distinct'],
            // The areas a rider delivers. The parcel sorter goes by them.
            'area_ids' => ['sometimes', 'array', 'max:20'],
            'area_ids.*' => ['string', 'distinct', Rule::exists('delivery_areas', 'id')->where('company_id', $companyId)],
            // Holds no area: takes over for whoever is away.
            'is_relief_rider' => ['sometimes', 'boolean'],
            'designation' => 'sometimes|nullable|string|max:255',
            'salary' => 'sometimes|nullable|numeric|min:0',
            'join_date' => 'sometimes|nullable|date_format:Y-m-d',
            'left_on' => 'sometimes|nullable|date_format:Y-m-d',
            'is_active' => 'sometimes|boolean',
            'emergency_contact' => 'sometimes|nullable|string|max:255',
            'bank_name' => 'sometimes|nullable|string|max:255',
            'bank_account' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:1000',
            'permanent_address' => 'sometimes|nullable|string|max:1000',
            'citizenship_no' => 'sometimes|nullable|string|max:100',
            'notes' => 'sometimes|nullable|string|max:2000',
            'can_login' => 'sometimes|boolean',
            'password' => 'sometimes|nullable|string|min:6',
        ]);

        if (array_key_exists('email', $validated) && ! empty($validated['email'])) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        $effectivePhone = array_key_exists('phone', $validated) ? $validated['phone'] : $staff->phone;
        $effectiveEmail = array_key_exists('email', $validated) ? $validated['email'] : $staff->email;
        $effectivePosition = array_key_exists('position', $validated) ? $validated['position'] : $staff->position;

        if ($duplicate = self::findDuplicate($companyId, $effectivePhone, $effectiveEmail, $effectivePosition, $id)) {
            return response()->json([
                'message' => "A {$duplicate->position} with the same {$duplicate->matchedOn} already exists ({$duplicate->name}).",
            ], 422);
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

        $staff->update(Arr::except($validated, 'area_ids'));
        $this->setAreas($staff, $validated);

        // Deactivating a staff/rider must also cut any live rider-portal
        // session — the login guard blocks new logins on is_active=false, but
        // an already-issued token would otherwise keep working until it expires.
        if (array_key_exists('is_active', $validated) && $validated['is_active'] === false) {
            $staff->tokens()->delete();
        }

        return response()->json($staff);
    }

    /** Keep who held which area when, so past parcels still teach the right one. */
    private function setAreas(Staff $staff, array $data): void
    {
        if (array_key_exists('area_ids', $data)) {
            RiderAreaPeriod::change($staff, $data['area_ids'], $staff->company->now()->toDateString());
        }
        $staff->unsetRelation('company')->load('areas:delivery_areas.id,delivery_areas.name');
    }

    /**
     * Soft-delete a staff member (set is_active to false).
     */
    public function destroy(Request $request, $companyId, $id)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)
            ->findOrFail($id);

        $staff->update(['is_active' => false]);
        // Cut any live rider-portal session for the deactivated member.
        $staff->tokens()->delete();

        return response()->json(['message' => 'Staff member deactivated successfully']);
    }

    /**
     * Download a CSV template for bulk import.
     */
    public function importTemplate(Request $request, $companyId): StreamedResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }

        $headers = ['name', 'phone', 'email', 'position', 'designation', 'salary', 'join_date', 'left_on', 'emergency_contact', 'bank_name', 'bank_account', 'address', 'permanent_address', 'citizenship_no', 'notes'];

        /*
         * One example value per heading, which it had stopped being.
         *
         * `permanent_address` and `citizenship_no` were added to the headings
         * and not to the example, so the row was twelve values under fourteen
         * headings and everything after `address` had shifted: 'Lalitpur' sat
         * under address, 'Assigned route A' under permanent_address, and notes
         * was blank. Anybody filling the template in by following the example
         * was being shown the wrong column for their notes.
         *
         * The two are now pinned to the same length by a test, because this is
         * exactly the kind of drift that nothing notices.
         */
        $example = [
            'Jane Rider', '9812345678', 'jane@example.com', 'rider', 'Senior Rider',
            '25000.00', '2026-01-15',
            // Blank for somebody still here. A date is their last working day,
            // which takes them off the attendance sheet from the day after.
            '',
            '9876543210', 'Nabil Bank', '0123456789012', 'Lalitpur',
            'Bhaktapur', '12-34-56-78901', 'Assigned route A',
        ];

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
     * salary, join_date (YYYY-MM-DD), left_on (YYYY-MM-DD), emergency_contact,
     * bank_name, bank_account, address, permanent_address, citizenship_no, notes.
     *
     * Creates people, with one exception: a row naming somebody already on file
     * and carrying a leaving date records that date on them, and changes
     * nothing else about them. See the duplicate branch below for why.
     */
    public function import(Request $request, $companyId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120',
        ]);

        try {
            $parsed = SpreadsheetImporter::parse($request->file('file'));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Failed to read spreadsheet: '.$e->getMessage()], 422);
        }

        if (empty($parsed['rows'])) {
            return response()->json(['message' => 'Spreadsheet is empty or missing a header row.'], 422);
        }

        if (! in_array('name', $parsed['headers'], true)) {
            return response()->json([
                'message' => 'Missing required "name" column. Headers found: '.implode(', ', $parsed['headers']),
            ], 422);
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $duplicates = 0;
        $errors = [];

        // Build phone+position and email+position lookup keys so the import
        // matches the create/update flow (duplicate = same role + same phone
        // or same email).
        // The id rather than just `true`: a row naming somebody already here and
        // carrying a leaving date is a correction to that person, so the match
        // has to be able to point at them.
        $existingByPhone = [];
        $existingByEmail = [];
        Staff::where('company_id', $companyId)
            ->get(['id', 'name', 'phone', 'email', 'position'])
            ->each(function ($s) use (&$existingByPhone, &$existingByEmail) {
                $position = strtolower(trim((string) $s->position));
                $phone = trim((string) $s->phone);
                $email = strtolower(trim((string) $s->email));
                if ($phone !== '') {
                    $existingByPhone["{$position}|{$phone}"] = $s->id;
                }
                if ($email !== '') {
                    $existingByEmail["{$position}|{$email}"] = $s->id;
                }
            });
        $seenPhonesInFile = [];
        $seenEmailsInFile = [];

        foreach ($parsed['rows'] as $idx => $row) {
            $lineNo = $idx + 2;

            $joinDate = self::spreadsheetDate($row['join_date'] ?? null);
            // The same treatment, because a leaving date typed into Excel
            // arrives as a serial number exactly as a joining date does.
            $leftOn = self::spreadsheetDate($row['left_on'] ?? null);

            $payload = [
                'name' => (string) ($row['name'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => $row['email'] ?? null,
                'position' => (string) ($row['position'] ?? 'staff'),
                'designation' => $row['designation'] ?? null,
                'salary' => is_numeric($row['salary'] ?? null) ? (float) $row['salary'] : 0,
                'join_date' => $joinDate ?: null,
                'left_on' => $leftOn ?: null,
                'emergency_contact' => $row['emergency_contact'] ?? null,
                'bank_name' => $row['bank_name'] ?? null,
                'bank_account' => $row['bank_account'] ?? null,
                'address' => $row['address'] ?? null,
                'permanent_address' => $row['permanent_address'] ?? null,
                'citizenship_no' => $row['citizenship_no'] ?? null,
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
                'left_on' => 'nullable|date_format:Y-m-d',
                'emergency_contact' => 'nullable|string|max:50',
                'bank_name' => 'nullable|string|max:100',
                'bank_account' => 'nullable|string|max:100',
                'address' => 'nullable|string|max:500',
                'permanent_address' => 'nullable|string|max:500',
                'citizenship_no' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:1000',
            ]);

            if ($validator->fails()) {
                $errors[] = "Row {$lineNo}: ".$validator->errors()->first();
                $skipped++;

                continue;
            }

            $position = strtolower(trim((string) $payload['position']));
            $phone = trim((string) $payload['phone']);
            $email = strtolower(trim((string) ($payload['email'] ?? '')));
            $phoneKey = $phone !== '' ? "{$position}|{$phone}" : null;
            $emailKey = $email !== '' ? "{$position}|{$email}" : null;

            $isDup = ($phoneKey !== null && (isset($existingByPhone[$phoneKey]) || isset($seenPhonesInFile[$phoneKey])))
                || ($emailKey !== null && (isset($existingByEmail[$emailKey]) || isset($seenEmailsInFile[$emailKey])));

            if ($isDup) {
                /*
                 | A leaving date for somebody already here is a correction.
                 |
                 | Import creates people, and every row naming an existing one
                 | was counted as a duplicate and dropped. That is right for a
                 | re-upload of the same list — and it made a list of past
                 | leavers do nothing at all: every row matched somebody, so
                 | every row was skipped, and the answer came back "0 imported,
                 | 20 duplicates" with not one date set.
                 |
                 | So a matched row carrying a leaving date writes that date,
                 | and nothing else about the person. Deliberately narrow:
                 |
                 |  - Only `left_on`. An import must not quietly rewrite
                 |    somebody's salary or bank account because a stale
                 |    spreadsheet disagreed with the record.
                 |  - Only a value. A blank cell leaves the stored date alone
                 |    rather than clearing it, because most rows in most files
                 |    are blank there and a wipe is not what a blank means.
                 |  - Only a change. Re-uploading the same file counts as
                 |    duplicates the second time, which is what it is.
                 |
                 | Matched against people who were already here, never against
                 | rows repeated inside the file — those are a duplicate twice
                 | over and are not about anybody in the database.
                 */
                $existingId = null;
                if ($phoneKey !== null && isset($existingByPhone[$phoneKey])) {
                    $existingId = $existingByPhone[$phoneKey];
                } elseif ($emailKey !== null && isset($existingByEmail[$emailKey])) {
                    $existingId = $existingByEmail[$emailKey];
                }

                if ($existingId !== null && filled($payload['left_on'])) {
                    $existing = Staff::where('company_id', $companyId)->find($existingId);

                    if ($existing && $existing->left_on?->toDateString() !== $payload['left_on']) {
                        $existing->update(['left_on' => $payload['left_on']]);
                        $updated++;

                        continue;
                    }
                }

                $duplicates++;

                continue;
            }
            if ($phoneKey !== null) {
                $seenPhonesInFile[$phoneKey] = true;
            }
            if ($emailKey !== null) {
                $seenEmailsInFile[$emailKey] = true;
            }

            Staff::create(array_merge($payload, [
                'company_id' => $companyId,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]));
            $created++;
        }

        // Named, because a file of leavers creates nobody: without this the
        // answer to a successful import was "Imported 0 staff", which reads as
        // having done nothing.
        $message = "Imported {$created} staff"
            .($updated > 0 ? ", set a leaving date on {$updated}" : '')
            .", skipped {$duplicates} duplicates (".count($errors).' errors).';

        return response()->json([
            'message' => $message,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'errors' => array_slice($errors, 0, 50),
        ]);
    }

    /**
     * A date out of a spreadsheet cell, as Y-m-d or not at all.
     *
     * A date typed into Excel arrives as a serial number — 46042, not
     * 2026-01-15 — so a column that is not converted fails `date_format` on
     * every single row of an .xlsx and passes on every row of the same file
     * saved as .csv. Shared by both date columns so the next one cannot be
     * added without it.
     */
    private static function spreadsheetDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return (string) $value;
        }

        try {
            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }
}

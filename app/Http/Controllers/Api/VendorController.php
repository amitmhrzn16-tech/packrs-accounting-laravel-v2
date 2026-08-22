<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Transaction;
use App\Models\Vendor;
use App\Services\SpreadsheetImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
            ->with(['createdByUser', 'activeSchedule', 'dmsAccount', 'portalUser:id,name,email,last_login_at']);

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

        // What has been spent with each supplier, for a company that buys from
        // them. One grouped query rather than one per row — a supplier list is
        // exactly where an N+1 shows up as a page that quietly takes seconds.
        $buysFromVendors = (bool) Company::find($companyId)?->buysFromVendors();

        $spend = $buysFromVendors
            ? Transaction::where('company_id', $companyId)
                ->where('type', 'expense')
                ->whereNotNull('vendor_id')
                ->selectRaw('vendor_id, SUM(amount) as total, COUNT(*) as entries')
                ->groupBy('vendor_id')
                ->get()
                ->keyBy('vendor_id')
            : collect();

        // The login id is not a secret and is worth showing — it is what an
        // operator checks when a sync fails. The password and key never leave
        // the server, so the list only says whether one exists.
        $vendors->getCollection()->transform(function (Vendor $vendor) use ($spend, $buysFromVendors) {
            $vendor->setAttribute('dms_username', $vendor->dmsAccount?->username);
            $vendor->setAttribute('dms_credentials_set', $vendor->hasDmsCredential());
            $vendor->unsetRelation('dmsAccount');

            // Null where the company does not buy from vendors at all, so the
            // client can tell "not applicable" from "nothing spent yet" — a
            // courier would otherwise show a column of zeros that means
            // nothing, and a shop's first supplier would look the same as one
            // it has never paid.
            $row = $spend->get($vendor->id);
            $vendor->setAttribute('expense_total', $buysFromVendors ? (float) ($row->total ?? 0) : null);
            $vendor->setAttribute('expense_entries', $buysFromVendors ? (int) ($row->entries ?? 0) : null);

            return $vendor;
        });

        return response()->json($vendors);
    }

    /**
     * Create a new vendor.
     */
    /**
     * Provision a vendor its own portal: a company with its own chart of
     * accounts, modules, dashboard and DMS connection.
     *
     * Idempotent — a vendor that already has one gets it back rather than a
     * second set of books.
     */
    public function createPortal(Request $request, $companyId, $vendorId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = \App\Models\Vendor::where('company_id', $companyId)->findOrFail($vendorId);

        $validated = $request->validate([
            'template' => ['required', Rule::in(\App\Services\Accounting\ChartOfAccountsTemplates::TEMPLATES)],
            'modules' => ['nullable', 'array'],
            'modules.*' => [Rule::in(\App\Models\CompanyModule::OPTIONAL_MODULES)],
            'name' => ['nullable', 'string', 'max:255'],
            'pan' => ['nullable', 'string', 'max:50', 'unique:companies,pan'],
            // Does this portal become the vendor's only set of books? Decides
            // whether delivered parcels post COD as income and the courier's
            // charges as an expense. Defaults off — see VendorPortalService.
            'post_transactions' => ['nullable', 'boolean'],
        ]);

        if ($vendor->hasPortal()) {
            return response()->json([
                'message' => 'This vendor already has a portal.',
                'company' => $vendor->portalCompany,
            ], 200);
        }

        try {
            $company = app(\App\Services\Vendors\VendorPortalService::class)->provision(
                $vendor,
                $validated['template'],
                $validated['modules'] ?? [],
                $request->user(),
                // array_filter on the strings only: `post_transactions` is a
                // boolean, and false is exactly the value that must survive.
                array_filter([
                    'name' => $validated['name'] ?? null,
                    'pan' => $validated['pan'] ?? null,
                ]) + [
                    'post_transactions' => (bool) ($validated['post_transactions'] ?? false),
                ],
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Portal created.',
            'company' => $company->fresh(),
            'vendor' => $vendor->fresh(),
        ], 201);
    }

    /**
     * Link a vendor to a company that already exists, rather than creating one.
     *
     * For a shop that is already set up in this install and just needs joining
     * to the courier's vendor record.
     */
    /**
     * Give the vendor its own login to the portal, or reset the password on the
     * one it already has.
     *
     * Provisioning a portal attaches the courier admin who pressed the button,
     * so until this is called the vendor has a full workspace it cannot reach.
     * Mirrors the staff/rider flow: an email plus a password the admin sets,
     * blank on update meaning "leave the password alone".
     */
    public function portalAccess(Request $request, $companyId, $vendorId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = \App\Models\Vendor::where('company_id', $companyId)->findOrFail($vendorId);

        if (! $vendor->hasPortal()) {
            return response()->json([
                'message' => 'This vendor has no portal yet — create one before granting access.',
            ], 422);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            // Required only when there is no login yet: an existing one is being
            // edited, and blank has to mean "keep the current password" or every
            // name correction would silently reset it.
            'password' => [$vendor->hasPortalLogin() ? 'nullable' : 'required', 'string', 'min:8'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = app(\App\Services\Vendors\VendorPortalService::class)->grantAccess(
                $vendor,
                $validated['email'],
                $validated['password'] ?? null,
                $validated['name'] ?? null,
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $result['created']
                ? 'Portal login created.'
                : 'Portal access granted to the existing account for that email.',
            'portal_access' => $this->portalAccessPayload($vendor->fresh()),
        ], $result['created'] ? 201 : 200);
    }

    /** Take the login away. The user account survives; only portal access goes. */
    public function revokePortalAccess(Request $request, $companyId, $vendorId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = \App\Models\Vendor::where('company_id', $companyId)->findOrFail($vendorId);

        app(\App\Services\Vendors\VendorPortalService::class)->revokeAccess($vendor);

        return response()->json([
            'message' => 'Portal access revoked.',
            'portal_access' => $this->portalAccessPayload($vendor->fresh()),
        ]);
    }

    /** Never the password hash — only whether a login exists and who holds it. */
    private function portalAccessPayload(\App\Models\Vendor $vendor): array
    {
        $user = $vendor->portalUser;

        return [
            'has_portal' => $vendor->hasPortal(),
            'has_login' => $vendor->hasPortalLogin(),
            'email' => $user?->email,
            'name' => $user?->name,
            'last_login_at' => $user?->last_login_at,
            'must_change_password' => (bool) ($user?->must_change_password),
        ];
    }

    public function attachPortal(Request $request, $companyId, $vendorId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = \App\Models\Vendor::where('company_id', $companyId)->findOrFail($vendorId);

        $validated = $request->validate([
            'company_id' => ['required', 'uuid', Rule::exists('companies', 'id')],
        ]);

        // Linking the courier to itself would have its own settlements mirror
        // back into its own books.
        if ($validated['company_id'] === $companyId) {
            return response()->json([
                'message' => 'A company cannot be its own vendor portal.',
            ], 422);
        }

        $company = \App\Models\Company::findOrFail($validated['company_id']);

        try {
            $result = app(\App\Services\Vendors\VendorPortalService::class)->attach($vendor, $company);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Portal linked.',
            'company' => $company,
            'vendor' => $vendor->fresh(),
            'backfilled' => $result,
        ]);
    }

    /**
     * Set this vendor's own DMS login.
     *
     * Under `vendor_key` auth every vendor authenticates to the DMS as itself,
     * which is what makes the DMS — not us — enforce that a vendor's sync only
     * ever returns that vendor's parcels. The columns for it have existed since
     * the vendor/package sync landed, but nothing could write to them: the DMS
     * Sync screen edits the company's master credential, and the vendor-account
     * endpoint only ever accepted mapping fields. So a courier on vendor_key
     * had no way to enter the credential the mode requires.
     *
     * It belongs here rather than behind DMS Sync because this is where an
     * operator already keeps everything else about a vendor.
     *
     * Only the login id is ever readable afterwards. The password and key are
     * encrypted at rest and are replaced rather than recovered: a blank field
     * leaves the stored value alone, and `clear` removes all three.
     */
    public function dmsCredentials(Request $request, $companyId, $vendorId)
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendor = Vendor::where('company_id', $companyId)->findOrFail($vendorId);

        $validated = $request->validate([
            'username' => ['nullable', 'string', 'max:191'],
            'password' => ['nullable', 'string', 'max:191'],
            'api_key' => ['nullable', 'string', 'max:500'],
            // Removing the credential is its own instruction, not the absence
            // of one — see below.
            'clear' => ['nullable', 'boolean'],
        ]);

        $config = \App\Models\DmsSyncConfig::where('company_id', $companyId)->first();

        if (! $config) {
            return response()->json([
                'message' => 'Set up DMS Sync for this company before giving a vendor its own login.',
            ], 422);
        }

        $account = \App\Models\DmsVendorAccount::firstOrNew([
            'company_id' => $companyId,
            'vendor_id' => $vendor->id,
        ]);

        if (! $account->exists) {
            $account->fill([
                'config_id' => $config->id,
                // How the DMS names this vendor. The name is the only handle we
                // have until a discovery run replaces it with the DMS's own ref.
                'dms_vendor_ref' => $vendor->name,
                'vendor_name' => $vendor->name,
                'is_active' => true,
            ]);
        }

        if ($validated['clear'] ?? false) {
            $account->fill(['username' => null, 'password' => null, 'api_key' => null]);
        } else {
            // Blank means "leave it alone", because the form cannot prefill a
            // password it is never allowed to read back. Treating blank as a
            // deletion would mean editing the login id silently wiped the
            // password, and the next sync would fail for no visible reason.
            // Removing a credential is therefore explicit: `clear` drops all
            // three, which is the only removal that leaves a coherent state —
            // a key outranks a login in HttpDmsClient, so dropping one and
            // keeping the other quietly changes how the vendor authenticates.
            foreach (['username', 'password', 'api_key'] as $field) {
                if (filled($validated[$field] ?? null)) {
                    $account->{$field} = $validated[$field];
                }
            }
        }

        $account->save();

        return response()->json([
            'message' => 'DMS login saved.',
            'dms_username' => $account->username,
            'dms_credentials_set' => $vendor->fresh()->hasDmsCredential(),
            // Said plainly: the credential is stored either way, but it is only
            // consulted under vendor_key. Silently accepting it under `master`
            // would leave somebody wondering why the sync ignores it.
            'note' => $config->authMode() === \App\Models\DmsSyncConfig::AUTH_VENDOR_KEY
                ? null
                : "DMS Sync is on '{$config->authMode()}' auth, which uses the company's master credential. "
                    ."This login is saved but won't be used until auth mode is 'vendor_key'.",
        ]);
    }

    public function store(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate(self::vendorRules(true));

        $validated = self::normalizePaymentDays($validated);
        $validated['company_id'] = $companyId;
        $validated['created_by'] = $request->user()->id;

        $vendor = Vendor::create($validated);
        $vendor->load('createdByUser');

        return response()->json($vendor, 201);
    }

    /**
     * Build validation rules shared by store() and update(). When $required is
     * true, core fields are required; otherwise everything uses `sometimes`.
     */
    private static function vendorRules(bool $required): array
    {
        $core = $required ? 'required' : 'sometimes|required';
        $opt = $required ? 'nullable' : 'sometimes|nullable';
        return [
            'name' => "{$core}|string|max:255",
            'contact_person' => "{$opt}|string|max:255",
            'phone' => "{$opt}|string|max:20",
            'email' => "{$opt}|email|max:255",
            'address' => "{$opt}|string|max:500",
            'pan_vat' => "{$opt}|string|max:100",
            'vendor_type' => "{$opt}|string|max:100",
            'notes' => "{$opt}|string|max:1000",
            'is_active' => ($required ? 'required' : 'sometimes|required') . '|boolean',
            'payment_days' => "{$opt}|array|max:7",
            'payment_days.*' => 'in:Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday',
            'bank_name' => "{$opt}|string|max:100",
            'bank_account_name' => "{$opt}|string|max:100",
            'bank_account_number' => "{$opt}|string|max:50",
            'bank_branch' => "{$opt}|string|max:100",
            'khalti_name' => "{$opt}|string|max:100",
            'khalti_number' => "{$opt}|string|max:50",
            'citizenship_number' => "{$opt}|string|max:100",
            'citizenship_issued_place' => "{$opt}|string|max:255",
            'citizenship_issued_date' => "{$opt}|date_format:Y-m-d",
        ];
    }

    /**
     * Normalize the incoming payment_days array into a deduped, Sunday-first
     * CSV string ready for the `payment_days` column.
     */
    private static function normalizePaymentDays(array $validated): array
    {
        if (! array_key_exists('payment_days', $validated)) {
            return $validated;
        }
        $in = $validated['payment_days'];
        if (!is_array($in)) {
            $validated['payment_days'] = null;
            return $validated;
        }
        $order = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $days = array_values(array_intersect($order, array_unique($in)));
        $validated['payment_days'] = $days ? implode(',', $days) : null;
        return $validated;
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

        $validated = $request->validate(self::vendorRules(false));
        $validated = self::normalizePaymentDays($validated);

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

        $vendor->deletionReason = $request->input('reason');
        $vendor->delete();

        return response()->json(['message' => 'Vendor deleted successfully']);
    }

    /**
     * Settlement statement for one vendor — every COD cashout line in the
     * range (matched by vendor name, since cashouts store names rather
     * than FKs), with charge totals and the bills/payables position.
     */
    /**
     * What a shop has spent with one supplier.
     *
     * The same envelope as the courier statement — vendor, period, lines,
     * totals — so the page renders either without knowing which it asked for.
     * The lines are expense transactions tagged with this vendor, which is how
     * an expense records who it was paid to.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function supplierStatement(Vendor $vendor, string $companyId, ?string $start, ?string $end)
    {
        $lines = Transaction::where('company_id', $companyId)
            ->where('type', 'expense')
            ->where('vendor_id', $vendor->id)
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->with('category:id,name')
            ->orderBy('date')
            ->get()
            ->map(fn (Transaction $t) => [
                'id' => $t->id,
                'date' => $t->date?->toDateString(),
                'particulars' => $t->particulars,
                'category' => $t->category?->name,
                'amount' => (float) $t->amount,
                'payment_method' => $t->payment_method,
                'status' => $t->status,
                'reference_no' => $t->reference_no,
            ]);

        // Open bills, where AP is in use — the same context the courier
        // statement carries, and the half of "what do we owe them" that
        // paid expenses do not answer.
        $bills = \App\Models\Bill::where('company_id', $companyId)
            ->where('vendor_id', $vendor->id)
            ->when($start, fn ($q) => $q->whereDate('bill_date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('bill_date', '<=', $end))
            ->selectRaw('COUNT(*) as bills, COALESCE(SUM(total), 0) as billed,
                COALESCE(SUM(paid_total), 0) as paid, COALESCE(SUM(balance), 0) as balance')
            ->first();

        return response()->json([
            // Says which shape this is, so the page never reads cashout fields
            // off a supplier statement or the other way round.
            'kind' => 'supplier',
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'contact_person' => $vendor->contact_person,
                'phone' => $vendor->phone,
                'pan_vat' => $vendor->pan_vat,
            ],
            'period' => ['start' => $start, 'end' => $end],
            'lines' => $lines,
            'totals' => [
                'entries' => $lines->count(),
                'spent' => round((float) $lines->sum('amount'), 2),
            ],
            // The same key the courier statement uses for the same thing —
            // two names for one concept is how a page ends up reading the one
            // that isn't there.
            'bills_summary' => [
                'bills' => (int) ($bills->bills ?? 0),
                'billed' => (float) ($bills->billed ?? 0),
                'paid' => (float) ($bills->paid ?? 0),
                'balance' => (float) ($bills->balance ?? 0),
            ],
        ]);
    }

    public function statement(Request $request, $companyId, $id)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $vendor = Vendor::where('company_id', $companyId)->findOrFail($id);

        // ─── WHOSE STATEMENT IS THIS? ───────────────────────────────────────
        // Built from COD cashouts, which is the courier's relationship: money
        // settled TO the vendor for parcels carried. On a shop's books the same
        // vendor is a supplier they pay, and cashouts against them are empty —
        // so the statement was a page of zeros for exactly the companies whose
        // supplier spend is the number they want.
        if (Company::find($companyId)?->buysFromVendors()) {
            return $this->supplierStatement($vendor, $companyId, $start, $end);
        }

        $lines = \App\Models\CodCashout::where('company_id', $companyId)
            ->where('vendor_name', $vendor->name)
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->when($start, fn ($q) => $q->whereDate('date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('date', '<=', $end))
            ->with('staff:id,name')
            ->orderBy('date')
            ->orderBy('created_at')
            ->get()
            ->map(function ($c) {
                $charges = (float) ($c->commission ?? 0)
                    + (float) ($c->inside_valley_charges ?? 0)
                    + (float) ($c->outside_valley_charges ?? 0)
                    + (float) ($c->banking_charges ?? 0)
                    + (float) ($c->cancellation_charges ?? 0)
                    + (float) ($c->additional_charges ?? 0);
                return [
                    'id' => $c->id,
                    'date' => $c->date?->format('Y-m-d'),
                    'reference_no' => $c->reference_no,
                    'staff_name' => $c->staff?->name,
                    'total_cod_payment' => (float) $c->total_cod_payment,
                    'commission' => (float) ($c->commission ?? 0),
                    'inside_valley_charges' => (float) ($c->inside_valley_charges ?? 0),
                    'outside_valley_charges' => (float) ($c->outside_valley_charges ?? 0),
                    'banking_charges' => (float) ($c->banking_charges ?? 0),
                    'cancellation_charges' => (float) ($c->cancellation_charges ?? 0),
                    'additional_charges' => (float) ($c->additional_charges ?? 0),
                    'total_charges' => round($charges, 2),
                    'net_cashout' => (float) $c->cashout_amount,
                    'payment_method' => $c->payment_method,
                    'status' => $c->status,
                ];
            });

        // Payables context: open bills for this vendor (when AP is in use).
        $billsSummary = \App\Models\Bill::where('company_id', $companyId)
            ->where('vendor_id', $vendor->id)
            ->when($start, fn ($q) => $q->whereDate('bill_date', '>=', $start))
            ->when($end, fn ($q) => $q->whereDate('bill_date', '<=', $end))
            ->selectRaw('COUNT(*) as bills, COALESCE(SUM(total), 0) as billed,
                COALESCE(SUM(paid_total), 0) as paid, COALESCE(SUM(balance), 0) as balance')
            ->first();

        return response()->json([
            'vendor' => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'contact_person' => $vendor->contact_person,
                'phone' => $vendor->phone,
                'pan_vat' => $vendor->pan_vat,
            ],
            'period' => ['start' => $start, 'end' => $end],
            'lines' => $lines,
            'totals' => [
                'entries' => $lines->count(),
                'total_cod_payment' => round((float) $lines->sum('total_cod_payment'), 2),
                'total_charges' => round((float) $lines->sum('total_charges'), 2),
                'net_cashout' => round((float) $lines->sum('net_cashout'), 2),
                'completed_cashout' => round((float) $lines->where('status', 'completed')->sum('net_cashout'), 2),
                'pending_cashout' => round((float) $lines->where('status', 'pending')->sum('net_cashout'), 2),
            ],
            'bills_summary' => [
                'bills' => (int) ($billsSummary->bills ?? 0),
                'billed' => (float) ($billsSummary->billed ?? 0),
                'paid' => (float) ($billsSummary->paid ?? 0),
                'balance' => (float) ($billsSummary->balance ?? 0),
            ],
        ]);
    }

    /**
     * Find vendor groups that share the same (name, phone) within this
     * company and delete all but the oldest in each group. Reports how many
     * duplicate rows were removed. Used by the "Remove duplicates" button on
     * the vendors page to clean up legacy data created before import dedup
     * was added.
     */
    public function removeDuplicates(Request $request, $companyId)
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $vendors = Vendor::where('company_id', $companyId)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'name', 'phone']);

        $seen = [];
        $duplicateIds = [];
        foreach ($vendors as $v) {
            $key = strtolower(trim((string) $v->name)) . '|' . strtolower(trim((string) $v->phone));
            if (isset($seen[$key])) {
                $duplicateIds[] = $v->id;
            } else {
                $seen[$key] = true;
            }
        }

        $removed = 0;
        if (!empty($duplicateIds)) {
            $removed = Vendor::where('company_id', $companyId)
                ->whereIn('id', $duplicateIds)
                ->delete();
        }

        return response()->json([
            'message' => "Removed {$removed} duplicate vendors.",
            'removed' => $removed,
        ]);
    }

    /**
     * Download a CSV template for bulk import.
     */
    public function importTemplate(Request $request, $companyId): StreamedResponse
    {
        if (!$request->user()->hasCompanyAccess($companyId)) {
            abort(403, 'Unauthorized');
        }

        $headers = ['name', 'vendor_type', 'contact_person', 'phone', 'email', 'address', 'pan_vat', 'notes'];
        $example = ['ACME Supplies Pvt Ltd', 'vendor', 'John Doe', '9801234567', 'accounts@acme.example', 'Kathmandu', '601234567', 'Preferred supplier'];

        return response()->streamDownload(function () use ($headers, $example) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            fputcsv($out, $example);
            fclose($out);
        }, 'vendors_import_template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Bulk-import vendors from an uploaded xlsx/xls/csv file.
     * Expected headers (case-insensitive, underscores/spaces ok): name, vendor_type,
     * contact_person, phone, email, address, pan_vat, notes.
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

        // Dedup keys: lowercased "name|phone" of existing vendors in this company.
        // Re-importing the same file (or a file containing rows that already exist)
        // is the single biggest source of duplicate clutter in production.
        $existingKeys = Vendor::where('company_id', $companyId)
            ->get(['name', 'phone'])
            ->map(fn ($v) => strtolower(trim((string) $v->name)) . '|' . strtolower(trim((string) $v->phone)))
            ->flip();
        $seenInThisFile = [];

        foreach ($parsed['rows'] as $idx => $row) {
            $lineNo = $idx + 2;
            $payload = [
                'name' => (string) ($row['name'] ?? ''),
                'vendor_type' => (string) ($row['vendor_type'] ?? 'vendor'),
                'contact_person' => $row['contact_person'] ?? null,
                'phone' => (string) ($row['phone'] ?? ''),
                'email' => $row['email'] ?? null,
                'address' => $row['address'] ?? null,
                'pan_vat' => $row['pan_vat'] ?? null,
                'notes' => $row['notes'] ?? null,
            ];

            $validator = Validator::make($payload, [
                'name' => 'required|string|max:255',
                'vendor_type' => 'nullable|string|max:100',
                'contact_person' => 'nullable|string|max:255',
                'phone' => 'nullable|string|max:50',
                'email' => 'nullable|email|max:255',
                'address' => 'nullable|string|max:500',
                'pan_vat' => 'nullable|string|max:50',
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

            Vendor::create(array_merge($payload, [
                'company_id' => $companyId,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]));
            $created++;
        }

        return response()->json([
            'message' => "Imported {$created} vendors, skipped {$duplicates} duplicates (" . count($errors) . ' errors).',
            'created' => $created,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'errors' => array_slice($errors, 0, 50),
        ]);
    }
}

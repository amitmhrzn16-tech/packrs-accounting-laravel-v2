<?php

namespace App\Services\Vendors;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\ChartOfAccountsTemplates;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\CompanyFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Turns a courier's vendor record into a company of its own.
 *
 * The courier (say Kumari Express) knows ABC Company as a row in `vendors` — a
 * name, a phone, a bank account. A portal gives ABC the other half: its own
 * chart of accounts, its own modules, its own users, and a DMS connection that
 * shows it only its own parcels.
 *
 * The portal is an ordinary Company. Nothing downstream treats it specially —
 * the dashboard, modules and permissions all work the way they do for a company
 * somebody created by hand. The only difference is the link back to the vendor
 * row that spawned it, which is what lets a cashout on the courier's side find
 * the right books on the vendor's side.
 *
 * The DMS config is created on the vendor's terms:
 *   perspective = vendor       COD is its sales, courier charges its expense
 *   auth_mode   = vendor_key   it authenticates with its own key, so the DMS
 *                              itself enforces that it sees only its parcels
 */
class VendorPortalService
{
    /**
     * Modules that belong to the courier's own operation and mean nothing on a
     * vendor shop's portal.
     *
     * `ncm` is the courier's link to Nepal Can Move — another carrier's
     * relationship entirely. The rest are the mechanics of running a delivery
     * fleet: riders handing in cash, their attendance, their pay, and the
     * complaints raised against them.
     *
     * The whole HR group goes, not just its payroll half. A vendor shop may
     * well employ people, but it does not employ *these* people: the staff
     * records, shifts and complaints in this install belong to the courier's
     * riders. Leaving the group up offered a shop an HR area that could only
     * ever describe somebody else's workforce. If a vendor wants HR for their
     * own staff, it is switched back on per portal in Settings → Modules.
     *
     * The sidebar drops a group whose children are all hidden, so disabling
     * these removes "HR Dashboard" outright rather than leaving an empty shell.
     */
    /** What a vendor's own "vendors" list actually holds: who they buy from. */
    public const PORTAL_VENDOR_LABEL = 'Suppliers';

    /**
     * What a vendor may do inside their own portal.
     *
     * Everything. They are the admin of that company — it is their business and
     * their books — so they enter, correct, approve and remove their own work
     * exactly as any company admin does with theirs.
     *
     * (An earlier version withheld `delete` everywhere on the grounds that a
     * portal's records are copies. That reasoning only holds for the records
     * that actually are copies, which is the list below; applied globally it
     * stopped a vendor deleting an expense they had typed themselves.)
     */
    public const PORTAL_ACTIONS = ['view', 'add', 'edit', 'delete', 'approve', 'comments'];

    /**
     * Actions withheld per module when a portal login is seeded, on top of the
     * list above.
     *
     * These are the starting grants, not a ceiling: an admin ticks any of them
     * back on for a member in Settings → Permissions, and the route honours
     * whatever is ticked. What this list decides is what a vendor holds on day
     * one, before anybody has been asked.
     *
     * A vendor's COD Cashout rows are the courier's settlements copied over and
     * rewritten from that record on every save. An edit is overwritten the next
     * time the courier touches theirs, and a deletion reappears — so both
     * promise a control that does not exist.
     *
     * `approve` is the same promise wearing a more convincing hat. Approving a
     * settlement is the courier signing off that they have paid it, and the
     * status travels with the copy on every mirror pass — so a vendor pressing
     * Approve marks their own copy completed until the next sync puts the
     * courier's answer back, and Reject cancels a payment the courier is still
     * making. Neither reaches the courier's books.
     *
     * The vendor's real say is one document along: the receipt mirrored into
     * their Transactions lands `pending` and is theirs to approve, which is
     * what verifying a settlement actually means on their side.
     *
     * Viewing stays — the settlement is about their money.
     */
    public const PORTAL_WITHHELD = [
        'cod_cashout' => ['edit', 'delete', 'approve'],
    ];

    private const COURIER_ONLY_MODULES = [
        'ncm',
        'daily_cash',
        'attendance',
        'salary',
        'advances',
        'hr',
        'staff',
        'complaints',
    ];

    /**
     * The subset that is wrong on a vendor's books no matter whose company it
     * is — switched off even when attaching a company somebody already runs.
     *
     * `ncm` is the courier's own account with Nepal Can Move: another carrier's
     * relationship, another company's money. A vendor looking at it would be
     * reading the courier's carrier ledger, not their own.
     *
     * The rest of COURIER_ONLY_MODULES are only *irrelevant* to a fresh portal,
     * not wrong — a shop can genuinely run attendance and payroll — so attaching
     * an existing company leaves those exactly as its operator set them.
     */
    private const NEVER_ON_A_VENDOR_PORTAL = ['ncm'];

    public function __construct(private readonly CompanyProvisioningService $provisioning) {}

    /**
     * Provision a portal for a vendor. Idempotent: a vendor that already has
     * one gets it back rather than a second.
     *
     * @param  string[]  $modules  accounting modules to switch on
     */
    /**
     * Bring an existing portal in line with how a vendor portal is provisioned
     * today: courier-only modules off, and the suppliers list named for what it
     * actually holds.
     *
     * Separate from hideCourierOnlyModules() because that one runs
     * automatically on attach and must stay narrow. This is the full list, and
     * it is only ever called when somebody asks for it — it can't distinguish a
     * portal this app built from a working company that was attached, and
     * switching HR off on the second kind would take away something real.
     *
     * @return string[] modules actually turned off
     */
    public function tidyPortalForVendorUse(Company $portal, ?User $by = null): array
    {
        $turnedOff = [];

        foreach (self::COURIER_ONLY_MODULES as $feature) {
            $module = CompanyModule::withoutCompanyScope()->firstOrNew([
                'company_id' => $portal->id,
                'module_key' => $feature,
            ]);

            if ($module->exists && ! $module->enabled) {
                continue;
            }

            $module->fill([
                'enabled' => false,
                'enabled_at' => now(),
                'enabled_by' => $by?->id ?? $portal->created_by_id,
            ])->save();

            $turnedOff[] = $feature;
        }

        // Only when it is still the inherited default — a portal whose operator
        // has already renamed it keeps their word.
        if (in_array(trim((string) $portal->vendor_label), ['', 'Vendors / Clients'], true)) {
            $portal->forceFill(['vendor_label' => self::PORTAL_VENDOR_LABEL])->save();
        }

        return $turnedOff;
    }

    public function provision(
        Vendor $vendor,
        string $template,
        array $modules,
        User $by,
        array $overrides = [],
    ): Company {
        // Read the column, not the relation: after a provision on this same
        // instance the relation is still cached as null, and re-provisioning
        // would give the vendor a second set of books.
        if ($vendor->portal_company_id) {
            return $vendor->portalCompany()->first();
        }

        if (! in_array($template, ChartOfAccountsTemplates::TEMPLATES, true)) {
            throw new RuntimeException("Unknown chart-of-accounts template '{$template}'.");
        }

        $courier = $vendor->company;

        return DB::transaction(function () use ($vendor, $template, $modules, $by, $overrides, $courier) {
            $company = Company::create([
                'name' => $overrides['name'] ?? $vendor->name,
                'legal_name' => $overrides['legal_name'] ?? $vendor->name,
                'pan' => $overrides['pan'] ?? null,
                'email' => $vendor->email,
                'phone' => $vendor->phone,
                'address' => $vendor->address,
                // Inherit the courier's currency and fiscal calendar: they trade
                // with each other, so figures that don't line up would be worse
                // than useless.
                'base_currency_id' => $courier?->base_currency_id,
                'currency' => $courier?->currency ?? 'NPR',
                'fiscal_year_start_month' => $courier?->fiscal_year_start_month ?? 4,
                'created_by_id' => $by->id,
                // The same word means opposite things on the two sides. To the
                // courier a "vendor" is the shop it delivers for — the customer.
                // To the shop it is whoever they buy stock from — the supplier.
                // Inheriting the courier's wording would have a vendor reading
                // "Vendors / Clients" and reasonably expecting to find
                // themselves, or their own buyers, in a list that is actually
                // for their suppliers. Renameable per company as before.
                'vendor_label' => self::PORTAL_VENDOR_LABEL,
            ]);

            // Seeds the chart of accounts, default roles, tax rates and fiscal
            // periods, and stamps `profile` so the dashboard knows what kind of
            // business this is.
            $this->provisioning->provision($company, $template, $modules, $by);

            // Feature modules a vendor portal needs on day one. Accounting
            // modules came from $modules above; these are the sidebar features.
            foreach (['transactions', 'income', 'expenses', 'vendors', 'reports', 'dms_sync', 'cod_cashout'] as $feature) {
                CompanyModule::withoutCompanyScope()->updateOrCreate(
                    ['company_id' => $company->id, 'module_key' => $feature],
                    ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $by->id],
                );
            }

            // Feature modules default to ON unless a row says otherwise, so
            // anything a vendor shop has no use for has to be switched off
            // explicitly or it appears in their sidebar on day one.
            //
            // NCM is the courier's own relationship with another courier —
            // nothing about it is the shop's business, and its pages would
            // simply be empty.
            foreach (self::COURIER_ONLY_MODULES as $feature) {
                CompanyModule::withoutCompanyScope()->updateOrCreate(
                    ['company_id' => $company->id, 'module_key' => $feature],
                    ['enabled' => false, 'enabled_at' => now(), 'enabled_by' => $by->id],
                );
            }

            CompanyUser::firstOrCreate(
                ['company_id' => $company->id, 'user_id' => $by->id],
                ['role' => 'company_admin'],
            );

            $this->linkDms($vendor, $company, $courier, $by, (bool) ($overrides['post_transactions'] ?? false));

            $vendor->forceFill([
                'portal_company_id' => $company->id,
                'portal_profile' => $template,
            ])->save();

            // Replay what already happened. A courier that has been settling
            // with this vendor for months would otherwise hand them a portal
            // showing nothing, with their whole history one company away.
            app(CashoutMirror::class)->backfillFor($vendor);
            app(ExchangeOrderMirror::class)->backfillFor($vendor);

            return $company;
        });
    }

    /**
     * Switch off the modules that a company must not carry once it is somebody's
     * vendor portal. Idempotent, and safe to run over a portal repeatedly.
     *
     * @return string[] modules actually turned off by this call
     */
    public function hideCourierOnlyModules(Company $company, ?User $by = null): array
    {
        $turnedOff = [];

        foreach (self::NEVER_ON_A_VENDOR_PORTAL as $feature) {
            $module = CompanyModule::withoutCompanyScope()->firstOrNew([
                'company_id' => $company->id,
                'module_key' => $feature,
            ]);

            // A missing row means the module is on by default, so "no row" and
            // "enabled" both need writing — only an existing disabled row is
            // already correct.
            if ($module->exists && ! $module->enabled) {
                continue;
            }

            $module->fill([
                'enabled' => false,
                'enabled_at' => now(),
                'enabled_by' => $by?->id ?? $company->created_by_id,
            ])->save();

            $turnedOff[] = $feature;
        }

        return $turnedOff;
    }

    /**
     * Link a vendor to a company that already exists.
     *
     * `provision()` only ever makes a new one, which misses the case that turns
     * up in practice: the shop is already a company in this install — set up by
     * hand, or migrated in — and simply needs joining to the courier's vendor
     * record. Without this, its portal shows nothing forever, because every
     * mirror keys off `portal_company_id` and there isn't one.
     *
     * Deliberately does NOT touch the company's chart of accounts, DMS config,
     * or most of its modules: it is somebody's working company, not a blank to
     * provision. The one exception is NEVER_ON_A_VENDOR_PORTAL — becoming a
     * vendor portal is exactly what makes those wrong, so they go off here.
     *
     * @return array{cashouts: int, exchanges: int}
     */
    public function attach(Vendor $vendor, Company $company): array
    {
        if ($vendor->portal_company_id && $vendor->portal_company_id !== $company->id) {
            throw new RuntimeException(
                "{$vendor->name} already has a portal. Detach it before linking another company."
            );
        }

        $taken = Vendor::withoutGlobalScopes()
            ->where('portal_company_id', $company->id)
            ->where('id', '!=', $vendor->id)
            ->first();

        // One company cannot be two vendors' books.
        if ($taken) {
            throw new RuntimeException("{$company->name} is already the portal for {$taken->name}.");
        }

        return DB::transaction(function () use ($vendor, $company) {
            $vendor->forceFill([
                'portal_company_id' => $company->id,
                'portal_profile' => $vendor->portal_profile ?: $company->profile,
            ])->save();

            $this->hideCourierOnlyModules($company);

            return [
                'cashouts' => app(CashoutMirror::class)->backfillFor($vendor),
                'exchanges' => app(ExchangeOrderMirror::class)->backfillFor($vendor),
            ];
        });
    }

    /**
     * Give the portal its own DMS connection, pre-filled from the courier's.
     *
     * The base URL and paths are the same DMS either way, so copying them saves
     * the vendor discovering them. The credential is deliberately NOT copied —
     * the vendor supplies its own key, which is the whole point of the
     * vendor_key mode.
     */
    private function linkDms(
        Vendor $vendor,
        Company $company,
        ?Company $courier,
        User $by,
        bool $postTransactions = false,
    ): void {
        $courierConfig = $courier
            ? DmsSyncConfig::where('company_id', $courier->id)->first()
            : null;

        // Created either way. The vendor needs somewhere to put its own key and
        // to choose how cashouts land, whether or not the courier has a config
        // to copy endpoints from.
        // Endpoint columns are NOT NULL with sensible defaults, so anything the
        // courier hasn't set is omitted rather than written as null — the
        // column default is a better answer than a constraint violation.
        $copied = array_filter([
            'dms_base_url' => $courierConfig?->dms_base_url,
            'dms_login_path' => $courierConfig?->dms_login_path,
            'dms_fetch_path' => $courierConfig?->dms_fetch_path,
            'dms_packages_path' => $courierConfig?->dms_packages_path,
            'dms_vendors_path' => $courierConfig?->dms_vendors_path,
            'branch_id' => $courierConfig?->branch_id,
            'branch_name' => $courierConfig?->branch_name,
        ], fn ($v) => $v !== null && $v !== '');

        $config = DmsSyncConfig::create($copied + [
            'company_id' => $company->id,
            // No base URL to copy: the vendor supplies its own DMS address.
            'dms_base_url' => '',
            'branch_id' => '1',
            'auth_mode' => DmsSyncConfig::AUTH_VENDOR_KEY,
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            // Off until the vendor enters its own key — a sync with no
            // credential would only ever fail.
            'sync_enabled' => false,
            // Whether this portal is the vendor's only set of books.
            //
            // Off means parcels are recorded but nothing is posted: no COD
            // sales income, no delivery-charge expense. Right for a vendor
            // running their own shop system, which already posts those sales
            // from its own orders in more detail than we ever will — posting
            // them here too would roughly double their revenue.
            //
            // Wrong for a vendor whose accounting IS this portal, who then sees
            // a settlement land with no sale behind it and no charge anywhere.
            // As an invisible default that reads as broken books, so the
            // portal-creation screen now asks instead of assuming.
            'post_transactions' => $postTransactions,
            'sync_cod_cashouts' => false,
        ]);

        // The vendor as the DMS knows it, so its fetch is scoped correctly.
        $ref = DmsVendorAccount::where('company_id', $courier?->id)
            ->where('vendor_id', $vendor->id)
            ->value('dms_vendor_ref');

        DmsVendorAccount::create([
            'company_id' => $company->id,
            'config_id' => $config->id,
            'dms_vendor_ref' => $ref ?: $vendor->name,
            'vendor_name' => $vendor->name,
            'cashout_vendor_name' => $vendor->name,
            'is_active' => true,
        ]);
    }

    /**
     * Give the vendor its own way into its portal.
     *
     * Provisioning creates the company and attaches the courier admin who
     * pressed the button, which left the vendor with a full workspace and no
     * door. This is that door, and it is deliberately an ordinary user account
     * on the ordinary login: the portal is an ordinary Company, so a second
     * auth surface would buy nothing but somewhere else for a session bug to
     * live.
     *
     * An existing account with this email is linked rather than rejected — a
     * vendor that already logs in elsewhere in the system should not be forced
     * to hold two identities — and its password is only touched when one is
     * supplied.
     *
     * Grants matter as much as the link: hasFeatureAccess() reads
     * company_user_modules, not the role, so a member with no grant rows signs
     * in successfully and lands on an empty sidebar. Every module the portal
     * has switched on is granted here, clamped to what the role may hold.
     *
     * @return array{user: User, created: bool}
     */
    public function grantAccess(Vendor $vendor, string $email, ?string $password, ?string $name = null): array
    {
        if (! $vendor->hasPortal()) {
            throw new RuntimeException('This vendor has no portal yet — create one before granting access.');
        }

        $email = strtolower(trim($email));

        return DB::transaction(function () use ($vendor, $email, $password, $name) {
            $user = User::where('email', $email)->first();
            $created = false;

            if (! $user) {
                if (blank($password)) {
                    throw new RuntimeException('A password is required when creating a new portal login.');
                }

                $user = User::create([
                    'name' => $name ?: $vendor->name,
                    'email' => $email,
                    'password_hash' => Hash::make($password),
                    // Scoped to their own portal by the CompanyUser link below;
                    // the global role is what they are outside any company, and
                    // outside their portal a vendor is nobody.
                    'role' => 'viewer',
                    'password_changed_at' => now(),
                    // The courier chose this password, so it is shared knowledge
                    // until the vendor replaces it.
                    'must_change_password' => true,
                ]);
                $created = true;
            } elseif (filled($password)) {
                $user->forceFill([
                    'password_hash' => Hash::make($password),
                    'password_changed_at' => now(),
                    'must_change_password' => true,
                ])->save();
            }

            CompanyUser::updateOrCreate(
                ['company_id' => $vendor->portal_company_id, 'user_id' => $user->id],
                ['role' => 'company_admin'],
            );

            $this->seedGrants($vendor->portalCompany, $user, 'company_admin');

            $vendor->forceFill(['portal_user_id' => $user->id])->save();

            return ['user' => $user, 'created' => $created];
        });
    }

    /**
     * Take the login away without destroying anything.
     *
     * The membership and its grants go; the user account stays, because it may
     * be the vendor's identity elsewhere in the system, and deleting it would
     * orphan whatever it created. Re-granting is the same call as before.
     */
    public function revokeAccess(Vendor $vendor): void
    {
        if (! $vendor->hasPortalLogin()) {
            return;
        }

        DB::transaction(function () use ($vendor) {
            CompanyUser::where('company_id', $vendor->portal_company_id)
                ->where('user_id', $vendor->portal_user_id)
                ->delete();

            CompanyUserModule::where('company_id', $vendor->portal_company_id)
                ->where('user_id', $vendor->portal_user_id)
                ->delete();

            $vendor->forceFill(['portal_user_id' => null])->save();
        });
    }

    /**
     * Grant every action the role may hold on every module the portal has on.
     *
     * Rewritten rather than merged: the portal's module set is the authority on
     * what exists there, so a module switched off should stop granting even if
     * an older row still says otherwise.
     */
    public function seedGrants(Company $portal, User $user, string $role): void
    {
        // Clamped by the role as well, so a narrower role can never be widened
        // here — the list above says what a vendor should have, the role says
        // what anyone with it may have, and the smaller of the two wins.
        $allowed = array_values(array_intersect(
            self::PORTAL_ACTIONS,
            CompanyFeature::actionsForRole($role),
        ));
        $enabled = $portal->enabledModuleKeys();

        CompanyUserModule::where('company_id', $portal->id)
            ->where('user_id', $user->id)
            ->delete();

        $rows = [];
        $now = now();

        foreach (CompanyFeature::GRANTABLE as $module) {
            if (! in_array(CompanyFeature::switchFor($module), $enabled, true)) {
                continue;
            }
            $withheld = self::PORTAL_WITHHELD[$module] ?? [];

            foreach (array_diff(array_intersect($allowed, CompanyFeature::actionsFor($module)), $withheld) as $action) {
                $rows[] = [
                    'company_id' => $portal->id,
                    'user_id' => $user->id,
                    'module_key' => $module,
                    'action' => $action,
                    'granted_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            CompanyUserModule::insert($rows);
        }
    }
}

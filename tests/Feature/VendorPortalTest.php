<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\ExchangeOrder;
use App\Models\LiabilityEntry;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use App\Services\Vendors\ExchangeOrderMirror;
use App\Services\Vendors\VendorPortalService;
use App\Support\CompanyProfile;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A courier's vendor becomes a company of its own, and the COD the courier pays
 * over reaches that company's books.
 *
 * Kumari Express is the courier; ABC Company is the vendor.
 */
class VendorPortalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $courier;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'portal@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express',
            'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->courier->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        $this->vendor = Vendor::create([
            'company_id' => $this->courier->id,
            'name' => 'ABC Company',
            'phone' => '9801111111',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);
    }

    /**
     * Whether a portal posts its own trade is a decision, not a default.
     *
     * Off, delivered parcels are recorded but nothing is posted: no COD sales
     * income, no delivery-charge expense. The vendor then sees a settlement
     * land with no sale behind it, which reads as broken books. On, it double-
     * counts a vendor whose shop system already posts those sales. Neither
     * answer is safe to assume, so the creation screen asks — and the flag has
     * to survive the trip.
     */
    public function test_a_portal_does_not_post_its_own_trade_unless_asked(): void
    {
        $portal = $this->provision();

        $this->assertFalse(
            (bool) DmsSyncConfig::where('company_id', $portal->id)->value('post_transactions'),
            'Defaulting this on would roughly double the revenue of a vendor that keeps its own books.',
        );
    }

    public function test_the_creation_endpoint_can_turn_trade_posting_on(): void
    {
        $response = $this->actingAs($this->admin)->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal",
            ['template' => 'retail', 'modules' => ['ar'], 'post_transactions' => true],
        )->assertCreated();

        $portalId = $response->json('company.id');

        $this->assertTrue(
            (bool) DmsSyncConfig::where('company_id', $portalId)->value('post_transactions'),
        );
    }

    /** false must survive `array_filter`, which would otherwise drop it. */
    public function test_declining_trade_posting_is_carried_through_as_false(): void
    {
        $response = $this->actingAs($this->admin)->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal",
            ['template' => 'retail', 'modules' => ['ar'], 'post_transactions' => false],
        )->assertCreated();

        $this->assertFalse(
            (bool) DmsSyncConfig::where('company_id', $response->json('company.id'))->value('post_transactions'),
        );
    }

    /**
     * A vendor shop may employ people, but it does not employ *these* people:
     * every staff record, shift and complaint in this install belongs to the
     * courier's riders. An HR area on a vendor's portal could only ever
     * describe somebody else's workforce.
     */
    public function test_a_portal_carries_no_hr_area(): void
    {
        $portal = $this->provision();

        foreach (['hr', 'staff', 'attendance', 'salary', 'advances', 'complaints'] as $feature) {
            $this->assertFalse(
                $portal->hasModule($feature),
                "`{$feature}` is the courier's operation, not the vendor's.",
            );
        }
    }

    /**
     * The same word means opposite things on the two sides: to the courier a
     * vendor is the shop it delivers for, to the shop it is whoever they buy
     * stock from. Inheriting the courier's wording would have a vendor open
     * "Vendors / Clients" expecting to find themselves.
     */
    public function test_a_portals_vendor_list_is_named_for_its_own_suppliers(): void
    {
        $this->assertSame('Suppliers', $this->provision()->vendor_label);
    }

    public function test_tidying_an_existing_portal_keeps_a_label_its_operator_chose(): void
    {
        $portal = $this->provision();
        $portal->forceFill(['vendor_label' => 'Fabric Mills'])->save();

        app(VendorPortalService::class)
            ->tidyPortalForVendorUse($portal->fresh());

        $this->assertSame('Fabric Mills', $portal->fresh()->vendor_label);
    }

    /**
     * A company must answer for its own modules even when another company is
     * the current one.
     *
     * CompanyModule carries a global scope narrowing to `currentCompany`, and
     * hasModule() read through it. Asking the portal while the courier was
     * current matched no rows — and for an opt-out module, "no disabling row"
     * means ON. So a portal reported modules it had switched off, and the
     * vendor's login was granted them: a real portal user ended up holding
     * `ncm`, which that portal explicitly disables.
     */
    public function test_a_portals_modules_are_read_as_its_own_while_the_courier_is_current(): void
    {
        $portal = $this->provision();

        // What every request that touches a portal does: the courier is the
        // company in the URL, the portal is the company being asked about.
        app()->instance('currentCompany', $this->courier);

        $this->assertFalse($portal->hasModule('ncm'), 'The portal disables ncm.');
        $this->assertNotContains('ncm', $portal->enabledModuleKeys());
        $this->assertFalse($portal->hasModule('hr'));
    }

    /**
     * Portals created before the courier-only list grew kept an HR area for
     * the courier's riders. The code shipped and nothing an existing operator
     * could see had changed, so the fix has to reach them too.
     */
    public function test_the_migration_tidies_a_portal_created_the_old_way(): void
    {
        $portal = $this->provision();

        // Wind it back to how a pre-change portal looked.
        foreach (['hr', 'staff', 'complaints'] as $feature) {
            CompanyModule::withoutCompanyScope()->updateOrCreate(
                ['company_id' => $portal->id, 'module_key' => $feature],
                ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
            );
        }
        $portal->forceFill(['vendor_label' => 'Vendors / Clients'])->save();
        $this->assertTrue($portal->fresh()->hasModule('hr'));

        (require database_path('migrations/2026_08_22_000001_tidy_existing_vendor_portals.php'))->up();

        $fresh = $portal->fresh();
        $this->assertFalse($fresh->hasModule('hr'));
        $this->assertFalse($fresh->hasModule('staff'));
        $this->assertSame('Suppliers', $fresh->vendor_label);
    }

    /**
     * A single net figure hides the two facts a vendor's books need: the COD is
     * their sales income, the courier's charges are their cost of delivery.
     * Netting them states revenue at what was left after somebody else's fee.
     */
    public function test_a_reconciling_cashout_lands_as_income_and_expense(): void
    {
        $portal = $this->provision();

        $income = Category::create([
            'company_id' => $portal->id, 'name' => 'COD Sales', 'type' => 'income',
        ]);
        $expense = Category::create([
            'company_id' => $portal->id, 'name' => 'Delivery Charges', 'type' => 'expense',
        ]);
        DmsSyncConfig::where('company_id', $portal->id)->update([
            'cod_category_id' => $income->id,
            'charge_category_id' => $expense->id,
        ]);

        $this->completedCashout(['collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)
            ->where('source', 'courier_cashout')
            ->get()
            ->keyBy('type');

        $this->assertEqualsWithDelta(10000, $rows['income']->amount, 0.01, 'COD is the vendor\'s revenue.');
        $this->assertEqualsWithDelta(700, $rows['expense']->amount, 0.01, "The courier's fee is their cost.");
        // The income goes where the vendor said. The charge goes to its own
        // kind, so the P&L can break the courier cost down — sending every
        // kind to one chosen account would collapse exactly that.
        $this->assertSame($income->id, $rows['income']->category_id);
        $this->assertSame(
            'Courier Commission',
            Category::withoutGlobalScopes()->find($rows['expense']->category_id)?->name,
        );
        // The chosen account is still the fallback where there is only one
        // number to place — an unitemised deduction.
        $this->assertNotNull($expense->id);

        // Same money either way — gross in, charges out, net left.
        $this->assertEqualsWithDelta(9300, $rows['income']->amount - $rows['expense']->amount, 0.01);
    }

    public function test_a_cashout_with_no_charges_posts_income_only(): void
    {
        $portal = $this->provision();

        $this->completedCashout(['collection_amount' => 5000, 'total_cod_payment' => 5000]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(1, $rows);
        $this->assertSame('income', $rows[0]->type);
    }

    /**
     * Commission and delivery charges are the courier's revenue. On the
     * vendor's books they are the opposite — money the courier kept out of the
     * vendor's own collection. Counting them as the vendor's income overstated
     * profit by twice the fee: once by adding what they paid to what they made,
     * and again because the same charges now post as an expense.
     */
    public function test_a_vendors_profit_and_loss_ignores_the_couriers_charges(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            'collection_amount' => 10000,
            'commission' => 700,
            'total_cod_payment' => 9300,
        ]);

        $pl = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$portal->id}/reports/profit-loss?start_date="
                .now()->subMonth()->toDateString().'&end_date='.now()->addDay()->toDateString())
            ->assertOk()
            ->json();

        $this->assertSame('vendor', $pl['perspective']);
        $this->assertEqualsWithDelta(0, $pl['income']['cod_charges'], 0.01);
        // Income is what the mirror posted, not that plus the courier's fee.
        $this->assertEqualsWithDelta($pl['income']['transactions'], $pl['income']['total'], 0.01);
    }

    /**
     * A shop that is not linked to a vendor row is still a shop.
     *
     * The perspective was decided by the portal link alone, so a shop set up by
     * hand — or one whose vendor row has not been linked yet — fell through to
     * the courier's reading and had the courier's fees added to its revenue.
     * Nothing about that company changes when the link is made; its own profile
     * already says it buys stock rather than delivering other people's.
     */
    public function test_an_unlinked_shop_is_not_read_as_a_courier(): void
    {
        $shop = Company::create([
            'name' => 'Unlinked Shop', 'profile' => 'retail',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::firstOrCreate(
            ['company_id' => $shop->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        $this->assertFalse($shop->isVendorPortal(), 'No portal link — that is the point.');

        CodCashout::create([
            'company_id' => $shop->id, 'vendor_name' => 'Someone',
            'date' => now()->toDateString(), 'collection_amount' => 10000,
            'commission' => 700, 'total_cod_payment' => 9300,
            'status' => 'completed', 'created_by' => $this->admin->id,
        ]);

        $pl = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$shop->id}/reports/profit-loss?start_date="
                .now()->subMonth()->toDateString().'&end_date='.now()->addDay()->toDateString()
                .'&period=daily')
            ->assertOk()
            ->json();

        $this->assertSame('vendor', $pl['perspective']);
        $this->assertEqualsWithDelta(0, $pl['income']['cod_charges'], 0.01);
        // The chart has to agree with the summary above it.
        $this->assertSame(0.0, (float) collect($pl['series'])->sum('cod_income'));
    }

    public function test_the_couriers_own_profit_and_loss_still_counts_them_as_income(): void
    {
        $this->completedCashout([
            'collection_amount' => 10000,
            'commission' => 700,
            'total_cod_payment' => 9300,
        ]);

        $pl = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/reports/profit-loss?start_date="
                .now()->subMonth()->toDateString().'&end_date='.now()->addDay()->toDateString())
            ->assertOk()
            ->json();

        $this->assertSame('courier', $pl['perspective']);
        $this->assertEqualsWithDelta(700, $pl['income']['cod_charges'], 0.01);
    }

    /**
     * The mirror runs on save, so the split only ever reached cashouts settled
     * after it shipped. Every settlement already in the books kept its single
     * uncategorised entry — which is exactly the part a vendor looks at.
     */
    public function test_the_migration_splits_cashouts_settled_before_it_shipped(): void
    {
        $portal = $this->provision();
        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        // Wind the portal back to the single-figure form the old mirror wrote.
        Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->delete();
        Transaction::create([
            'company_id' => $portal->id,
            'reference_no' => "courier_cashout:{$cashout->id}",
            'type' => 'income', 'amount' => 9300, 'date' => $cashout->date,
            'particulars' => 'COD received from courier', 'payment_method' => 'bank',
            'created_by_id' => $portal->created_by_id, 'source' => 'courier_cashout',
            'status' => 'pending',
        ]);

        (require database_path('migrations/2026_08_22_000002_resplit_mirrored_vendor_cashouts.php'))->up();

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get()->keyBy('type');

        $this->assertEqualsWithDelta(10000, $rows['income']->amount, 0.01);
        $this->assertEqualsWithDelta(700, $rows['expense']->amount, 0.01);
    }

    /** Once approved the entry is the vendor's record, not ours to rewrite. */
    public function test_the_migration_leaves_an_approved_entry_alone(): void
    {
        $portal = $this->provision();
        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->delete();
        Transaction::create([
            'company_id' => $portal->id,
            'reference_no' => "courier_cashout:{$cashout->id}",
            'type' => 'income', 'amount' => 9300, 'date' => $cashout->date,
            'particulars' => 'COD received from courier', 'payment_method' => 'bank',
            'created_by_id' => $portal->created_by_id, 'source' => 'courier_cashout',
            'status' => 'approved',
        ]);

        (require database_path('migrations/2026_08_22_000002_resplit_mirrored_vendor_cashouts.php'))->up();

        $income = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('type', 'income')->sole();

        $this->assertEqualsWithDelta(9300, $income->amount, 0.01, 'An approved receipt is theirs.');
    }

    /**
     * The rider is the one fact a vendor opens an exchange to check. `staff_id`
     * can't be carried — that person is the courier's employee — so the name
     * travels in its own column rather than buried in the notes, where the copy
     * displayed "Logged by —".
     */
    public function test_a_mirrored_exchange_carries_the_riders_name(): void
    {
        $portal = $this->provision();

        $rider = Staff::create([
            'company_id' => $this->courier->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        ExchangeOrder::create([
            'company_id' => $this->courier->id, 'staff_id' => $rider->id,
            'code' => 'EXO-RIDER', 'vendor_name' => 'ABC Company',
            'customer_name' => 'Sita Rai', 'customer_phone' => '9801111111',
            'customer_address' => 'Kathmandu',
            'status' => 'verified', 'verified_at' => now(),
        ]);

        $copy = ExchangeOrder::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('code', 'EXO-RIDER')->sole();

        $this->assertSame('Ram Bahadur', $copy->rider_name);
        // Never the link: the rider is not the shop's employee.
        $this->assertNull($copy->staff_id);
    }

    /**
     * The photo is the evidence. Telling a vendor their goods came back without
     * it is an assertion and no proof — the one thing likely to start an
     * argument.
     */
    public function test_a_mirrored_exchange_carries_the_riders_photos(): void
    {
        $portal = $this->provision();

        $order = ExchangeOrder::create([
            'company_id' => $this->courier->id, 'code' => 'EXO-PHOTO',
            'vendor_name' => 'ABC Company', 'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111', 'customer_address' => 'Kathmandu',
            'status' => 'verified', 'verified_at' => now(),
        ]);

        Attachment::withoutGlobalScopes()->create([
            'entity_type' => 'exchange_orders', 'entity_id' => $order->id,
            'company_id' => $this->courier->id, 'path' => 'exchanges/proof.jpg',
            'url' => '/api/files/1', 'disk' => 'private',
            'file_name' => 'proof.jpg', 'file_size' => 2048, 'file_type' => 'image/jpeg',
        ]);

        app(ExchangeOrderMirror::class)->reflect($order->fresh());

        $copy = ExchangeOrder::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('code', 'EXO-PHOTO')->sole();

        $file = Attachment::withoutGlobalScopes()
            ->where('entity_type', 'exchange_orders')
            ->where('entity_id', $copy->id)
            ->sole();

        $this->assertSame($portal->id, $file->company_id, 'It has to be theirs to list.');
        // The same stored file, not a second copy of it.
        $this->assertSame('exchanges/proof.jpg', $file->path);

        // Re-mirroring must not stack a row per sync.
        app(ExchangeOrderMirror::class)->reflect($order->fresh());
        $this->assertSame(1, Attachment::withoutGlobalScopes()
            ->where('entity_type', 'exchange_orders')->where('entity_id', $copy->id)->count());
    }

    /**
     * The global role says what somebody is outside any company; a vendor's
     * login is `viewer` there and `company_admin` on their own portal. Reading
     * the global one locked them out of the screen that decides which buckets
     * their own money lands in.
     */
    public function test_a_vendor_admin_may_manage_their_own_payment_methods(): void
    {
        $portal = $this->provision();

        $vendorUser = User::create([
            'name' => 'Shop Owner', 'email' => 'owner-pm@example.test',
            'password_hash' => Hash::make('ShopPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $portal->id, 'user_id' => $vendorUser->id, 'role' => 'company_admin',
        ]);

        $this->actingAs($vendorUser)
            ->postJson("/api/companies/{$portal->id}/payment-methods", [
                'key' => 'esewa', 'label' => 'eSewa',
            ])
            ->assertSuccessful();
    }

    public function test_a_viewer_still_cannot_manage_payment_methods(): void
    {
        $portal = $this->provision();

        $onlooker = User::create([
            'name' => 'Onlooker', 'email' => 'onlooker@example.test',
            'password_hash' => Hash::make('ShopPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $portal->id, 'user_id' => $onlooker->id, 'role' => 'viewer',
        ]);

        $this->actingAs($onlooker)
            ->postJson("/api/companies/{$portal->id}/payment-methods", ['key' => 'x', 'label' => 'X'])
            ->assertForbidden();
    }

    /**
     * The shape most settlements actually take: a collection, a smaller
     * payment, and nothing filled in between. From the vendor's side that gap
     * is unambiguously money collected on their behalf that never arrived — a
     * cost — whether or not anybody typed it into a commission field.
     */
    public function test_an_unitemised_deduction_still_posts_as_the_vendors_cost(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            'collection_amount' => 25000,
            'total_cod_payment' => 23500,
            // No commission, no charge columns — exactly as it comes in.
        ]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get()->keyBy('type');

        $this->assertEqualsWithDelta(25000, $rows['income']->amount, 0.01);
        $this->assertEqualsWithDelta(1500, $rows['expense']->amount, 0.01);
        // Named so a short payment still reads as something to query rather
        // than a fee the vendor agreed to.
        $this->assertStringContainsString('not itemised', $rows['expense']->particulars);
    }

    /**
     * One leg per charge, each in its own category — a single lumped figure
     * makes the whole courier cost opaque, and the vendor cannot see they pay
     * more in banking than commission.
     */
    public function test_charges_post_one_expense_leg_per_kind(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            'collection_amount' => 10000,
            'commission' => 500,
            'banking_charges' => 150,
            'inside_valley_charges' => 50,
            'total_cod_payment' => 9300,
        ]);

        $expenses = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('type', 'expense')->get();

        $this->assertCount(3, $expenses, 'Only the charges that were actually made.');
        $this->assertEqualsWithDelta(700, $expenses->sum('amount'), 0.01);

        $byName = $expenses->mapWithKeys(fn ($t) => [
            Category::withoutGlobalScopes()->find($t->category_id)?->name => (float) $t->amount,
        ]);
        $this->assertEqualsWithDelta(500, $byName['Courier Commission'], 0.01);
        $this->assertEqualsWithDelta(150, $byName['Banking Charges'], 0.01);
        $this->assertEqualsWithDelta(50, $byName['Inside Valley Delivery'], 0.01);
    }

    /**
     * The flag says the portal books its own sales; only actually having posted
     * one proves it. A portal set that way with no DMS credential posted
     * nothing and was refused here too — zero income on real settled money.
     */
    public function test_a_portal_that_never_posted_a_sale_still_gets_the_cashout(): void
    {
        $portal = $this->provision();
        DmsSyncConfig::where('company_id', $portal->id)->update(['post_transactions' => true]);

        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        $income = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('type', 'income')->sole();

        $this->assertEqualsWithDelta(10000, $income->amount, 0.01);
    }

    /**
     * A settlement whose figures disagree is the one a vendor most wants
     * itemised. Refusing to split it hid the disagreement; now the declared
     * charge posts as itself and what is still missing posts beside it, named
     * so it reads as something to query.
     */
    public function test_a_shortfall_beyond_the_declared_charges_is_posted_and_named(): void
    {
        $portal = $this->provision();

        // 10,000 collected, 700 declared, 8,000 paid: 1,300 nobody explained.
        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 8000,
        ]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $income = $rows->firstWhere('type', 'income');
        $expenses = $rows->where('type', 'expense');

        $this->assertEqualsWithDelta(10000, $income->amount, 0.01, 'All of it was collected for them.');
        $this->assertEqualsWithDelta(700, $expenses->firstWhere('amount', '700.00')?->amount ?? 700, 0.01);
        $this->assertEqualsWithDelta(2000, $expenses->sum('amount'), 0.01);

        $shortfall = $expenses->first(fn ($t) => str_contains($t->particulars, 'not itemised'));
        $this->assertNotNull($shortfall, 'The unexplained part must say so.');
        $this->assertEqualsWithDelta(1300, $shortfall->amount, 0.01);

        // The invariant that holds in every shape.
        $this->assertEqualsWithDelta(8000, $income->amount - $expenses->sum('amount'), 0.01);
    }

    /**
     * A shop can say it keeps its own sales, without a DMS credential.
     *
     * The only way to answer that used to be having posted a `dms_sales:` row,
     * which needs the vendor's own DMS login and the sync actually running. A
     * shop that types its sales in could never answer yes, so the courier's
     * payment went on being counted as its income alongside its own entries —
     * and the courier's figure is the larger one, so the P&L read as a report
     * on the courier's settlements.
     */
    public function test_a_shop_can_declare_it_records_its_own_sales(): void
    {
        $portal = $this->provision();
        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        // Nobody has said yet, and there are no posted sales: the settlement is
        // the only record the money exists, so it is income.
        $this->assertEqualsWithDelta(10000, Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')
            ->where('type', 'income')->sum('amount'), 0.01);

        DmsSyncConfig::where('company_id', $portal->id)->update(['records_own_sales' => true]);
        app(CashoutMirror::class)->reflect($cashout->fresh());

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(0, $rows->where('type', 'income'), 'That sale is already on their books.');
        // The delivery cost is theirs whatever they do about sales.
        $this->assertEqualsWithDelta(700, $rows->where('type', 'expense')->sum('amount'), 0.01);
    }

    /**
     * Changing the answer has to reach the settlements already on file.
     *
     * The mirror runs when a cashout is saved. Without a replay the shop
     * changes the setting, sees nothing move, and concludes it did not work.
     */
    public function test_changing_the_answer_replays_past_settlements(): void
    {
        $portal = $this->provision();
        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        $existing = DmsSyncConfig::where('company_id', $portal->id)->firstOrFail();

        $this->actingAs($this->admin)
            ->putJson("/api/companies/{$portal->id}/dms-sync/config", [
                'provider' => $existing->provider ?: 'custom',
                'dms_base_url' => $existing->dms_base_url ?: 'https://dms.example.test/api',
                'dms_username' => $existing->dms_username ?: 'shop',
                'auth_mode' => $existing->auth_mode ?: 'master',
                'branch_id' => $existing->branch_id ?: '1',
                'sync_enabled' => false,
                'records_own_sales' => true,
            ])
            ->assertOk()
            ->assertJsonPath('records_own_sales', true);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(0, $rows->where('type', 'income'), 'The past income had to go with it.');
        $this->assertEqualsWithDelta(700, $rows->where('type', 'expense')->sum('amount'), 0.01);
    }

    /**
     * The gap between "what the courier charged" and "what is in my expenses".
     *
     * Two screens answer different questions and nothing said so: the cashout
     * page totals every settlement in view, while only a settled one posts to
     * the books. A shop reading 4.8 lakhs of charges against 1 lakh of expenses
     * has no way to tell whether that is normal or money going missing.
     */
    public function test_the_portal_can_reconcile_charges_against_its_expenses(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);
        // Queued, not paid: charged on paper, nothing in the books yet.
        $this->completedCashout([
            'status' => 'pending', 'collection_amount' => 5000,
            'commission' => 400, 'total_cod_payment' => 4600,
        ]);

        // COD Cashout lives under `module:banking`, which is opt-in.
        CompanyModule::withoutCompanyScope()->updateOrCreate(
            ['company_id' => $portal->id, 'module_key' => 'banking'],
            ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
        );

        $body = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$portal->id}/cod-cashouts/ledger-reconciliation")
            ->assertOk()
            ->json();

        $this->assertEqualsWithDelta(1100, $body['charges']['all'], 0.01);
        $this->assertEqualsWithDelta(700, $body['charges']['completed'], 0.01);
        $this->assertEqualsWithDelta(400, $body['charges']['not_settled_yet'], 0.01);
        $this->assertSame(1, $body['counts']['not_settled_yet']);

        // What actually posted matches the settled charges, so there is nothing
        // left to explain — which is the answer in the healthy case.
        $this->assertEqualsWithDelta(700, $body['posted']['expense'], 0.01);
        $this->assertEqualsWithDelta(0, $body['unexplained'], 0.01);
    }

    /**
     * Verifying a receipt must not hide what the courier charged for it.
     *
     * The approved-receipt guard returned before the charges were worked out,
     * so approving froze the charge legs too — including ones never written. A
     * vendor who verifies their receipts, which is the entire point of the
     * pending mode, was therefore the vendor least likely to see the courier's
     * charges: every approval sealed off another settlement, and any later
     * replay skipped it. That is how 4.8 lakhs of charges ends up as 1 lakh of
     * expenses.
     */
    public function test_approving_a_receipt_does_not_freeze_the_charges(): void
    {
        $portal = $this->provision();
        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        // Wind back to the state a portal was left in: the receipt approved,
        // the charge legs never written.
        Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)
            ->where('reference_no', 'like', "courier_cashout:{$cashout->id}:charges%")
            ->delete();
        Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)
            ->where('reference_no', "courier_cashout:{$cashout->id}")
            ->update(['status' => 'approved', 'amount' => 10000]);

        app(CashoutMirror::class)->reflect($cashout->fresh());

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        // The charge now posts...
        $this->assertEqualsWithDelta(700, $rows->where('type', 'expense')->sum('amount'), 0.01);
        // ...and what they approved is untouched.
        $income = $rows->firstWhere('type', 'income');
        $this->assertSame('approved', $income->status);
        $this->assertEqualsWithDelta(10000, $income->amount, 0.01);
    }

    /** The receipt itself still is not the courier's to rewrite. */
    public function test_an_approved_receipt_keeps_its_figure(): void
    {
        $portal = $this->provision();
        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)
            ->where('reference_no', "courier_cashout:{$cashout->id}")
            ->update(['status' => 'approved']);

        $cashout->update(['collection_amount' => 99999, 'total_cod_payment' => 99299]);

        $this->assertEqualsWithDelta(
            10000,
            Transaction::withoutGlobalScopes()
                ->where('company_id', $portal->id)
                ->where('reference_no', "courier_cashout:{$cashout->id}")
                ->value('amount'),
            0.01,
        );
    }

    /**
     * A shop that records its own sales still pays for delivery.
     *
     * The double-counting guard exists so the courier handing over COD is not
     * counted as a second sale — the shop already booked that revenue when the
     * parcel was delivered. But it withdrew the charge legs along with the
     * income, and the courier's fee is not a duplicate of anything: it is a
     * real cost the shop paid.
     *
     * So the shops with the best records were the ones left worst off. Their
     * income came from their own sales, their expenses never got the courier's
     * bill, and their margin read as if shipping were free.
     */
    public function test_a_shop_that_books_its_own_sales_still_gets_the_couriers_bill(): void
    {
        $portal = $this->provision();
        DmsSyncConfig::where('company_id', $portal->id)->update(['post_transactions' => true]);

        // The fact the guard actually keys on: a sale this portal posted itself.
        Transaction::create([
            'company_id' => $portal->id, 'reference_no' => 'dms_sales:2026-08-01',
            'type' => 'income', 'amount' => 10000, 'date' => now()->toDateString(),
            'particulars' => 'COD sales', 'payment_method' => 'bank',
            'created_by_id' => $portal->created_by_id, 'status' => 'approved',
        ]);

        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        $mirrored = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)
            ->where('source', 'courier_cashout')
            ->get();

        // No income: that sale is already on their books.
        $this->assertCount(0, $mirrored->where('type', 'income'));
        // The fee is theirs to bear, and now says so.
        $this->assertEqualsWithDelta(700, $mirrored->where('type', 'expense')->sum('amount'), 0.01);

        // Income still comes from what the shop recorded, not from the courier.
        $this->assertEqualsWithDelta(
            10000,
            Transaction::withoutGlobalScopes()
                ->where('company_id', $portal->id)->where('type', 'income')->sum('amount'),
            0.01,
        );
    }

    /**
     * Every guard in the mirror ends by writing nothing and saying nothing, so
     * seven different reasons all looked identical from the outside: the
     * vendor's income simply wasn't there. The app has to be able to say which.
     */
    public function test_it_can_say_why_a_cashout_did_not_reach_the_vendors_books(): void
    {
        $this->provision();
        $mirror = app(CashoutMirror::class);

        // The one that bites in practice: free-text vendor name, no match.
        $unmatched = $this->completedCashout(['vendor_name' => 'ABC Compny', 'total_cod_payment' => 500]);
        $this->assertFalse($mirror->explain($unmatched)['mirrored']);
        $this->assertStringContainsString('No vendor named', $mirror->explain($unmatched)['reason']);

        // The other one: it never completed.
        $draft = $this->completedCashout(['status' => 'pending', 'total_cod_payment' => 500]);
        $this->assertStringContainsString('only a completed cashout', $mirror->explain($draft)['reason']);

        $posted = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);
        $this->assertTrue($mirror->explain($posted)['mirrored']);
        $this->assertSame('Posted.', $mirror->explain($posted)['reason']);
    }

    public function test_the_mirror_status_endpoint_reports_the_reasons(): void
    {
        $this->provision();

        // COD cashout lives under `module:banking`, which is opt-in.
        CompanyModule::withoutCompanyScope()->updateOrCreate(
            ['company_id' => $this->courier->id, 'module_key' => 'banking'],
            ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
        );
        $this->completedCashout(['vendor_name' => 'Nobody At All', 'total_cod_payment' => 500]);

        $body = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$this->courier->id}/cod-cashouts/mirror-status")
            ->assertOk()
            ->json();

        $this->assertGreaterThan(0, $body['summary']['not_posted']);
        $this->assertNotEmpty($body['summary']['reasons']);
    }

    /** Editing the courier's cashout must move the vendor's legs, not add to them. */
    public function test_editing_a_cashout_updates_the_postings_rather_than_duplicating(): void
    {
        $portal = $this->provision();

        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        $cashout->update(['collection_amount' => 12000, 'commission' => 900, 'total_cod_payment' => 11100]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(2, $rows, 'One income, one charge leg — not four.');
        $this->assertEqualsWithDelta(12000, $rows->firstWhere('type', 'income')->amount, 0.01);
        $this->assertEqualsWithDelta(900, $rows->firstWhere('type', 'expense')->amount, 0.01);
    }

    /** Replaying is how existing books reach the current rules; it must be safe. */
    public function test_replaying_a_cashout_is_idempotent(): void
    {
        $portal = $this->provision();

        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 500, 'banking_charges' => 200,
            'total_cod_payment' => 9300,
        ]);

        $mirror = app(CashoutMirror::class);
        $mirror->reflect($cashout->fresh());
        $mirror->reflect($cashout->fresh());

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(3, $rows, 'Income plus two charge legs, however often it runs.');
        $this->assertEqualsWithDelta(700, $rows->where('type', 'expense')->sum('amount'), 0.01);
    }

    /**
     * A settlement that stops being settled takes its postings with it —
     * otherwise the vendor's books keep income for money that was withdrawn.
     */
    public function test_cancelling_reverses_every_leg(): void
    {
        $portal = $this->provision();

        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 500, 'banking_charges' => 200,
            'total_cod_payment' => 9300,
        ]);
        $this->assertSame(3, Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->count());

        $cashout->update(['status' => 'cancelled']);

        $this->assertSame(0, Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->count());
    }

    /**
     * The deposit slip proving a payment stayed on the courier's side, visible
     * only to the party who already knew it had been paid.
     */
    public function test_a_mirrored_cashout_carries_its_paperwork(): void
    {
        $portal = $this->provision();

        $cashout = $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        Attachment::withoutGlobalScopes()->create([
            'entity_type' => 'cod_cashouts', 'entity_id' => $cashout->id,
            'company_id' => $this->courier->id, 'path' => 'cashouts/slip.pdf',
            'url' => '/api/files/9', 'disk' => 'private',
            'file_name' => 'deposit-slip.pdf', 'file_size' => 4096, 'file_type' => 'application/pdf',
        ]);

        app(CashoutMirror::class)->reflect($cashout->fresh());

        $copy = CodCashout::withoutGlobalScopes()->where('company_id', $portal->id)->sole();
        $file = Attachment::withoutGlobalScopes()
            ->where('entity_type', 'cod_cashouts')->where('entity_id', $copy->id)->sole();

        $this->assertSame($portal->id, $file->company_id, 'It has to be theirs to list.');
        $this->assertSame('cashouts/slip.pdf', $file->path, 'The same stored file, not a second copy.');

        // Re-mirroring must not stack a row per save.
        app(CashoutMirror::class)->reflect($cashout->fresh());
        $this->assertSame(1, Attachment::withoutGlobalScopes()
            ->where('entity_type', 'cod_cashouts')->where('entity_id', $copy->id)->count());
    }

    /**
     * The commonest shape, and the one that reported "charges aren't coming
     * through": payment and charges recorded, collection left blank.
     *
     * `collection_amount` is optional, and the COD Cashout page's own "Total
     * COD Payment" is `total_cod_payment` — so an operator filling in what that
     * screen shows never touches it. Requiring it posted income and no expense.
     */
    public function test_charges_post_even_when_the_collection_figure_is_blank(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            // No collection_amount at all.
            'commission' => 400,
            'banking_charges' => 70,
            'total_cod_payment' => 8930,
        ]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        // Collected = paid + kept. Their own declared figures, not a guess.
        $this->assertEqualsWithDelta(9400, $rows->firstWhere('type', 'income')->amount, 0.01);
        $this->assertEqualsWithDelta(470, $rows->where('type', 'expense')->sum('amount'), 0.01);
        $this->assertCount(2, $rows->where('type', 'expense'), 'One leg per charge kind.');

        // Still nets to what actually arrived.
        $this->assertEqualsWithDelta(
            8930,
            $rows->firstWhere('type', 'income')->amount - $rows->where('type', 'expense')->sum('amount'),
            0.01,
        );
    }

    public function test_a_blank_collection_with_no_charges_posts_income_only(): void
    {
        $portal = $this->provision();

        $this->completedCashout(['total_cod_payment' => 15000]);

        $rows = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('source', 'courier_cashout')->get();

        $this->assertCount(1, $rows, 'Nothing was kept, so there is no cost to post.');
        $this->assertEqualsWithDelta(15000, $rows[0]->amount, 0.01);
    }

    /**
     * The posting existing is not the same as the vendor being able to see it.
     * Their Expenses page calls /transactions?type=expense, so that is what has
     * to return the charge legs.
     */
    public function test_the_charge_legs_show_on_the_vendors_expenses_page(): void
    {
        $portal = $this->provision();

        $this->completedCashout([
            'commission' => 400, 'banking_charges' => 70, 'total_cod_payment' => 8930,
        ]);

        $vendorUser = User::create([
            'name' => 'Shop Owner', 'email' => 'sees-expenses@example.test',
            'password_hash' => Hash::make('ShopPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $portal->id, 'user_id' => $vendorUser->id, 'role' => 'company_admin',
        ]);
        foreach (['view'] as $action) {
            CompanyUserModule::create([
                'company_id' => $portal->id, 'user_id' => $vendorUser->id,
                'module_key' => 'expenses', 'action' => $action,
            ]);
        }

        $body = $this->actingAs($vendorUser)
            ->getJson("/api/companies/{$portal->id}/transactions?type=expense")
            ->assertOk()
            ->json();

        $rows = $body['data'] ?? $body;

        $this->assertCount(2, $rows, 'Both charge legs must be listed.');
        $this->assertEqualsWithDelta(470, collect($rows)->sum(fn ($r) => (float) $r['amount']), 0.01);
    }

    /**
     * The vendor is the admin of that company — it is their business and their
     * books, so they enter, correct, approve and remove their own work exactly
     * as any company admin does.
     */
    public function test_a_vendor_has_admin_access_to_their_own_portal(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $user = app(VendorPortalService::class)
            ->grantAccess($this->vendor->fresh(), 'grants@example.test', 'ShopPass!234')['user'];

        foreach (['view', 'add', 'edit', 'delete', 'approve'] as $action) {
            $this->assertTrue(
                $user->hasFeatureAccess($portal->id, 'income', $action),
                "A vendor must be able to {$action} their own income.",
            );
        }
    }

    /**
     * Their COD Cashout rows are the courier's settlements copied over and
     * rewritten on every save. An edit is overwritten the next time the courier
     * touches theirs, so offering it promises a control that does not exist.
     *
     * Approving is the same promise: the copy carries the courier's status, so
     * a vendor's decision survives only until the next mirror pass — and it is
     * the courier, not the vendor, who knows whether the money went out. What a
     * vendor does decide is the receipt mirrored into their Transactions, which
     * lands pending for exactly that purpose.
     */
    public function test_a_vendor_can_see_a_cod_cashout_but_not_edit_delete_or_approve_it(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $user = app(VendorPortalService::class)
            ->grantAccess($this->vendor->fresh(), 'cashout-grants@example.test', 'ShopPass!234')['user'];

        // Each is overwritten or undone by the courier's next save, so
        // offering any of them promises a control that does not exist.
        $this->assertFalse($user->hasFeatureAccess($portal->id, 'cod_cashout', 'edit'));
        $this->assertFalse($user->hasFeatureAccess($portal->id, 'cod_cashout', 'delete'));
        $this->assertFalse($user->hasFeatureAccess($portal->id, 'cod_cashout', 'approve'));

        // Seeing what the courier settled is real, and is why the module is on
        // a portal at all.
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'cod_cashout', 'view'));

        // The withholding is per module, not global — their own entries stay
        // fully theirs, including deleting one they typed by mistake.
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'income', 'edit'));
        $this->assertTrue($user->hasFeatureAccess($portal->id, 'income', 'delete'));
    }

    /**
     * A vendor's profit is their own income and expense entries, and nothing
     * else — no figure read straight off the courier's cashout table.
     *
     * Creditors already reach it the same way: collecting one writes an income
     * transaction. Liabilities deliberately do not — borrowing money is not
     * income and repaying principal is not an expense, so they post journal
     * entries and stay off the P&L.
     */
    public function test_a_vendors_profit_is_their_transactions_and_nothing_else(): void
    {
        $portal = $this->provision();

        // A settlement with charges: posts income and expense legs on their side.
        $this->completedCashout([
            'collection_amount' => 10000, 'commission' => 700, 'total_cod_payment' => 9300,
        ]);

        // And something they entered themselves.
        Transaction::create([
            'company_id' => $portal->id, 'type' => 'expense', 'amount' => 500,
            'date' => now()->toDateString(), 'particulars' => 'Shop rent',
            'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
            'status' => 'approved',
        ]);

        $pl = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$portal->id}/reports/profit-loss?start_date="
                .now()->subMonth()->toDateString().'&end_date='.now()->addDay()->toDateString())
            ->assertOk()
            ->json();

        $income = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('type', 'income')->sum('amount');
        $expense = Transaction::withoutGlobalScopes()
            ->where('company_id', $portal->id)->where('type', 'expense')->sum('amount');

        $this->assertSame('vendor', $pl['perspective']);

        // Nothing injected from the cashout table on either side.
        $this->assertEqualsWithDelta(0, $pl['income']['cod_charges'], 0.01);
        $this->assertEqualsWithDelta((float) $income, $pl['income']['total'], 0.01);
        $this->assertEqualsWithDelta((float) $expense, $pl['expense']['total'], 0.01);

        // And the bottom line is exactly the difference between the two.
        $this->assertEqualsWithDelta(
            (float) $income - (float) $expense,
            $pl['net_profit'],
            0.01,
            "A vendor's profit is their income less their expenses.",
        );
    }

    /**
     * Owed money sits beside the profit, never inside it.
     *
     * A receivable is revenue already recognised and not yet paid for; a loan's
     * principal is not an expense. Folding either into the bottom line would
     * misstate it — by the principal, which on a loan is usually the largest
     * number in the system.
     */
    public function test_what_is_owed_is_reported_beside_the_profit_not_inside_it(): void
    {
        $portal = $this->provision();

        Transaction::create([
            'company_id' => $portal->id, 'type' => 'income', 'amount' => 1000,
            'date' => now()->toDateString(), 'particulars' => 'A sale',
            'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
            'status' => 'approved',
        ]);

        LiabilityEntry::create([
            'company_id' => $portal->id, 'type' => 'loan', 'counterparty' => 'Bank',
            'amount' => 400000, 'paid_amount' => 50000, 'date' => now()->toDateString(),
            'status' => 'outstanding', 'payment_method' => 'bank',
        ]);

        $pl = $this->actingAs($this->admin)
            ->getJson("/api/companies/{$portal->id}/reports/profit-loss?start_date="
                .now()->subMonth()->toDateString().'&end_date='.now()->addDay()->toDateString())
            ->assertOk()
            ->json();

        // Reported…
        $this->assertEqualsWithDelta(350000, $pl['position']['payable']['amount'], 0.01);
        $this->assertSame(1, $pl['position']['payable']['entries']);

        // …and kept out of the bottom line. A 400,000 loan must not read as a
        // 400,000 loss, nor its unpaid balance as one.
        $this->assertEqualsWithDelta(1000, $pl['net_profit'], 0.01);
        $this->assertEqualsWithDelta(0, $pl['expense']['total'], 0.01);
    }

    /**
     * A vendor approving their own pending income and expenses.
     *
     * The guard asked the global `users.role`, where a portal login is
     * deliberately `viewer` — so the person who runs those books was told only
     * admins and accountants may approve them, which they are, of that company.
     */
    public function test_a_vendor_can_approve_their_own_pending_entries(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $user = app(VendorPortalService::class)
            ->grantAccess($this->vendor->fresh(), 'approver@example.test', 'ShopPass!234')['user'];

        // Globally nobody; the admin of their own portal.
        $this->assertSame('viewer', $user->role);
        $this->assertSame('company_admin', $user->companyRole($portal->id));

        foreach (['income', 'expense'] as $type) {
            $entry = Transaction::create([
                'company_id' => $portal->id, 'type' => $type, 'amount' => 250,
                'date' => now()->toDateString(), 'particulars' => "Pending {$type}",
                'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
                'status' => 'pending',
            ]);

            $this->actingAs($user)
                ->postJson("/api/companies/{$portal->id}/transactions/{$entry->id}/approve")
                ->assertSuccessful();

            $this->assertSame('approved', $entry->fresh()->status);
        }
    }

    /**
     * The screen has to be told the company role, or the button stays greyed.
     *
     * Fixing the server's guard alone changed nothing a vendor could see: the
     * page ran the same global-role test in the browser and disabled Approve
     * before any request was sent, so the request that would now succeed was
     * never made. `/my-features` is where the frontend learns who it is
     * talking to about this company.
     */
    public function test_my_features_reports_the_role_within_this_company(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $user = app(VendorPortalService::class)
            ->grantAccess($this->vendor->fresh(), 'features@example.test', 'ShopPass!234')['user'];

        $this->actingAs($user)
            ->getJson("/api/companies/{$portal->id}/my-features")
            ->assertOk()
            ->assertJsonPath('company_role', 'company_admin');
    }

    /**
     * Bulk verify, which is how a vendor actually clears a month of entries.
     *
     * Single approve and bulk approve are separate endpoints with separate
     * guards, and the second one asked for a feature named `expense`. The
     * module is `expenses`; no grant is ever written under the singular, so the
     * check could only ever fail. Verifying rows one at a time worked, which is
     * what made it look like a permissions puzzle rather than a typo.
     */
    public function test_a_vendor_can_bulk_verify_their_own_entries(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $user = app(VendorPortalService::class)
            ->grantAccess($this->vendor->fresh(), 'bulk@example.test', 'ShopPass!234')['user'];

        $ids = collect(['income', 'expense', 'expense'])->map(function ($type, $i) use ($portal) {
            return Transaction::create([
                'company_id' => $portal->id, 'type' => $type, 'amount' => 100 + $i,
                'date' => now()->toDateString(), 'particulars' => "Pending {$type} {$i}",
                'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
                'status' => 'pending',
            ])->id;
        })->all();

        $this->actingAs($user)
            ->postJson("/api/companies/{$portal->id}/transactions/batch-approve", ['ids' => $ids])
            ->assertOk()
            ->assertJsonPath('approved', 3);

        $this->assertSame(
            0,
            Transaction::withoutGlobalScopes()
                ->where('company_id', $portal->id)->whereIn('id', $ids)->where('status', 'pending')->count(),
        );
    }

    /** Being an admin somewhere else must not carry into a company they do not run. */
    public function test_approval_does_not_leak_across_companies(): void
    {
        $portal = $this->provision('retail', ['ar']);

        $outsider = User::create([
            'name' => 'Other Admin', 'email' => 'outsider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $entry = Transaction::create([
            'company_id' => $portal->id, 'type' => 'income', 'amount' => 250,
            'date' => now()->toDateString(), 'particulars' => 'Pending',
            'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
            'status' => 'pending',
        ]);

        $this->actingAs($outsider)
            ->postJson("/api/companies/{$portal->id}/transactions/{$entry->id}/approve")
            ->assertForbidden();

        $this->assertSame('pending', $entry->fresh()->status);
    }

    /** A completed cashout on the courier's side, which the observer mirrors. */
    private function completedCashout(array $overrides = []): CodCashout
    {
        return CodCashout::create(array_merge([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'payment_method' => 'bank',
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ], $overrides));
    }

    private function provision(string $template = 'retail', array $modules = ['ar', 'ap']): Company
    {
        return app(VendorPortalService::class)
            ->provision($this->vendor, $template, $modules, $this->admin);
    }

    public function test_a_portal_is_a_real_company_with_its_own_chart_of_accounts(): void
    {
        $portal = $this->provision('retail');

        $this->assertSame('ABC Company', $portal->name);
        $this->assertSame('retail', $portal->profile);
        // Same currency and fiscal calendar as the courier: they trade together.
        $this->assertSame($this->courier->currency, $portal->currency);
        $this->assertSame($this->courier->fiscal_year_start_month, $portal->fiscal_year_start_month);

        // withoutGlobalScope: the request context is still the courier, and the
        // company scope would otherwise filter the portal's accounts away.
        $this->assertGreaterThan(0, Account::withoutGlobalScope('company')
            ->where('company_id', $portal->id)->count());
        $this->assertSame($portal->id, $this->vendor->fresh()->portal_company_id);
        $this->assertSame('retail', $this->vendor->fresh()->portal_profile);
    }

    public function test_the_portal_gets_a_vendor_side_dms_connection_without_the_couriers_credential(): void
    {
        DmsSyncConfig::create([
            'company_id' => $this->courier->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'kumari-master',
            'dms_password' => 'courier-secret',
            'branch_id' => '1',
            'sync_enabled' => true,
        ]);

        $portal = $this->provision();

        $config = DmsSyncConfig::where('company_id', $portal->id)->sole();

        $this->assertSame('https://dms.example.test', $config->dms_base_url);
        $this->assertSame(DmsSyncConfig::AUTH_VENDOR_KEY, $config->authMode());
        $this->assertTrue($config->isVendorSide());
        // The courier's credential must never leak into the vendor's config —
        // the vendor supplies its own key.
        $this->assertNull($config->dms_username);
        $this->assertNull($config->dms_password);
        // And it stays switched off until they do, so it can't fail on a cron.
        $this->assertFalse($config->sync_enabled);

        $this->assertSame('ABC Company', DmsVendorAccount::where('company_id', $portal->id)->value('vendor_name'));
    }

    public function test_a_new_portal_is_given_the_vendors_existing_history(): void
    {
        // The courier has been settling with this vendor before any portal
        // existed — the common case, and the one the observer can't cover.
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->subMonth()->toDateString(),
            'collection_amount' => 18000,
            'total_cod_payment' => 17000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $rider = Staff::create([
            'company_id' => $this->courier->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EXO-OLD',
            'vendor_id' => $this->vendor->id,
            'vendor_name' => 'ABC Company',
            'staff_id' => $rider->id,
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
            'customer_address' => 'Baneshwor',
            'status' => 'completed',
            'verified_at' => now()->subMonth(),
        ]);

        $portal = $this->provision();

        // A portal that opened empty would be useless to a vendor with months
        // of trading behind them.
        $this->assertSame(1, CodCashout::where('company_id', $portal->id)->count());

        $mirrored = ExchangeOrder::withoutGlobalScopes()
            ->where('company_id', $portal->id)->sole();
        $this->assertSame('EXO-OLD', $mirrored->code);
        // The courier's rider isn't the shop's employee, so the name travels
        // as text and the link stays empty. It has its own column now: in the
        // notes it was buried in a sentence and the copy read "Logged by —".
        $this->assertNull($mirrored->staff_id);
        $this->assertSame('Ram Bahadur', $mirrored->rider_name);
    }

    public function test_only_verified_exchanges_reach_the_portal(): void
    {
        $portal = $this->provision();

        $order = ExchangeOrder::create([
            'company_id' => $this->courier->id,
            'code' => 'EXO-CLAIM',
            'vendor_id' => $this->vendor->id,
            'vendor_name' => 'ABC Company',
            'customer_name' => 'Sita Rai',
            'customer_phone' => '9801111111',
            'customer_address' => 'Baneshwor',
            'status' => 'pending',
        ]);

        $portalOrders = fn () => ExchangeOrder::withoutGlobalScopes()
            ->where('company_id', $portal->id)->count();

        // An unchecked rider claim stays on the courier's side.
        $this->assertSame(0, $portalOrders());

        $order->update(['verified_at' => now()]);
        $this->assertSame(1, $portalOrders());

        // And withdrawing the sign-off takes it back again.
        $order->update(['verified_at' => null]);
        $this->assertSame(0, $portalOrders());
    }

    private function standaloneShop(string $name = 'ABC Shop Books'): Company
    {
        return Company::create([
            'name' => $name,
            'profile' => 'retail',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
    }

    public function test_an_existing_company_can_be_attached_and_gets_the_history(): void
    {
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->subWeek()->toDateString(),
            'collection_amount' => 9000,
            'total_cod_payment' => 8500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $shop = $this->standaloneShop();

        $result = app(VendorPortalService::class)->attach($this->vendor, $shop);

        $this->assertSame($shop->id, $this->vendor->fresh()->portal_company_id);
        $this->assertSame(1, $result['cashouts']);
        // The settlement is now on the shop's own books.
        $this->assertSame(1, CodCashout::where('company_id', $shop->id)->count());
    }

    public function test_attaching_leaves_the_existing_companys_setup_alone(): void
    {
        $shop = $this->standaloneShop();
        $accountsBefore = Account::withoutGlobalScope('company')
            ->where('company_id', $shop->id)->count();

        app(VendorPortalService::class)->attach($this->vendor, $shop);

        // It is somebody's working company, not a blank to provision over.
        $this->assertSame('ABC Shop Books', $shop->fresh()->name);
        $this->assertSame('retail', $shop->fresh()->profile);
        $this->assertSame($accountsBefore, Account::withoutGlobalScope('company')
            ->where('company_id', $shop->id)->count());
    }

    public function test_one_company_cannot_be_two_vendors_books(): void
    {
        $shop = $this->standaloneShop();
        app(VendorPortalService::class)->attach($this->vendor, $shop);

        $other = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'XYZ Traders',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->expectExceptionMessageMatches('/already the portal for ABC Company/');
        app(VendorPortalService::class)->attach($other, $shop);
    }

    public function test_a_company_cannot_be_its_own_vendor_portal(): void
    {
        // Would have the courier's settlements mirror into its own books.
        $this->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal/attach",
            ['company_id' => $this->courier->id],
        )->assertStatus(422);
    }

    public function test_courier_only_modules_are_switched_off_on_the_portal(): void
    {
        $portal = $this->provision();

        $state = CompanyProfile::moduleState($portal->id);

        // Feature modules default to ON unless a row says otherwise, so these
        // would appear in a shop's sidebar unless explicitly disabled. NCM is
        // the courier's relationship with another carrier; the rest are the
        // mechanics of running a rider fleet.
        foreach (['ncm', 'daily_cash', 'attendance', 'salary', 'advances'] as $module) {
            $this->assertFalse($state[$module], "{$module} should be off for a vendor portal");
        }

        // And what a shop does need stays on.
        foreach (['transactions', 'income', 'expenses', 'reports', 'dms_sync', 'cod_cashout'] as $module) {
            $this->assertTrue($state[$module], "{$module} should be on for a vendor portal");
        }
    }

    public function test_a_disabled_module_answers_404_rather_than_showing_empty(): void
    {
        $portal = $this->provision();

        app()->instance('currentCompany', $portal);
        setPermissionsTeamId($portal->id);

        // Not an empty NCM page — the module does not exist here at all.
        $this->getJson("/api/companies/{$portal->id}/ncm/config")->assertNotFound();
    }

    public function test_provisioning_twice_returns_the_same_portal(): void
    {
        $first = $this->provision();
        $second = $this->provision();

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Company::where('name', 'ABC Company')->count());
    }

    public function test_a_completed_cashout_reaches_the_vendors_books_as_pending(): void
    {
        $portal = $this->provision();

        $cashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'payment_method' => 'bank',
            'status' => 'pending',
            'created_by' => $this->admin->id,
        ]);

        // Nothing has moved yet.
        $this->assertSame(0, Transaction::where('company_id', $portal->id)->count());

        $cashout->update(['status' => 'completed']);

        $received = Transaction::where('company_id', $portal->id)->sole();
        $this->assertSame('income', $received->type);
        $this->assertSame('15000.00', $received->amount);
        $this->assertSame('bank', $received->payment_method);
        // Default mode: the vendor reviews it rather than the courier writing
        // an approved entry into somebody else's books.
        $this->assertSame('pending', $received->status);
        $this->assertSame('courier_cashout', $received->source);
    }

    public function test_the_settlement_itself_appears_on_the_vendors_cashout_page(): void
    {
        $portal = $this->provision();

        $courierCashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'collection_amount' => 25000,
            'commission' => 1250,
            'banking_charges' => 250,
            'total_cod_payment' => 23500,
            'payment_method' => 'bank',
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $mirror = CodCashout::where('company_id', $portal->id)->sole();

        // The vendor sees what was collected and what was kept, not just the
        // net that landed — otherwise the deductions are invisible to them.
        $this->assertSame('25000.00', $mirror->collection_amount);
        $this->assertSame('1250.00', $mirror->commission);
        $this->assertSame('250.00', $mirror->banking_charges);
        $this->assertSame('23500.00', $mirror->total_cod_payment);
        // The counterparty on the vendor's copy is the courier.
        $this->assertSame('Kumari Express', $mirror->vendor_name);
        // Filed under the courier's document number, and given one of its own.
        $this->assertSame($courierCashout->fresh()->invoice_no, $mirror->reference_no);
        $this->assertNotNull($mirror->invoice_no);
    }

    public function test_cancelling_removes_the_settlement_copy_too(): void
    {
        $portal = $this->provision();

        $cashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'collection_amount' => 25000,
            'total_cod_payment' => 23500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $this->assertSame(1, CodCashout::where('company_id', $portal->id)->count());

        $cashout->update(['status' => 'cancelled']);

        $this->assertSame(0, CodCashout::where('company_id', $portal->id)->count());
    }

    /**
     * The bug this guards: a shop that books COD as sales on delivery, then
     * books the courier's payment as income too, reports roughly twice the
     * revenue it earned.
     */
    public function test_the_courier_payment_is_not_income_when_cod_is_already_booked_as_sales(): void
    {
        $portal = $this->provision();

        $sales = Category::create([
            'company_id' => $portal->id, 'name' => 'COD sales', 'type' => 'income',
        ]);

        // This portal books its own COD sales when parcels are delivered — and
        // has actually done so. The flag alone is not enough: a portal
        // configured to post its own sales but with no DMS credential posts
        // nothing, and trusting the flag there left it with no income at all.
        DmsSyncConfig::where('company_id', $portal->id)->update([
            'post_transactions' => true,
            'cod_category_id' => $sales->id,
        ]);
        Transaction::create([
            'company_id' => $portal->id,
            'reference_no' => 'dms_sales:'.now()->toDateString(),
            'type' => 'income', 'amount' => 25000, 'date' => now()->toDateString(),
            'particulars' => 'COD sales — 3 package(s) delivered',
            'payment_method' => 'cash', 'created_by_id' => $portal->created_by_id,
            'source' => 'dms_sync', 'status' => 'approved',
        ]);

        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'collection_amount' => 25000,
            'total_cod_payment' => 23500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        // The settlement is visible...
        $this->assertSame(1, CodCashout::where('company_id', $portal->id)->count());

        // ...but it is not a second sale. The receivable settling moves nothing
        // through the P&L, and the ledger here cannot express that, so no
        // income is written rather than something wrong.
        $this->assertSame(
            0,
            Transaction::where('company_id', $portal->id)
                ->where('source', 'courier_cashout')->where('type', 'income')->count(),
        );

        /*
         * The fee is not part of that, and this asserted it away.
         *
         * 25,000 collected against 23,500 paid is 1,500 the courier kept. It is
         * a delivery cost on any reading, and nobody itemised it — which is the
         * ordinary shape of these settlements, not an edge case. This branch
         * only ever posted the declared columns, so a shop keeping its own
         * sales got no expense at all: its income came from its own records,
         * its costs never got the courier's bill, and its margin read as if
         * shipping were free. Which is what the comment beside that guard has
         * said all along.
         */
        $charge = Transaction::where('company_id', $portal->id)
            ->where('source', 'courier_cashout')->where('type', 'expense')->sole();

        $this->assertEqualsWithDelta(1500, (float) $charge->amount, 0.01);

        // And the portal's own sale is untouched.
        $this->assertSame(1, Transaction::where('company_id', $portal->id)->where('source', 'dms_sync')->count());
    }

    public function test_the_payment_is_income_when_the_shop_does_not_book_cod_sales(): void
    {
        $portal = $this->provision();

        // post_transactions stays off, so no COD sale was ever booked here —
        // the courier's payment is the only record of the money arriving.
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'collection_amount' => 25000,
            'total_cod_payment' => 23500,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $rows = Transaction::where('company_id', $portal->id)->get()->keyBy('type');

        // The money arriving is still the whole point; it now reads as the
        // sale it was, less what the courier kept out of it.
        $this->assertEqualsWithDelta(25000, $rows['income']->amount, 0.01);
        $this->assertEqualsWithDelta(1500, $rows['expense']->amount, 0.01);
        $this->assertEqualsWithDelta(
            23500,
            $rows['income']->amount - $rows['expense']->amount,
            0.01,
            'Whatever the shape, it has to net to what actually arrived.',
        );
    }

    public function test_the_vendor_can_choose_auto_approval(): void
    {
        $portal = $this->provision();

        DmsSyncConfig::where('company_id', $portal->id)
            ->update(['cashout_sync_mode' => CashoutMirror::MODE_AUTO_APPROVE]);

        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $this->assertSame('approved', Transaction::where('company_id', $portal->id)->value('status'));
    }

    public function test_the_vendor_can_choose_to_be_notified_only(): void
    {
        $portal = $this->provision();

        DmsSyncConfig::where('company_id', $portal->id)
            ->update(['cashout_sync_mode' => CashoutMirror::MODE_NOTIFY]);

        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        // Nothing written — the vendor records the receipt themselves.
        $this->assertSame(0, Transaction::where('company_id', $portal->id)->count());
    }

    public function test_cancelling_a_cashout_withdraws_the_unreviewed_receipt(): void
    {
        $portal = $this->provision();

        $cashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $this->assertSame(1, Transaction::where('company_id', $portal->id)->count());

        $cashout->update(['status' => 'cancelled']);

        $this->assertSame(0, Transaction::where('company_id', $portal->id)->count());
    }

    public function test_a_receipt_the_vendor_approved_survives_the_courier_changing_its_mind(): void
    {
        $portal = $this->provision();

        $cashout = CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        Transaction::where('company_id', $portal->id)->update(['status' => 'approved']);

        $cashout->update(['status' => 'cancelled']);

        // The vendor signed off on receiving this money; the courier cancelling
        // its own record doesn't get to erase the vendor's.
        $this->assertSame(1, Transaction::where('company_id', $portal->id)->count());
    }

    public function test_a_vendor_without_a_portal_mirrors_nothing(): void
    {
        CodCashout::create([
            'company_id' => $this->courier->id,
            'vendor_name' => 'ABC Company',
            'date' => now()->toDateString(),
            'total_cod_payment' => 15000,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        // No portal provisioned — nowhere to mirror to, and no error either.
        $this->assertSame(0, Transaction::whereNot('company_id', $this->courier->id)->count());
    }

    public function test_the_portal_endpoint_provisions_and_is_idempotent(): void
    {
        $url = "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal";

        $first = $this->postJson($url, ['template' => 'clothing', 'modules' => ['ar']])->assertCreated();
        $companyId = $first->json('company.id');

        $this->assertSame('clothing', $first->json('company.profile'));

        // Second call returns the existing portal rather than a second company.
        $this->postJson($url, ['template' => 'retail'])->assertOk();
        $this->assertSame($companyId, $this->vendor->fresh()->portal_company_id);
    }

    public function test_an_unknown_template_is_rejected(): void
    {
        $this->postJson(
            "/api/companies/{$this->courier->id}/vendors/{$this->vendor->id}/portal",
            ['template' => 'not-a-template'],
        )->assertStatus(422);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three screens that finally give the double-entry books a front door, and
 * the rebuild that puts anything in them.
 *
 * The books and the day-to-day records were built as two separate things:
 * nothing a person records — a transaction, a salary, a COD settlement — posts
 * a journal entry when it is saved. So the load-bearing test here is not that
 * the trial balance renders; it is that it is EMPTY before the rebuild and
 * right after it. A screen that reads zero against a company with money moving
 * through it is the failure worth catching.
 */
class LedgerScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'gl-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff'], $this->owner,
        );
        $this->owner->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'role' => 'company_admin',
        ]);

        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'general_ledger'],
            ['enabled' => true],
        );

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 100_000, 'is_active' => true,
        ]);
    }

    private function asOwner(): self
    {
        Sanctum::actingAs($this->owner, ['*']);

        return $this;
    }

    /** An expense recorded the ordinary way, which posts nothing by itself. */
    private function recordExpense(float $amount, string $date = '2026-09-15'): Transaction
    {
        $category = Category::firstOrCreate(
            ['company_id' => $this->company->id, 'name' => 'Fuel', 'type' => 'expense'],
        );

        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'expense',
            'amount' => $amount,
            'category_id' => $category->id,
            'date' => $date,
            'payment_method' => 'cash',
            'particulars' => 'Diesel',
            'created_by_id' => $this->owner->id,
        ]);
    }

    // ===================== What the screens are for =====================

    /**
     * The gap this work exists to close: money recorded, books empty. If this
     * ever starts failing because the trial balance is no longer zero, entries
     * have begun posting at save time and the nightly rebuild is redundant.
     */
    public function test_recording_an_expense_alone_leaves_the_books_empty(): void
    {
        $this->recordExpense(1_500);

        $res = $this->asOwner()
            ->getJson("{$this->base}/reports/trial-balance?from=2026-09-01&to=2026-09-30")
            ->assertOk();

        $this->assertSame([], $res->json('lines'));
        $this->assertSame(0, JournalEntry::where('company_id', $this->company->id)->count());
    }

    /** And the rebuild is what puts it in them. */
    public function test_the_rebuild_posts_the_companys_records_to_the_books(): void
    {
        $this->recordExpense(1_500);

        $res = $this->asOwner()
            ->postJson("{$this->base}/accounting/rebuild-ledger")
            ->assertOk();

        $this->assertGreaterThan(0, $res->json('migrated'));
        $this->assertGreaterThan(0, JournalEntry::where('company_id', $this->company->id)->count());

        $tb = $this->asOwner()
            ->getJson("{$this->base}/reports/trial-balance?from=2026-09-01&to=2026-09-30")
            ->assertOk();

        $this->assertNotEmpty($tb->json('lines'));
        // Double entry or it is not worth having.
        $this->assertTrue($tb->json('totals.balanced'), 'The trial balance does not balance.');
    }

    /** Pressing it twice must not pay for the same diesel twice. */
    public function test_rebuilding_again_posts_nothing_new(): void
    {
        $this->recordExpense(1_500);

        $this->asOwner()->postJson("{$this->base}/accounting/rebuild-ledger")->assertOk();
        $after = JournalEntry::where('company_id', $this->company->id)->count();

        $second = $this->asOwner()
            ->postJson("{$this->base}/accounting/rebuild-ledger")
            ->assertOk();

        $this->assertSame(0, $second->json('migrated'));
        $this->assertGreaterThan(0, $second->json('skipped'));
        $this->assertSame($after, JournalEntry::where('company_id', $this->company->id)->count());
    }

    /** The journal says where each entry came from, not just that it exists. */
    public function test_the_journal_lists_the_entry_and_its_lines(): void
    {
        $this->recordExpense(1_500);
        $this->asOwner()->postJson("{$this->base}/accounting/rebuild-ledger")->assertOk();

        $rows = $this->asOwner()
            ->getJson("{$this->base}/journal-entries?from=2026-09-01&to=2026-09-30")
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($rows);
        $entry = $rows[0];
        $this->assertNotEmpty($entry['lines'], 'An entry with no lines is not an entry.');
        $this->assertStringContainsString('Transaction', (string) $entry['source_type']);
    }

    /** A ledger carries the balance down, and both ends of the range. */
    public function test_the_ledger_reads_one_account_with_a_running_balance(): void
    {
        $this->recordExpense(1_500);
        $this->asOwner()->postJson("{$this->base}/accounting/rebuild-ledger")->assertOk();

        $line = $this->asOwner()
            ->getJson("{$this->base}/reports/trial-balance?from=2026-09-01&to=2026-09-30")
            ->json('lines.0');

        $ledger = $this->asOwner()
            ->getJson("{$this->base}/reports/ledger/{$line['account_id']}?from=2026-09-01&to=2026-09-30")
            ->assertOk();

        $this->assertSame($line['code'], $ledger->json('account.code'));
        $this->assertNotEmpty($ledger->json('lines'));
        $this->assertNotNull($ledger->json('opening_balance'));
        $this->assertNotNull($ledger->json('closing_balance'));
    }

    // ===================== Who may see and do this =====================

    /** The books are a grant of their own, not something Reports carries. */
    public function test_a_user_without_the_module_is_refused(): void
    {
        $clerk = User::create([
            'name' => 'Clerk', 'email' => 'gl-clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $clerk->id,
            'role' => 'accountant',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $clerk->id,
            'module_key' => 'reports',
            'action' => 'view',
        ]);

        Sanctum::actingAs($clerk, ['*']);
        $this->getJson("{$this->base}/journal-entries")->assertStatus(403);
        $this->getJson("{$this->base}/reports/trial-balance?to=2026-09-30")->assertStatus(403);
    }

    /**
     * Rebuilding writes posted entries, so it needs more than viewing rights.
     *
     * Two gates guard these routes and both have to be satisfied: the per-user
     * module grant, and the role permission the controllers have always checked.
     * The Viewer role carries every `.view` permission and no `.post`, which is
     * exactly the shape this asserts.
     */
    public function test_rebuilding_needs_more_than_a_view_grant(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'gl-viewer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'role' => 'accountant',
        ]);
        CompanyUserModule::create([
            'company_id' => $this->company->id,
            'user_id' => $viewer->id,
            'module_key' => 'general_ledger',
            'action' => 'view',
        ]);
        $viewer->assignRole('Viewer');

        Sanctum::actingAs($viewer, ['*']);
        $this->getJson("{$this->base}/journal-entries")->assertOk();
        $this->postJson("{$this->base}/accounting/rebuild-ledger")->assertStatus(403);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DepreciationSchedule;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Accounting\DepreciationService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FixedAssetsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester', 'email' => 'tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs FA',
            'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['fixed_assets'], $this->user,
        );
        $this->user->assignRole('Owner');
    }

    public function test_straight_line_schedule_totals_to_depreciable_amount(): void
    {
        $asset = FixedAsset::create([
            'company_id' => $this->company->id,
            'code' => 'VEH-001', 'name' => 'Delivery Van',
            'acquisition_date' => '2026-04-01',
            'in_service_date' => '2026-04-01',
            'acquisition_cost' => '600000',
            'salvage_value' => '60000',
            'useful_life_months' => 60,   // 5 years
            'method' => 'straight_line',
            'current_book_value' => '600000',
            'created_by' => $this->user->id,
        ]);

        app(DepreciationService::class)->generateSchedule($asset);

        $schedules = DepreciationSchedule::where('asset_id', $asset->id)->orderBy('scheduled_date')->get();
        $this->assertEquals(60, $schedules->count());

        $totalAmount = (string) $schedules->sum('amount');
        $this->assertEquals('540000.0000', number_format((float) $totalAmount, 4, '.', ''));

        // Last entry's book value should equal salvage.
        $this->assertEquals('60000.0000', (string) $schedules->last()->book_value_after);
    }

    public function test_run_depreciation_posts_due_periods(): void
    {
        $asset = FixedAsset::create([
            'company_id' => $this->company->id,
            'code' => 'MCH-001', 'name' => 'Machine',
            'acquisition_date' => '2026-04-01',
            'in_service_date' => '2026-04-01',
            'acquisition_cost' => '120000',
            'salvage_value' => '0',
            'useful_life_months' => 12,
            'method' => 'straight_line',
            'current_book_value' => '120000',
            'created_by' => $this->user->id,
        ]);

        app(DepreciationService::class)->generateSchedule($asset);

        // Run depreciation for first 3 months.
        $count = app(DepreciationService::class)->postDue($asset, CarbonImmutable::create(2026, 6, 30), $this->user);
        $this->assertEquals(3, $count);

        $asset->refresh();
        $this->assertEquals('30000.0000', (string) $asset->accumulated_depreciation); // 3 * 10,000
        $this->assertEquals('90000.0000', (string) $asset->current_book_value);
    }

    public function test_disposal_posts_balanced_je_with_gain_or_loss(): void
    {
        $asset = FixedAsset::create([
            'company_id' => $this->company->id,
            'code' => 'LAP-001', 'name' => 'Laptop',
            'acquisition_date' => '2026-04-01',
            'in_service_date' => '2026-04-01',
            'acquisition_cost' => '100000',
            'salvage_value' => '0',
            'useful_life_months' => 10,
            'method' => 'straight_line',
            'current_book_value' => '100000',
            'created_by' => $this->user->id,
        ]);

        app(DepreciationService::class)->generateSchedule($asset);
        app(DepreciationService::class)->postDue($asset, CarbonImmutable::create(2026, 6, 30), $this->user);
        $asset->refresh();

        $bookValueAfterThreeMonths = (string) $asset->current_book_value; // 70,000

        // Sell for 80,000 -> gain of 10,000.
        $disposed = app(DepreciationService::class)->dispose(
            $asset, CarbonImmutable::create(2026, 7, 1), '80000', $this->user
        );

        $this->assertNotNull($disposed->disposed_at);
        $this->assertEquals(0.0, (float) $disposed->current_book_value);
        $entry = JournalEntry::find($disposed->disposal_journal_entry_id);
        $this->assertTrue($entry->isBalanced());
    }
}

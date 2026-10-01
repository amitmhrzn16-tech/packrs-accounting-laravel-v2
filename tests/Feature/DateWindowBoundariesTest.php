<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Both ends of a date window are inclusive, on the two approval lists that had
 * no coverage for it.
 *
 * These filters were written with whereDate(), which wraps the column in
 * date(...) and so cannot use the (company_id, date) index — the reason these
 * screens stayed slow after the index was added. Making them sargable is a
 * one-word change and a quiet trap: the columns are declared DATE, which MySQL
 * truncates, while SQLite keeps the 'Y-m-d H:i:s' Eloquent wrote. A plain
 * '<= 2026-05-20' therefore drops the 20th on one engine and not the other.
 *
 * So the bound is exclusive at the next midnight, and these tests are what say
 * the day the person typed is still in the range.
 */
class DateWindowBoundariesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Staff $rider;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Super Admin', 'email' => 'date-windows@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Windows Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'payroll'], $this->user,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);
        foreach (['daily_cash', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 100_000, 'is_active' => true,
        ]);
        $this->rider = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Rider One',
            'position' => 'rider', 'salary' => 25_000, 'is_active' => true,
            'created_by' => $this->user->id,
        ]);
    }

    /** @return list<string> the Y-m-d dates returned, ascending */
    private function dates(string $path, array $params): array
    {
        $res = $this->actingAs($this->user)
            ->getJson("{$this->base}/{$path}?".http_build_query($params))
            ->assertOk();

        return collect($res->json('data'))
            ->map(fn ($row) => substr((string) $row['date'], 0, 10))
            ->sort()
            ->values()
            ->all();
    }

    private function seedCollections(): void
    {
        foreach (['2026-05-01', '2026-05-10', '2026-05-20'] as $date) {
            DailyCollection::create([
                'company_id' => $this->company->id,
                'staff_id' => $this->rider->id,
                'date' => $date,
                'total_parcels' => 10,
                'parcel_amount' => 1000,
                'delivery_count' => 9,
                'return_count' => 1,
                'cash_in' => 900,
                'fonepay_in' => 0,
                'return_amount' => 100,
                'status' => 'pending',
            ]);
        }
    }

    private function seedCashPayments(): void
    {
        foreach (['2026-05-01', '2026-05-10', '2026-05-20'] as $i => $date) {
            DailyCashPayment::create([
                'company_id' => $this->company->id,
                'staff_id' => $this->rider->id,
                'date' => $date,
                'amount' => 500,
                'category' => 'fuel',
                'payment_method' => 'cash',
                'reference_no' => "DC-{$i}",
                'status' => 'pending',
                'created_by' => $this->user->id,
            ]);
        }
    }

    // ===================== Daily collections =====================

    public function test_a_collections_end_date_includes_the_day_itself(): void
    {
        $this->seedCollections();

        $this->assertSame(
            ['2026-05-01', '2026-05-10', '2026-05-20'],
            $this->dates('daily-collections', ['end_date' => '2026-05-20']),
        );
    }

    public function test_a_collections_start_date_includes_the_day_itself(): void
    {
        $this->seedCollections();

        $this->assertSame(
            ['2026-05-10', '2026-05-20'],
            $this->dates('daily-collections', ['start_date' => '2026-05-10']),
        );
    }

    public function test_a_collections_range_keeps_both_of_its_ends(): void
    {
        $this->seedCollections();

        $this->assertSame(
            ['2026-05-01', '2026-05-10'],
            $this->dates('daily-collections', ['start_date' => '2026-05-01', 'end_date' => '2026-05-10']),
        );
    }

    public function test_a_single_day_of_collections_is_that_day(): void
    {
        $this->seedCollections();

        $this->assertSame(
            ['2026-05-10'],
            $this->dates('daily-collections', ['start_date' => '2026-05-10', 'end_date' => '2026-05-10']),
        );
    }

    public function test_a_day_with_no_collections_is_empty_rather_than_everything(): void
    {
        $this->seedCollections();

        $this->assertSame(
            [],
            $this->dates('daily-collections', ['start_date' => '2026-05-11', 'end_date' => '2026-05-11']),
        );
    }

    // ===================== Daily cash =====================

    /** The daily-cash list filters on one exact day rather than a range. */
    public function test_one_day_of_daily_cash_is_that_day(): void
    {
        $this->seedCashPayments();

        $this->assertSame(
            ['2026-05-10'],
            $this->dates('daily-cash', ['date' => '2026-05-10']),
        );
    }

    public function test_a_day_with_no_daily_cash_is_empty(): void
    {
        $this->seedCashPayments();

        $this->assertSame([], $this->dates('daily-cash', ['date' => '2026-05-11']));
    }

    public function test_no_day_given_returns_everything(): void
    {
        $this->seedCashPayments();

        $this->assertCount(3, $this->dates('daily-cash', []));
    }
}

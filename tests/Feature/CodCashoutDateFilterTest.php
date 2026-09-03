<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The COD cashout list's date range.
 *
 * It had no coverage at all, which is why "the date filter isn't working" could
 * not be answered from the suite. Both bounds are inclusive — a range typed as
 * the 5th to the 15th means those two days are in it, which is what the person
 * choosing them means and not what a naive `<` would do.
 */
class CodCashoutDateFilterTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Super Admin', 'email' => 'cod-dates@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs COD Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'cod_cashout'], $this->user,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        foreach (['2026-05-01', '2026-05-10', '2026-05-20'] as $i => $date) {
            CodCashout::create([
                'company_id' => $this->company->id,
                'vendor_name' => 'Acme',
                'date' => $date,
                'collection_amount' => 1000,
                'cashout_amount' => 900,
                'payment_method' => 'bank',
                'reference_no' => "REF-{$i}",
                'status' => 'pending',
                'created_by' => $this->user->id,
            ]);
        }
    }

    /** @return list<string> the Y-m-d dates returned, ascending */
    private function dates(array $params): array
    {
        $res = $this->actingAs($this->user)
            ->getJson("/api/companies/{$this->company->id}/cod-cashouts?".http_build_query($params))
            ->assertOk();

        return collect($res->json('data'))
            ->map(fn ($row) => substr((string) $row['date'], 0, 10))
            ->sort()
            ->values()
            ->all();
    }

    public function test_no_range_returns_everything(): void
    {
        $this->assertSame(['2026-05-01', '2026-05-10', '2026-05-20'], $this->dates([]));
    }

    public function test_a_start_date_includes_the_day_itself(): void
    {
        $this->assertSame(
            ['2026-05-10', '2026-05-20'],
            $this->dates(['start_date' => '2026-05-10']),
        );
    }

    public function test_an_end_date_includes_the_day_itself(): void
    {
        // The bound most often got wrong: a row dated the 10th must survive an
        // end date of the 10th.
        $this->assertSame(
            ['2026-05-01', '2026-05-10'],
            $this->dates(['end_date' => '2026-05-10']),
        );
    }

    public function test_a_range_keeps_only_what_falls_inside_it(): void
    {
        $this->assertSame(
            ['2026-05-10'],
            $this->dates(['start_date' => '2026-05-05', 'end_date' => '2026-05-15']),
        );
    }

    public function test_a_single_day_range_is_that_day(): void
    {
        $this->assertSame(
            ['2026-05-10'],
            $this->dates(['start_date' => '2026-05-10', 'end_date' => '2026-05-10']),
        );
    }

    /**
     * An end before the start is rejected rather than silently returning
     * nothing — the page swallows a failed list into an empty one, so a 422
     * that reads as "no cashouts" is the same bug wearing a different hat.
     */
    public function test_a_backwards_range_is_refused(): void
    {
        $this->actingAs($this->user)
            ->getJson("/api/companies/{$this->company->id}/cod-cashouts?start_date=2026-05-20&end_date=2026-05-01")
            ->assertStatus(422)
            ->assertJsonValidationErrors('end_date');
    }
}

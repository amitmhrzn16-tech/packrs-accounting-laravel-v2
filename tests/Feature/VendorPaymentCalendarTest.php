<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\ScheduledPayment;
use App\Models\User;
use App\Models\Vendor;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * "Who am I paying today?" — a question the system could answer and didn't.
 *
 * Two things schedule a vendor payment and neither knew about the other: a
 * recurring weekly arrangement on the vendor, and a dated instalment with its
 * own amount. Both had to be read by hand off different screens.
 */
class VendorPaymentCalendarTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    /** A fixed Wednesday, so "today" never drifts the assertions. */
    private CarbonImmutable $wednesday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->wednesday = CarbonImmutable::parse('2026-08-26')->startOfDay();
        $this->assertSame('Wednesday', $this->wednesday->format('l'));

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'calendar@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Kumari Express', 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        // COD cashout lives under `module:banking`, which is opt-in — a company
        // built straight from the model carries no modules at all.
        CompanyModule::withoutCompanyScope()->updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'banking'],
            ['enabled' => true, 'enabled_at' => now(), 'enabled_by' => $this->admin->id],
        );
    }

    private function vendor(string $name, ?string $days = null): Vendor
    {
        return Vendor::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'phone' => '980'.random_int(1000000, 9999999),
            'payment_days' => $days,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    private function calendar(?string $date = null)
    {
        return $this->actingAs($this->admin)->getJson(
            "/api/companies/{$this->company->id}/cod-cashouts/payment-calendar"
            .($date ? "?date={$date}" : ''),
        );
    }

    public function test_it_lists_vendors_on_their_weekly_payment_day(): void
    {
        $this->vendor('Wednesday Shop', 'Wednesday');
        $this->vendor('Sunday Shop', 'Sunday');

        $names = $this->calendar($this->wednesday->toDateString())
            ->assertOk()
            ->assertJsonPath('weekday', 'Wednesday')
            ->json('data.*.name');

        $this->assertSame(['Wednesday Shop'], $names);
    }

    public function test_a_vendor_paid_on_several_days_appears_on_each(): void
    {
        $this->vendor('Twice Weekly', 'Sunday, Wednesday');

        $this->assertSame(
            ['Twice Weekly'],
            $this->calendar($this->wednesday->toDateString())->json('data.*.name'),
        );
        $this->assertSame(
            ['Twice Weekly'],
            $this->calendar($this->wednesday->addDays(4)->toDateString())->json('data.*.name'),
        );
    }

    public function test_a_dated_instalment_is_listed_with_its_amount(): void
    {
        $vendor = $this->vendor('Instalment Shop');

        ScheduledPayment::create([
            'company_id' => $this->company->id,
            'vendor_id' => $vendor->id,
            'amount' => 25000,
            'frequency' => 'monthly',
            'next_run_date' => $this->wednesday->toDateString(),
            'start_date' => $this->wednesday->toDateString(),
            'status' => 'active',
            'payment_method' => 'bank',
            'created_by' => $this->admin->id,
        ]);

        $row = $this->calendar($this->wednesday->toDateString())->json('data.0');

        $this->assertSame('Instalment Shop', $row['name']);
        $this->assertEquals(25000, $row['scheduled_amount']);
        $this->assertSame('bank', $row['payment_method']);
    }

    /** Both arrangements on one day is one vendor with two reasons, not two rows. */
    public function test_a_vendor_due_both_ways_is_listed_once(): void
    {
        $vendor = $this->vendor('Both Ways', 'Wednesday');

        ScheduledPayment::create([
            'company_id' => $this->company->id,
            'vendor_id' => $vendor->id,
            'amount' => 5000,
            'frequency' => 'weekly',
            'next_run_date' => $this->wednesday->toDateString(),
            'start_date' => $this->wednesday->toDateString(),
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        $data = $this->calendar($this->wednesday->toDateString())->json('data');

        $this->assertCount(1, $data);
        $this->assertCount(2, $data[0]['reasons']);
        $this->assertEquals(5000, $data[0]['scheduled_amount']);
    }

    /**
     * Without this the list is a to-do that never shrinks, and somebody pays a
     * vendor twice.
     */
    public function test_it_says_who_has_already_been_paid_that_day(): void
    {
        $this->vendor('Wednesday Shop', 'Wednesday');

        CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Wednesday Shop',
            'date' => $this->wednesday->toDateString(),
            'collection_amount' => 9000,
            'total_cod_payment' => 8600,
            'status' => 'completed',
            'created_by' => $this->admin->id,
        ]);

        $row = $this->calendar($this->wednesday->toDateString())->json('data.0');

        $this->assertTrue($row['paid_today']);
        $this->assertEquals(8600, $row['paid_amount']);
    }

    public function test_a_pending_cashout_does_not_count_as_paid(): void
    {
        $this->vendor('Wednesday Shop', 'Wednesday');

        CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'Wednesday Shop',
            'date' => $this->wednesday->toDateString(),
            'collection_amount' => 9000,
            'status' => 'pending',
            'created_by' => $this->admin->id,
        ]);

        $row = $this->calendar($this->wednesday->toDateString())->json('data.0');

        // A draft has moved no money.
        $this->assertFalse($row['paid_today']);
        $this->assertSame('pending', $row['cashout_status']);
    }

    public function test_it_defaults_to_today(): void
    {
        CarbonImmutable::setTestNow($this->wednesday);

        try {
            $this->vendor('Wednesday Shop', 'Wednesday');

            $this->calendar()
                ->assertOk()
                ->assertJsonPath('date', $this->wednesday->toDateString())
                ->assertJsonPath('is_today', true)
                ->assertJsonPath('data.0.name', 'Wednesday Shop');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_the_week_strip_counts_seven_days_from_the_one_selected(): void
    {
        $this->vendor('Wednesday Shop', 'Wednesday');
        $this->vendor('Friday Shop', 'Friday');

        $week = $this->calendar($this->wednesday->toDateString())->json('week');

        $this->assertCount(7, $week);
        $this->assertSame($this->wednesday->toDateString(), $week[0]['date']);
        $this->assertSame(1, $week[0]['count']);          // Wednesday
        $this->assertSame(1, $week[2]['count']);          // Friday
        $this->assertSame(0, $week[1]['count']);          // Thursday
    }

    public function test_another_companys_vendors_are_not_listed(): void
    {
        $other = Company::create([
            'name' => 'Other Co', 'profile' => 'blank',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        Vendor::create([
            'company_id' => $other->id, 'name' => 'Not Ours',
            'payment_days' => 'Wednesday', 'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->assertSame([], $this->calendar($this->wednesday->toDateString())->json('data'));
    }

    public function test_an_inactive_vendor_is_not_due(): void
    {
        $vendor = $this->vendor('Closed Shop', 'Wednesday');
        $vendor->forceFill(['is_active' => false])->save();

        $this->assertSame([], $this->calendar($this->wednesday->toDateString())->json('data'));
    }
}

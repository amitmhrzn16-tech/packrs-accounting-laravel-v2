<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsSyncConfig;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What a shop is owed, and what is still on a bike.
 *
 * The position classified purely on `delivery_date`, and All Packages has no
 * such column — it says "Delivered" in words and dates the row by creation, so
 * a fetch over a range records no delivery date. Every delivered parcel was
 * therefore filed as still in flight: 97 out for delivery, nought collected,
 * and a courier "holding" minus sixty-two lakh, being the settled total taken
 * away from a collected total of zero.
 */
class DmsCodPositionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'cod-position@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'AMORELLE',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'dms_sync'], $this->user,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'u', 'dms_password' => 'p',
            'branch_id' => '1',
            'perspective' => DmsSyncConfig::PERSPECTIVE_VENDOR,
            'sync_enabled' => true,
        ]);
    }

    private function package(array $overrides): DmsPackage
    {
        return DmsPackage::create($overrides + [
            'company_id' => $this->company->id,
            'package_number' => 'PKG-'.uniqid(),
            'vendor_name' => 'AMORELLE',
            'cod_amount' => 1000,
            'created_date' => '2026-09-01',
        ]);
    }

    private function position(): array
    {
        return $this->actingAs($this->user)
            ->getJson("/api/companies/{$this->company->id}/dms-sync/cod-position")
            ->assertOk()
            ->json();
    }

    /**
     * A range fetch records no delivery date, so the word is the only signal
     * there is. Reading only the date reported the money as uncollected.
     */
    public function test_a_delivered_parcel_with_no_delivery_date_counts_as_collected(): void
    {
        $this->package(['status' => 'Delivered', 'delivery_date' => null, 'cod_amount' => 2450]);

        $position = $this->position();

        $this->assertSame(1, $position['collected']['parcels']);
        $this->assertEqualsWithDelta(2450, $position['collected']['cod'], 0.001);
        $this->assertSame(0, $position['in_transit']['parcels']);
    }

    /** The panel hangs a reference off the status; it is still delivered. */
    public function test_a_reference_on_the_status_does_not_hide_the_collection(): void
    {
        $this->package(['status' => 'Delivered # 24638', 'delivery_date' => null]);

        $this->assertSame(1, $this->position()['collected']['parcels']);
    }

    /** A delivery date still settles it, whatever the status says. */
    public function test_a_delivery_date_is_still_the_first_signal(): void
    {
        $this->package(['status' => null, 'delivery_date' => '2026-09-05']);

        $this->assertSame(1, $this->position()['collected']['parcels']);
    }

    public function test_a_parcel_still_moving_is_not_collected(): void
    {
        $this->package(['status' => 'In Transit', 'delivery_date' => null, 'cod_amount' => 900]);

        $position = $this->position();

        $this->assertSame(0, $position['collected']['parcels']);
        $this->assertSame(1, $position['in_transit']['parcels']);
        $this->assertEqualsWithDelta(900, $position['in_transit']['cod'], 0.001);
    }

    /**
     * "Delivery Return Receive" is a parcel that came back. It collected
     * nothing, and matching "deliver" loosely would book it as money.
     */
    public function test_a_returned_parcel_is_neither_collected_nor_in_flight(): void
    {
        $this->package(['status' => 'Delivery Return Receive', 'delivery_date' => null]);

        $position = $this->position();

        $this->assertSame(0, $position['collected']['parcels']);
        $this->assertSame(0, $position['in_transit']['parcels']);
    }

    /** Every parcel lands on exactly one side of the line. */
    public function test_the_two_sides_are_complementary(): void
    {
        $this->package(['status' => 'Delivered', 'delivery_date' => null]);
        $this->package(['status' => 'In Transit', 'delivery_date' => null]);
        $this->package(['status' => 'Warehouse', 'delivery_date' => null]);
        $this->package(['status' => 'Delivered', 'delivery_date' => '2026-09-05']);

        $position = $this->position();

        $this->assertSame(4, $position['collected']['parcels'] + $position['in_transit']['parcels']);
        $this->assertSame(2, $position['collected']['parcels']);
    }
}

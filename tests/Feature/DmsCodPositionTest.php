<?php

namespace Tests\Feature;

use App\Models\CodCashout;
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

    private function cashout(string $date, float $amount, string $status = 'completed'): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => 'AMORELLE',
            'date' => $date,
            'collection_amount' => $amount,
            'cashout_amount' => $amount,
            'payment_method' => 'bank',
            'status' => $status,
            'created_by' => $this->user->id,
        ]);
    }

    /**
     * Both sides of the subtraction must cover the same time.
     *
     * It took every completed cashout ever against the parcels this portal
     * happens to hold, and the parcels are a recent window. Years of
     * settlements less a month of collections is a large negative, which reads
     * as the courier owing the shop nothing and the shop owing a fortune.
     */
    public function test_settlements_older_than_the_parcels_held_are_not_subtracted(): void
    {
        $this->package(['status' => 'Delivered', 'delivery_date' => null,
            'cod_amount' => 45450, 'created_date' => '2026-09-01']);
        $this->package(['status' => 'In Transit', 'delivery_date' => null,
            'cod_amount' => 253490, 'created_date' => '2026-09-01']);

        // Years of history, long before anything this portal holds.
        $this->cashout('2024-05-01', 6_211_805);

        $position = $this->position();

        $this->assertEqualsWithDelta(0, $position['settled_to_you'], 0.001);
        // What the courier has taken and not handed over.
        $this->assertEqualsWithDelta(45450, $position['awaiting_settlement'], 0.001);
        // And the whole of what is outstanding: on a bike, plus collected.
        $this->assertEqualsWithDelta(253490 + 45450, $position['still_to_reach_you'], 0.001);
        $this->assertSame('2026-09-01', $position['since']);
    }

    /** A settlement inside the window is subtracted, as it should be. */
    public function test_a_settlement_within_the_window_is_subtracted(): void
    {
        $this->package(['status' => 'Delivered', 'delivery_date' => null,
            'cod_amount' => 45450, 'created_date' => '2026-09-01']);

        $this->cashout('2026-09-03', 20000);

        $position = $this->position();

        $this->assertEqualsWithDelta(20000, $position['settled_to_you'], 0.001);
        $this->assertEqualsWithDelta(45450 - 20000, $position['awaiting_settlement'], 0.001);
    }

    /** A draft cashout has settled nothing. */
    public function test_an_uncompleted_cashout_settles_nothing(): void
    {
        $this->package(['status' => 'Delivered', 'delivery_date' => null,
            'cod_amount' => 45450, 'created_date' => '2026-09-01']);

        $this->cashout('2026-09-03', 20000, 'pending');

        $this->assertEqualsWithDelta(45450, $this->position()['awaiting_settlement'], 0.001);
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

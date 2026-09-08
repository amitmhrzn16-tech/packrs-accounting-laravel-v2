<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Stopping the DMS sync drafting settlements for one company.
 *
 * The sync drafts a pending cashout per vendor per date and deliberately leaves
 * the payment at nought — what is actually paid is a person's decision. Useful
 * to a courier working from those drafts; to one that is not, it fills the COD
 * Cashout page with rows reading zero and buries the real settlements.
 *
 * Switching the setting off stops everything still to come. The drafts already
 * on file are left alone: the same table holds money that moved, and a
 * migration cannot tell a draft somebody means to settle from clutter.
 */
class StopDraftingDmsCashoutsTest extends TestCase
{
    use RefreshDatabase;

    private Company $kumari;

    private Company $other;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'kumari-cleanup@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->value('id');

        $this->kumari = Company::create([
            'name' => 'Kumari Express Pvt. Ltd', 'base_currency_id' => $npr,
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        $this->other = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => $npr,
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        DmsSyncConfig::create([
            'company_id' => $this->kumari->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '1',
            'sync_cod_cashouts' => true, 'sync_enabled' => true,
        ]);
    }

    private function cashout(Company $company, array $overrides = []): CodCashout
    {
        return CodCashout::create($overrides + [
            'company_id' => $company->id,
            'vendor_name' => 'Some Vendor',
            'date' => '2026-09-01',
            'collection_amount' => 2000,
            'cashout_amount' => 0,
            'payment_method' => 'bank',
            'status' => 'pending',
            'created_by' => $this->user->id,
        ]);
    }

    private function cleanUp(): void
    {
        (require base_path(
            'database/migrations/2026_09_08_000002_stop_drafting_dms_cashouts_for_kumari_express.php'
        ))->up();
    }

    /**
     * Nothing is deleted. These are pending rows in the table that also holds
     * money that moved, and some may be ones somebody means to fill in and
     * settle — which a migration cannot tell from clutter. Clearing a page is
     * worth nothing set against removing a settlement somebody was going to
     * complete, and the page can be cleared by hand in a way this could not be
     * undone.
     */
    public function test_the_drafts_already_on_file_are_left_alone(): void
    {
        $this->cashout($this->kumari, ['reference_no' => 'DMS-2026-09-01-acme']);
        $this->cashout($this->kumari, ['reference_no' => 'DMS-2026-09-02-acme']);

        $this->cleanUp();

        $this->assertSame(2, CodCashout::where('company_id', $this->kumari->id)->count());
    }

    /** And no other company's drafting is switched off. */
    public function test_another_companys_setting_is_left_alone(): void
    {
        DmsSyncConfig::create([
            'company_id' => $this->other->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'u', 'dms_password' => 'p', 'branch_id' => '1',
            'sync_cod_cashouts' => true, 'sync_enabled' => true,
        ]);

        $this->cleanUp();

        $this->assertTrue(
            (bool) DmsSyncConfig::where('company_id', $this->other->id)->value('sync_cod_cashouts'),
        );
    }

    /** Without this the next hourly sync writes them all back. */
    public function test_it_switches_the_drafting_off(): void
    {
        $this->cleanUp();

        $this->assertFalse(
            (bool) DmsSyncConfig::where('company_id', $this->kumari->id)->value('sync_cod_cashouts'),
        );
    }
}

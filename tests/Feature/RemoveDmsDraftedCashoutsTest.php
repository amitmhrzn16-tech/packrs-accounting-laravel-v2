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
 * Taking the DMS-drafted settlements off one company.
 *
 * The sync drafts a pending cashout per vendor per date and deliberately leaves
 * the payment at nought — what is actually paid is a person's decision. Useful
 * to a courier working from those drafts; to one that is not, it fills the COD
 * Cashout page with rows reading zero and buries the real settlements.
 *
 * Removal has to be narrow, because the same table holds money that moved.
 */
class RemoveDmsDraftedCashoutsTest extends TestCase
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
            'database/migrations/2026_09_08_000002_remove_dms_drafted_cashouts_for_kumari_express.php'
        ))->up();
    }

    public function test_it_removes_the_drafts_the_sync_wrote(): void
    {
        $this->cashout($this->kumari, ['reference_no' => 'DMS-2026-09-01-acme']);
        $this->cashout($this->kumari, ['reference_no' => 'DMS-2026-09-02-acme']);

        $this->cleanUp();

        $this->assertSame(0, CodCashout::where('company_id', $this->kumari->id)->count());
    }

    /** Money that moved is not a draft, whoever keyed it. */
    public function test_a_settled_draft_is_left_alone(): void
    {
        $this->cashout($this->kumari, [
            'reference_no' => 'DMS-2026-09-01-acme',
            'status' => 'completed',
            'cashout_amount' => 1900,
        ]);

        $this->cleanUp();

        $this->assertSame(1, CodCashout::where('company_id', $this->kumari->id)->count());
    }

    /** A person's own entry is not the sync's to remove. */
    public function test_a_hand_entered_cashout_is_left_alone(): void
    {
        $this->cashout($this->kumari, ['reference_no' => 'COD-00123']);

        $this->cleanUp();

        $this->assertSame(1, CodCashout::where('company_id', $this->kumari->id)->count());
    }

    /** And no other company is touched. */
    public function test_another_companys_drafts_are_left_alone(): void
    {
        $this->cashout($this->other, ['reference_no' => 'DMS-2026-09-01-acme']);

        $this->cleanUp();

        $this->assertSame(1, CodCashout::where('company_id', $this->other->id)->count());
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

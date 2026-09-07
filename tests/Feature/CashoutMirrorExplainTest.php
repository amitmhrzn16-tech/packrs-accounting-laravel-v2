<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\CashoutMirror;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What the mirror status says about a settlement.
 *
 * "Income posted, no expense" is the thing people ask about, and it has an
 * innocent cause: nothing was kept. The explanation had no case for it — and
 * still reported a refusal the posting had stopped doing, so a vendor could be
 * told their charges "cannot be split" while the split sat in their ledger.
 */
class CashoutMirrorExplainTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Company $portal;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'mirror-explain@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->value('id');

        $this->courier = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => $npr, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        $this->portal = Company::create([
            'name' => 'AMORELLE', 'base_currency_id' => $npr, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        Vendor::create([
            'company_id' => $this->courier->id,
            'name' => 'AMORELLE',
            'phone' => '9800000000',
            'created_by' => $this->user->id,
            'portal_company_id' => $this->portal->id,
        ]);
    }

    private function cashout(array $overrides = []): CodCashout
    {
        return CodCashout::create($overrides + [
            'company_id' => $this->courier->id,
            'vendor_name' => 'AMORELLE',
            'date' => '2026-08-25',
            'collection_amount' => 10_000,
            'cashout_amount' => 10_000,
            'total_cod_payment' => 10_000,
            'payment_method' => 'bank',
            'reference_no' => 'COD-'.uniqid(),
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);
    }

    private function reason(CodCashout $cashout): string
    {
        return app(CashoutMirror::class)->explain($cashout)['reason'];
    }

    /**
     * The charges are whatever the courier declared plus whatever is missing
     * between the collection and the payment. Both nought means no cost to
     * post, and income alone is correct rather than broken.
     */
    public function test_nothing_kept_is_reported_as_income_only(): void
    {
        $reason = $this->reason($this->cashout());

        $this->assertStringContainsString('income only', $reason);
        $this->assertStringContainsString('nothing was kept', $reason);
    }

    /** Declared charges post as themselves, and say nothing unusual. */
    public function test_a_settlement_with_declared_charges_is_just_posted(): void
    {
        $cashout = $this->cashout([
            'cashout_amount' => 9_300,
            'total_cod_payment' => 9_300,
            'commission' => 700,
        ]);

        $this->assertSame('Posted.', $this->reason($cashout));
    }

    /**
     * A gap the charge columns do not explain is posted as an unitemised
     * deduction. The explanation used to call this unsplittable while the
     * posting split it anyway.
     */
    public function test_an_unexplained_gap_is_named_not_refused(): void
    {
        $cashout = $this->cashout([
            'cashout_amount' => 8_000,
            'total_cod_payment' => 8_000,
            'commission' => 500,
        ]);

        $reason = $this->reason($cashout);

        $this->assertStringContainsString('Posted split', $reason);
        $this->assertStringContainsString('unexplained deduction', $reason);
        $this->assertStringNotContainsString('cannot be split', $reason);
    }

    /** Nothing paid over is still nothing to mirror. */
    public function test_a_settlement_paying_nothing_is_not_mirrored(): void
    {
        $cashout = $this->cashout(['cashout_amount' => 0, 'total_cod_payment' => 0]);

        $verdict = app(CashoutMirror::class)->explain($cashout);

        $this->assertFalse($verdict['mirrored']);
        $this->assertStringContainsString('No amount was paid over', $verdict['reason']);
    }
}

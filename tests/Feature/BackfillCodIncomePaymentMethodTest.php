<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Locks in the legacy backfill behaviour for COD-cashout-sourced income
 * rows that landed with payment_method = NULL (created before commit
 * eac1601 stopped emitting them). Each row must inherit the
 * payment_method from its linked cod_cashouts row, so
 * PaymentBalanceService starts crediting the service-charge income to
 * the correct channel.
 */
class BackfillCodIncomePaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Tester',
            'email' => 'backfill-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Backfill Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);
    }

    private function makeCashout(string $paymentMethod, string $id = null): string
    {
        $id = $id ?: (string) \Illuminate\Support\Str::uuid();
        DB::table('cod_cashouts')->insert([
            'id' => $id,
            'company_id' => $this->company->id,
            'vendor_name' => 'Vendor X',
            'date' => '2026-04-01',
            'collection_amount' => 10000,
            'cashout_amount' => 9500,
            'commission' => 500,
            'payment_method' => $paymentMethod,
            'reference_no' => 'REF-' . substr($id, 0, 8),
            'status' => 'completed',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return $id;
    }

    private function makeOrphanIncome(string $cashoutId, float $amount = 100): Transaction
    {
        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => $amount,
            'date' => '2026-04-01',
            'particulars' => 'Legacy COD service charge',
            'payment_method' => null,
            'source' => 'cod_cashout',
            'source_id' => $cashoutId,
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);
    }

    public function test_dry_run_does_not_modify_rows(): void
    {
        $cashout = $this->makeCashout('laxmi_sunrise_bank');
        $txn = $this->makeOrphanIncome($cashout, 500);

        $this->artisan('packrs:backfill-cod-income-payment-method')
            ->expectsOutputToContain('Dry-run only')
            ->assertSuccessful();

        $this->assertNull($txn->fresh()->payment_method);
    }

    public function test_apply_sets_payment_method_from_linked_cashout(): void
    {
        $cashoutLaxmi = $this->makeCashout('laxmi_sunrise_bank');
        $cashoutCash = $this->makeCashout('cash');
        $cashoutFonepay = $this->makeCashout('fonepay_qr');

        $txn1 = $this->makeOrphanIncome($cashoutLaxmi, 700);
        $txn2 = $this->makeOrphanIncome($cashoutCash, 400);
        $txn3 = $this->makeOrphanIncome($cashoutFonepay, 250);

        $this->artisan('packrs:backfill-cod-income-payment-method', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame('laxmi_sunrise_bank', $txn1->fresh()->payment_method);
        $this->assertSame('cash', $txn2->fresh()->payment_method);
        $this->assertSame('fonepay_qr', $txn3->fresh()->payment_method);
    }

    public function test_already_populated_rows_are_left_alone(): void
    {
        $cashout = $this->makeCashout('laxmi_sunrise_bank');
        $txn = Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => 100,
            'date' => '2026-04-01',
            'particulars' => 'Already-tagged income',
            'payment_method' => 'cash', // explicit pre-existing value
            'source' => 'cod_cashout',
            'source_id' => $cashout,
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);

        $this->artisan('packrs:backfill-cod-income-payment-method', ['--apply' => true])
            ->assertSuccessful();

        // Pre-existing payment_method must be preserved, not overwritten.
        $this->assertSame('cash', $txn->fresh()->payment_method);
    }

    public function test_rows_with_no_linked_cashout_are_skipped(): void
    {
        // Income row whose source_id points at a cashout that doesn't
        // exist (e.g. deleted) — backfill must not crash and must leave
        // the row alone.
        $txn = $this->makeOrphanIncome((string) \Illuminate\Support\Str::uuid(), 250);

        $this->artisan('packrs:backfill-cod-income-payment-method', ['--apply' => true])
            ->assertSuccessful();

        $this->assertNull($txn->fresh()->payment_method);
    }

    public function test_company_filter_scopes_the_backfill(): void
    {
        // Two companies, two orphan rows. With --company on company A,
        // only A's row should be touched.
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $otherCompany = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        $cashoutA = $this->makeCashout('laxmi_sunrise_bank');
        $txnA = $this->makeOrphanIncome($cashoutA, 100);

        $otherCashoutId = (string) \Illuminate\Support\Str::uuid();
        DB::table('cod_cashouts')->insert([
            'id' => $otherCashoutId,
            'company_id' => $otherCompany->id,
            'vendor_name' => 'Other Vendor',
            'date' => '2026-04-01',
            'collection_amount' => 5000,
            'cashout_amount' => 4500,
            'commission' => 500,
            'payment_method' => 'cash',
            'reference_no' => 'REF-OTHER',
            'status' => 'completed',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $txnB = Transaction::create([
            'company_id' => $otherCompany->id,
            'type' => 'income',
            'amount' => 50,
            'date' => '2026-04-01',
            'particulars' => 'Other co orphan',
            'payment_method' => null,
            'source' => 'cod_cashout',
            'source_id' => $otherCashoutId,
            'status' => 'approved',
            'created_by_id' => $this->user->id,
        ]);

        $this->artisan('packrs:backfill-cod-income-payment-method', [
            '--company' => $this->company->id,
            '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame('laxmi_sunrise_bank', $txnA->fresh()->payment_method);
        $this->assertNull($txnB->fresh()->payment_method);
    }
}

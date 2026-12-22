<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\ImportBatch;
use App\Models\PaymentMethod;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A payment method (channel) can optionally link to a real bank account in the
 * same company; a bank account from another company is rejected.
 */
class PaymentMethodBankLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Link Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
    }

    private function bankFor(Company $c): BankAccount
    {
        return BankAccount::create([
            'company_id' => $c->id,
            'account_name' => 'Main Current',
            'account_number' => '0123456789',
            'bank_name' => 'Nabil Bank',
        ]);
    }

    public function test_payment_method_can_be_linked_to_a_bank_account(): void
    {
        $bank = $this->bankFor($this->company);
        $this->actingAs($this->admin);

        $create = $this->postJson("/api/companies/{$this->company->id}/payment-methods", [
            'label' => 'Bank - Nabil',
            'bank_account_id' => $bank->id,
        ]);
        $create->assertCreated()
            ->assertJsonPath('bank_account_id', $bank->id)
            ->assertJsonPath('bank_account.bank_name', 'Nabil Bank');

        $this->assertDatabaseHas('payment_methods', [
            'id' => $create->json('id'),
            'bank_account_id' => $bank->id,
        ]);

        // Unlink via update.
        $this->putJson("/api/companies/{$this->company->id}/payment-methods/{$create->json('id')}", [
            'bank_account_id' => null,
        ])->assertOk()->assertJsonPath('bank_account_id', null);
    }

    public function test_cannot_link_a_bank_account_from_another_company(): void
    {
        $otherCompany = Company::create([
            'name' => 'Other Co',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $foreignBank = $this->bankFor($otherCompany);

        $this->actingAs($this->admin);

        $this->postJson("/api/companies/{$this->company->id}/payment-methods", [
            'label' => 'Sneaky',
            'bank_account_id' => $foreignBank->id,
        ])->assertStatus(422)->assertJsonValidationErrors('bank_account_id');
    }

    public function test_balances_say_what_the_bank_last_reported_when_asked(): void
    {
        $bank = $this->bankFor($this->company);
        $this->company->forceFill(['profile' => 'personal'])->save();
        foreach (['main' => $bank->id, 'cash' => null] as $key => $linked) {
            PaymentMethod::create([
                'company_id' => $this->company->id, 'key' => $key, 'label' => ucfirst($key),
                'bank_account_id' => $linked, 'opening_balance' => 100, 'is_active' => true,
            ]);
        }
        $batch = ImportBatch::create([
            'company_id' => $this->company->id, 'file_name' => 'made-up.csv', 'file_type' => 'csv', 'imported_by' => $this->admin->id,
        ]);
        // The newest line came without a balance, as some banks' alerts do.
        foreach ([['2026-12-02', 700], ['2026-12-01', 900], ['2026-12-03', 0]] as [$date, $balance]) {
            BankTransaction::create([
                'company_id' => $this->company->id, 'import_batch_id' => $batch->id, 'bank_account_id' => $bank->id, 'date' => $date,
                'description' => 'Made up', 'debit' => 1, 'credit' => 0, 'balance' => $balance,
            ]);
        }

        $url = "/api/companies/{$this->company->id}/payment-methods/balances";
        $rows = fn (string $query = '') => collect($this->getJson($url.$query)->assertOk()
            ->assertJsonPath('company_kind', 'personal')->json('data'))->keyBy('key');

        Sanctum::actingAs($this->admin);
        $asked = $rows('?bank=1');
        $this->assertEquals(['balance' => 700, 'date' => '2026-12-02'], $asked['main']['bank']);
        $this->assertEquals(100, $asked['main']['balance']);
        $this->assertNull($asked['cash']['bank']);
        $this->assertArrayNotHasKey('bank', $rows()['main']);

        // Somebody who may not see the bank's lines is not told by this either.
        $member = User::create([
            'name' => 'Member', 'email' => 'member@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $member->id, 'role' => 'viewer']);
        Sanctum::actingAs($member);
        $this->assertArrayNotHasKey('bank', $rows('?bank=1')['main']);
    }
}

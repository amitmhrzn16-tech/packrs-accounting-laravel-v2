<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\LiabilityEntry;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LiabilityEntryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Admin', 'email' => 'liab@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Liab Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'role' => 'company_admin']);

        Sanctum::actingAs($this->user);
    }

    public function test_add_loan_and_payable_then_list_and_filter(): void
    {
        $base = "/api/companies/{$this->company->id}/liabilities";

        $this->postJson($base, [
            'type' => 'loan_borrowed', 'counterparty' => 'Nabil Bank',
            'amount' => 500000, 'date' => '2026-07-01', 'due_date' => '2027-07-01', 'interest_rate' => 12,
        ])->assertStatus(201)->assertJsonPath('type', 'loan_borrowed');

        $this->postJson($base, [
            'type' => 'payable', 'counterparty' => 'Office Landlord',
            'amount' => 25000, 'date' => '2026-07-10',
        ])->assertStatus(201);

        $this->getJson($base)->assertOk()->assertJsonPath('total', 2);
        $this->getJson("{$base}?type=loan_borrowed")->assertOk()->assertJsonPath('total', 1);
    }

    public function test_repay_marks_entry_paid(): void
    {
        $entry = LiabilityEntry::create([
            'company_id' => $this->company->id, 'type' => 'payable', 'counterparty' => 'X',
            'amount' => 1000, 'date' => '2026-07-01', 'status' => 'outstanding', 'created_by' => $this->user->id,
        ]);

        $this->postJson("/api/companies/{$this->company->id}/liabilities/{$entry->id}/repay", [
            'paid_amount' => 1000, 'paid_date' => '2026-07-15', 'paid_payment_method' => 'bank',
        ])->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame('paid', $entry->fresh()->status);
    }
}

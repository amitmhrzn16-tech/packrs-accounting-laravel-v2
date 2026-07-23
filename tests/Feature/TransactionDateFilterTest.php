<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionDateFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_income_list_respects_start_and_end_date(): void
    {
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $user = User::create([
            'name' => 'A', 'email' => 'txfilter@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $company = Company::create([
            'name' => 'Filter Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $user->id,
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role' => 'company_admin']);

        foreach (['2026-07-01', '2026-07-15', '2026-07-31'] as $i => $d) {
            Transaction::create([
                'company_id' => $company->id, 'type' => 'income',
                'amount' => 100 + $i, 'date' => $d,
                'particulars' => "Row {$d}", 'payment_method' => 'cash',
                'status' => 'approved', 'created_by_id' => $user->id,
            ]);
        }

        Sanctum::actingAs($user);

        $res = $this->getJson("/api/companies/{$company->id}/transactions?type=income&start_date=2026-07-10&end_date=2026-07-20");
        $res->assertOk();

        $dates = collect($res->json('data'))->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10));
        $this->assertCount(1, $dates, 'Only the 2026-07-15 row should be in range.');
        $this->assertSame('2026-07-15', $dates->first());
    }
}

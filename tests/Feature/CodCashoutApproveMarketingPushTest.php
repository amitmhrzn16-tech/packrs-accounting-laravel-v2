<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Approving a COD cashout flushes it to the marketing site immediately
 * (CodCashoutController::approve → MarketingCodSync::run), instead of waiting
 * for the scheduled marketing:sync-cod-cashouts run. The push itself is
 * covered by MarketingCodSyncTest; this locks in that approve triggers it.
 */
class CodCashoutApproveMarketingPushTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC_URL = 'https://marketing.test/webhook';

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        config([
            'app.marketing_sync_url' => self::SYNC_URL,
            'app.marketing_sync_secret' => 'shh',
        ]);

        $this->user = User::create([
            'name' => 'Cashout Approver',
            'email' => 'approver@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs COD Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company,
            'logistics',
            ['banking', 'cod_cashout'],
            $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        PaymentMethod::create([
            'company_id' => $this->company->id,
            'key' => 'laxmi_sunrise_bank',
            'label' => 'Laxmi Sunrise Bank',
            'opening_balance' => 50_000,
            'is_active' => true,
        ]);

        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Acme Vendor',
            'phone' => '9811111111',
            'created_by' => $this->user->id,
        ]);
    }

    private function createPendingCashout(): CodCashout
    {
        $reference = 'COD-' . uniqid();
        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts", [
            'vendor_name' => 'Acme Vendor',
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'inside_valley_charges' => 100,
            'payment_method' => 'laxmi_sunrise_bank',
            'reference_no' => $reference,
        ])->assertCreated();

        return CodCashout::where('reference_no', $reference)->firstOrFail();
    }

    public function test_approving_a_cashout_pushes_it_to_marketing(): void
    {
        $this->actingAs($this->user);
        Http::fake(['marketing.test/*' => Http::response(['ok' => true], 200)]);

        $cashout = $this->createPendingCashout();
        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        Http::assertSent(function ($request) use ($cashout) {
            $row = $request['cod_cashouts'][0] ?? [];

            return $request->url() === self::SYNC_URL
                && $request->hasHeader('Authorization', 'Bearer shh')
                && $row['id'] === $cashout->id
                && $row['status'] === 'completed'
                && $row['vendor_phone'] === '9811111111';
        });

        $this->assertNotNull($cashout->fresh()->marketing_synced_at);
    }

    public function test_approval_succeeds_and_sends_nothing_when_marketing_unconfigured(): void
    {
        config(['app.marketing_sync_url' => '']);
        $this->actingAs($this->user);
        Http::fake();

        $cashout = $this->createPendingCashout();
        $this->postJson("/api/companies/{$this->company->id}/cod-cashouts/{$cashout->id}/approve")
            ->assertOk();

        Http::assertNothingSent();
        $this->assertNull($cashout->fresh()->marketing_synced_at);
    }
}

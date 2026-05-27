<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Locks in the external marketing-site COD lookup
 * (GET /api/marketing/cod-cashouts, gated by MarketingApiTokenMiddleware).
 *
 * The contract: caller passes vendor_name + phone; we only return cashouts
 * when BOTH agree on a real vendor in the bound company, so a wrong number
 * never leaks another vendor's settlement history.
 */
class MarketingCodCashoutLookupTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);

        config(['app.marketing_api_token' => 'mkt-test-token']);

        $this->user = User::create([
            'name' => 'Marketing Tester',
            'email' => 'mkt-tester@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Packrs Marketing Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        config(['app.marketing_api_default_company_id' => $this->company->id]);
    }

    private function makeVendor(string $name, string $phone, array $overrides = []): Vendor
    {
        return Vendor::create(array_merge([
            'company_id' => $this->company->id,
            'name' => $name,
            'phone' => $phone,
            'created_by' => $this->user->id,
        ], $overrides));
    }

    private function makeCashout(string $vendorName, string $reference): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id,
            'vendor_name' => $vendorName,
            'date' => '2026-05-01',
            'collection_amount' => 10_000,
            'cashout_amount' => 9_300,
            'commission' => 500,
            'reference_no' => $reference,
            'payment_method' => 'bank',
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);
    }

    private function get_(string $query)
    {
        return $this->withHeader('Authorization', 'Bearer mkt-test-token')
            ->getJson('/api/marketing/cod-cashouts?' . $query);
    }

    public function test_rejects_missing_token(): void
    {
        $this->getJson('/api/marketing/cod-cashouts?vendor_name=Acme&phone=9800000000')
            ->assertStatus(401);
    }

    public function test_rejects_wrong_token(): void
    {
        $this->withHeader('Authorization', 'Bearer wrong')
            ->getJson('/api/marketing/cod-cashouts?vendor_name=Acme&phone=9800000000')
            ->assertStatus(401);
    }

    public function test_requires_vendor_name_and_phone(): void
    {
        $this->withHeader('Authorization', 'Bearer mkt-test-token')
            ->getJson('/api/marketing/cod-cashouts')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['vendor_name', 'phone']);
    }

    public function test_returns_404_when_phone_does_not_match(): void
    {
        $this->makeVendor('Acme Vendor', '9800000000');

        $this->get_('vendor_name=' . urlencode('Acme Vendor') . '&phone=9811111111')
            ->assertStatus(404)
            ->assertJsonPath('vendor', null);
    }

    public function test_returns_only_matching_vendors_cashouts(): void
    {
        // Target vendor (note: lookup is case-insensitive on name).
        $this->makeVendor('Acme Vendor', '9800000000');
        $this->makeCashout('Acme Vendor', 'COD-A');
        $this->makeCashout('Acme Vendor', 'COD-B');

        // A different vendor + cashout that must NOT leak into the response.
        $this->makeVendor('Other Vendor', '9822222222');
        $this->makeCashout('Other Vendor', 'COD-X');

        $res = $this->get_('vendor_name=' . urlencode('acme vendor') . '&phone=9800000000')
            ->assertOk()
            ->assertJsonPath('vendor.name', 'Acme Vendor')
            ->assertJsonPath('vendor.phone', '9800000000');

        $refs = collect($res->json('cashouts.data'))->pluck('reference_no')->sort()->values()->all();
        $this->assertSame(['COD-A', 'COD-B'], $refs);
    }

    public function test_returns_vendor_profile_fields_for_marketing(): void
    {
        $this->makeVendor('Acme Vendor', '9800000000', [
            'contact_person' => 'Sita Rai',
            'email' => 'ops@acme.test',
            'address' => 'Kathmandu',
            'pan_vat' => '301234567',
            'vendor_type' => 'merchant',
            'payment_days' => 'Sunday,Wednesday',
            // Sensitive fields that must NOT be exposed to the marketing site.
            'bank_account_number' => '1234567890',
            'khalti_number' => '9849999999',
            'citizenship_number' => 'CTZ-001',
        ]);

        $res = $this->get_('vendor_name=' . urlencode('Acme Vendor') . '&phone=9800000000')
            ->assertOk()
            ->assertJsonPath('vendor.contact_person', 'Sita Rai')
            ->assertJsonPath('vendor.email', 'ops@acme.test')
            ->assertJsonPath('vendor.address', 'Kathmandu')
            ->assertJsonPath('vendor.pan_vat', '301234567')
            ->assertJsonPath('vendor.vendor_type', 'merchant')
            ->assertJsonPath('vendor.payment_days', ['Sunday', 'Wednesday']);

        // Banking + KYC data is deliberately withheld from the external endpoint.
        $vendor = $res->json('vendor');
        $this->assertArrayNotHasKey('bank_account_number', $vendor);
        $this->assertArrayNotHasKey('khalti_number', $vendor);
        $this->assertArrayNotHasKey('citizenship_number', $vendor);
    }

    public function test_status_filter_narrows_results(): void
    {
        $this->makeVendor('Acme Vendor', '9800000000');
        $this->makeCashout('Acme Vendor', 'COD-DONE'); // completed
        $pending = $this->makeCashout('Acme Vendor', 'COD-PENDING');
        $pending->update(['status' => 'pending']);

        $res = $this->get_('vendor_name=' . urlencode('Acme Vendor') . '&phone=9800000000&status=pending')
            ->assertOk();

        $refs = collect($res->json('cashouts.data'))->pluck('reference_no')->all();
        $this->assertSame(['COD-PENDING'], $refs);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Bidirectional vendor <-> marketing-client sync on the accounting side:
 * inbound upsert (deduped by normalized phone, no loop) and outbound push
 * (VendorObserver, default company only).
 */
class MarketingVendorSyncTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'marketing-api-token';

    private const CLIENTS_URL = 'https://marketing.test/api/webhooks/partner-clients';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);

        $this->user = User::create([
            'name' => 'Sync', 'email' => 'sync@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Default Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        config([
            'app.marketing_api_token' => self::TOKEN,
            'app.marketing_api_default_company_id' => $this->company->id,
            'app.marketing_clients_url' => self::CLIENTS_URL,
            'app.marketing_sync_secret' => 'shh',
        ]);
    }

    private function postClients(array $clients)
    {
        return $this->withToken(self::TOKEN)
            ->postJson('/api/marketing/vendors', ['clients' => $clients]);
    }

    public function test_inbound_creates_vendor_and_dedupes_by_normalized_phone(): void
    {
        Http::fake(); // outbound must stay silent (loop guard)

        $this->postClients([
            ['name' => 'Acme Vendor', 'phone' => '+977 980-1111111', 'email' => 'a@acme.test'],
        ])->assertOk()->assertJson(['created' => 1, 'updated' => 0]);

        $vendor = Vendor::where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame('9801111111', $vendor->phone_normalized);
        $this->assertSame('client', $vendor->vendor_type);

        // Same number, different format → updates in place, no duplicate.
        $this->postClients([
            ['name' => 'Acme Vendor Pvt', 'phone' => '0980-1111111'],
        ])->assertOk()->assertJson(['created' => 0, 'updated' => 1]);

        $this->assertSame(1, Vendor::where('company_id', $this->company->id)->count());
        $this->assertSame('Acme Vendor Pvt', $vendor->fresh()->name);

        // Inbound writes must NOT bounce back out to marketing.
        Http::assertNothingSent();
    }

    public function test_inbound_stores_business_type_without_touching_vendor_type(): void
    {
        Http::fake();

        $this->postClients([
            ['name' => 'Cafe Co', 'phone' => '9808881111', 'business_type' => 'Restaurant'],
        ])->assertOk()->assertJson(['created' => 1]);

        $vendor = Vendor::where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame('Restaurant', $vendor->business_type);
        $this->assertSame('client', $vendor->vendor_type); // relationship class untouched

        // A push without business_type must not wipe the stored value.
        $this->postClients([['name' => 'Cafe Co', 'phone' => '9808881111']])
            ->assertOk()->assertJson(['updated' => 1]);

        $this->assertSame('Restaurant', $vendor->fresh()->business_type);
    }

    public function test_inbound_skips_unusable_phone(): void
    {
        Http::fake();
        $this->postClients([['name' => 'No Phone', 'phone' => 'n/a']])
            ->assertOk()->assertJson(['created' => 0, 'skipped' => 1]);

        $this->assertSame(0, Vendor::count());
    }

    public function test_outbound_pushes_vendor_create_for_default_company(): void
    {
        Http::fake([self::CLIENTS_URL => Http::response(['ok' => true], 200)]);

        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Local Vendor',
            'phone' => '+977 9802223333',
            'vendor_type' => 'vendor',
            'business_type' => 'Retail',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        Http::assertSent(function ($r) {
            $row = $r['clients'][0] ?? [];

            return $r->url() === self::CLIENTS_URL
                && $r->hasHeader('Authorization', 'Bearer shh')
                && $row['name'] === 'Local Vendor'
                && $row['phone'] === '+977 9802223333'
                && $row['business_type'] === 'Retail';
        });
    }

    public function test_outbound_does_not_push_other_companies(): void
    {
        Http::fake();
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $other = Company::create([
            'name' => 'Other Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->company->created_by_id,
        ]);

        Vendor::create([
            'company_id' => $other->id, 'name' => 'Other Vendor',
            'phone' => '9805556666', 'vendor_type' => 'vendor', 'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        Http::assertNothingSent();
    }
}

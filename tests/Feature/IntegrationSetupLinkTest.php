<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\IntegrationConnection;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pairing another system to this one with a one-time link, rather than reading
 * a 64-character token off a screen and typing it into another app.
 */
class IntegrationSetupLinkTest extends TestCase
{
    use RefreshDatabase;

    private Company $courier;

    private Vendor $vendor;

    private IntegrationConnection $connection;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'setup@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->courier = Company::create([
            'name' => 'Kumari Express', 'profile' => 'logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $this->courier->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );

        $this->vendor = Vendor::create([
            'company_id' => $this->courier->id, 'name' => 'ABC Company',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $this->connection = IntegrationConnection::create([
            'company_id' => $this->courier->id,
            'vendor_id' => $this->vendor->id,
            'name' => 'ABC shop link',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        Sanctum::actingAs($this->admin);
        app()->instance('currentCompany', $this->courier);
        setPermissionsTeamId($this->courier->id);
    }

    private function issue()
    {
        return $this->postJson(
            "/api/companies/{$this->courier->id}/integrations/{$this->connection->id}/setup-link"
        );
    }

    private function claim(string $url)
    {
        return $this->postJson('/api/vendor-shop/claim/'.basename(parse_url($url, PHP_URL_PATH)));
    }

    public function test_a_link_is_issued_and_exchanges_once_for_the_credentials(): void
    {
        $res = $this->issue()->assertCreated();

        $url = $res->json('setup_url');
        $this->assertStringContainsString('/api/vendor-shop/claim/', $url);
        $this->assertNotNull($res->json('expires_at'));

        $claimed = $this->claim($url)->assertOk();

        // Everything the other system needs to configure itself.
        $this->assertSame($this->connection->fresh()->inbound_secret, $claimed->json('data.packrs_token'));
        $this->assertStringEndsWith('/api/vendor-shop', $claimed->json('data.packrs_url'));
        $this->assertSame('ABC Company', $claimed->json('data.vendor_name'));
        $this->assertSame('Kumari Express', $claimed->json('data.courier'));
        $this->assertNotEmpty($claimed->json('data.endpoints.remittances'));
    }

    public function test_a_link_cannot_be_claimed_twice(): void
    {
        $url = $this->issue()->json('setup_url');

        $this->claim($url)->assertOk();
        // Spent. A second holder of the same link gets nothing.
        $this->claim($url)->assertNotFound();
    }

    public function test_an_expired_link_is_refused(): void
    {
        $url = $this->issue()->json('setup_url');

        $this->connection->forceFill(['setup_token_expires_at' => now()->subMinute()])->save();

        $this->claim($url)->assertNotFound();
    }

    public function test_issuing_again_kills_the_previous_link(): void
    {
        $first = $this->issue()->json('setup_url');
        $second = $this->issue()->json('setup_url');

        $this->assertNotSame($first, $second);
        // Two live links would mean two people each believing theirs is the one
        // that counts.
        $this->claim($first)->assertNotFound();
        $this->claim($second)->assertOk();
    }

    public function test_an_inactive_connection_cannot_be_claimed(): void
    {
        $url = $this->issue()->json('setup_url');

        $this->connection->forceFill(['is_active' => false])->save();

        $this->claim($url)->assertNotFound();
    }

    public function test_an_unknown_link_is_refused(): void
    {
        $this->postJson('/api/vendor-shop/claim/'.str_repeat('a', 64))->assertNotFound();
    }

    public function test_the_pairing_token_is_never_serialised(): void
    {
        $this->issue();

        $body = $this->getJson("/api/companies/{$this->courier->id}/integrations")->getContent();

        $this->assertStringNotContainsString($this->connection->fresh()->setup_token, $body);
        // But the UI can still say a link is outstanding.
        $row = collect(json_decode($body, true)['data'])->firstWhere('name', 'ABC shop link');
        $this->assertTrue($row['setup_link_pending']);
    }

    public function test_claiming_records_who_took_it(): void
    {
        $url = $this->issue()->json('setup_url');
        $this->claim($url)->assertOk();

        $fresh = $this->connection->fresh();
        $this->assertNotNull($fresh->setup_claimed_at);
        $this->assertNotNull($fresh->setup_claimed_ip);
    }

    public function test_another_companys_connection_cannot_be_linked(): void
    {
        $other = Company::create([
            'name' => 'Other Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        // Give the user real access to that company, so this tests connection
        // isolation rather than just company access.
        CompanyUser::firstOrCreate(
            ['company_id' => $other->id, 'user_id' => $this->admin->id],
            ['role' => 'company_admin'],
        );
        app()->instance('currentCompany', $other);
        setPermissionsTeamId($other->id);

        // The connection belongs to Kumari; another company cannot mint a
        // pairing link for it.
        $this->postJson("/api/companies/{$other->id}/integrations/{$this->connection->id}/setup-link")
            ->assertStatus(404);
    }
}

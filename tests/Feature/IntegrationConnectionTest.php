<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Integrations\IntegrationSync;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Connecting a company to an outside system: push out on change, accept their
 * webhook, pull their list on demand — and never let any of it cross companies.
 */
class IntegrationConnectionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->user = User::create([
            'name' => 'Integrator', 'email' => 'integrations@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $this->company = Company::create([
            'name' => 'Connected Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->user->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', [], $this->user,
        );
        $this->user->assignRole('Owner');
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'role' => 'company_admin',
        ]);

        Sanctum::actingAs($this->user);
    }

    private function connection(array $overrides = []): IntegrationConnection
    {
        return IntegrationConnection::create(array_merge([
            'company_id' => $this->company->id,
            'name' => 'Partner System',
            'target_url' => 'https://partner.example/api',
            'signing_secret' => 'shared-key',
            'modules' => ['vendors'],
            'push_enabled' => true,
            'pull_enabled' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
        ], $overrides));
    }

    public function test_creating_a_connection_returns_the_webhook_url_and_signing_secret_once(): void
    {
        $res = $this->postJson("/api/companies/{$this->company->id}/integrations", [
            'name' => 'Partner System',
            'target_url' => 'https://partner.example/api',
            'modules' => ['vendors'],
            'is_active' => true,
        ]);

        $res->assertCreated();
        $this->assertStringContainsString('/api/integrations/', $res->json('inbound_url'));
        $this->assertStringEndsWith('/webhook', $res->json('inbound_url'));
        $this->assertNotEmpty($res->json('signing_secret'));

        // Never again after that one response.
        $list = $this->getJson("/api/companies/{$this->company->id}/integrations");
        $list->assertOk();
        $this->assertArrayNotHasKey('signing_secret', $list->json('data.0'));
        $this->assertTrue($list->json('data.0.has_signing_secret'));
    }

    public function test_an_unknown_module_is_rejected(): void
    {
        $this->postJson("/api/companies/{$this->company->id}/integrations", [
            'name' => 'Bad', 'modules' => ['general_ledger'],
        ])->assertStatus(422);
    }

    public function test_saving_a_vendor_pushes_it_to_the_partner(): void
    {
        Http::fake(['partner.example/*' => Http::response(['ok' => true], 200)]);
        $connection = $this->connection();

        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Kathmandu Fuel',
            'phone' => '9800000001',
            'created_by' => $this->user->id,
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://partner.example/api/vendors'
                && $request['module'] === 'vendors'
                && $request['record']['name'] === 'Kathmandu Fuel';
        });

        $this->assertDatabaseHas('integration_events', [
            'connection_id' => $connection->id,
            'direction' => IntegrationEvent::DIRECTION_PUSH,
            'status' => IntegrationEvent::STATUS_OK,
        ]);
    }

    /** Bank details and citizenship numbers are not the partner's business. */
    public function test_the_push_payload_carries_only_whitelisted_fields(): void
    {
        Http::fake(['partner.example/*' => Http::response([], 200)]);
        $this->connection();

        Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Sensitive Supplier',
            'phone' => '9800000002',
            'bank_account_number' => '1234567890',
            'citizenship_number' => '77-88-99',
            'created_by' => $this->user->id,
        ]);

        Http::assertSent(function ($request) {
            $record = $request['record'];

            return ! array_key_exists('bank_account_number', $record)
                && ! array_key_exists('citizenship_number', $record);
        });
    }

    public function test_a_partner_being_down_does_not_break_the_save(): void
    {
        Http::fake(['partner.example/*' => Http::response('gateway blew up', 502)]);
        $connection = $this->connection();

        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Still Saved',
            'phone' => '9800000003',
            'created_by' => $this->user->id,
        ]);

        $this->assertDatabaseHas('vendors', ['id' => $vendor->id, 'name' => 'Still Saved']);
        $this->assertDatabaseHas('integration_events', [
            'connection_id' => $connection->id,
            'status' => IntegrationEvent::STATUS_FAILED,
            'http_status' => 502,
        ]);
    }

    public function test_a_signed_webhook_creates_the_vendor(): void
    {
        $connection = $this->connection();
        $body = ['module' => 'vendors', 'action' => 'upsert', 'record' => [
            'name' => 'Inbound Supplier', 'phone' => '9811111111', 'phone_normalized' => '9811111111',
        ]];

        $this->postJson(
            "/api/integrations/{$connection->inbound_secret}/webhook",
            $body,
            [IntegrationSync::SIGNATURE_HEADER => hash_hmac('sha256', json_encode($body), 'shared-key')]
        )->assertOk()->assertJson(['applied' => 1]);

        $this->assertDatabaseHas('vendors', [
            'company_id' => $this->company->id,
            'name' => 'Inbound Supplier',
        ]);
    }

    public function test_a_webhook_with_a_bad_signature_is_rejected(): void
    {
        $connection = $this->connection();

        $this->postJson(
            "/api/integrations/{$connection->inbound_secret}/webhook",
            ['module' => 'vendors', 'record' => ['name' => 'Forged', 'phone_normalized' => '9812222222']],
            [IntegrationSync::SIGNATURE_HEADER => 'nonsense']
        )->assertStatus(401);

        $this->assertDatabaseMissing('vendors', ['name' => 'Forged']);
    }

    public function test_a_webhook_is_refused_when_the_connection_has_no_signing_key(): void
    {
        // Fail closed: with no signing key the URL secret alone is not proof.
        $connection = $this->connection(['signing_secret' => null]);

        $this->postJson("/api/integrations/{$connection->inbound_secret}/webhook", [
            'module' => 'vendors', 'record' => ['name' => 'Unsigned', 'phone_normalized' => '9819999999'],
        ])->assertStatus(401);

        $this->assertDatabaseMissing('vendors', ['name' => 'Unsigned']);
    }

    public function test_an_unknown_secret_is_a_404(): void
    {
        $this->postJson('/api/integrations/'.str_repeat('a', 64).'/webhook', ['module' => 'vendors'])
            ->assertNotFound();
    }

    public function test_an_inactive_connection_stops_accepting_webhooks(): void
    {
        $connection = $this->connection(['is_active' => false, 'signing_secret' => null]);

        $this->postJson("/api/integrations/{$connection->inbound_secret}/webhook", [
            'module' => 'vendors', 'record' => ['name' => 'Nope', 'phone_normalized' => '9813333333'],
        ])->assertNotFound();
    }

    public function test_a_module_not_enabled_on_the_connection_is_refused(): void
    {
        $connection = $this->connection(['modules' => ['customers']]);
        $body = ['module' => 'vendors', 'record' => ['name' => 'Wrong Module', 'phone_normalized' => '9814444444']];

        $this->postJson(
            "/api/integrations/{$connection->inbound_secret}/webhook",
            $body,
            [IntegrationSync::SIGNATURE_HEADER => hash_hmac('sha256', json_encode($body), 'shared-key')]
        )->assertStatus(422);

        $this->assertDatabaseMissing('vendors', ['name' => 'Wrong Module']);
    }

    /**
     * The loop guard. Applying their record must not bounce it straight back,
     * or the two systems talk to each other until someone notices the bill.
     */
    public function test_an_inbound_record_is_not_pushed_back_to_the_sender(): void
    {
        Http::fake(['partner.example/*' => Http::response([], 200)]);
        $connection = $this->connection();
        $body = ['module' => 'vendors', 'action' => 'upsert',
            'record' => ['name' => 'Echo Test', 'phone_normalized' => '9815555555']];

        $this->postJson(
            "/api/integrations/{$connection->inbound_secret}/webhook",
            $body,
            [IntegrationSync::SIGNATURE_HEADER => hash_hmac('sha256', json_encode($body), 'shared-key')]
        )->assertOk();

        Http::assertNothingSent();
    }

    public function test_pull_fetches_and_upserts_without_duplicating(): void
    {
        Http::fake(['partner.example/api/vendors' => Http::response([
            'data' => [
                ['name' => 'Pulled One', 'phone_normalized' => '9816666666', 'phone' => '9816666666'],
                ['name' => 'Pulled Two', 'phone_normalized' => '9817777777', 'phone' => '9817777777'],
            ],
        ], 200)]);

        $connection = $this->connection();

        $this->postJson("/api/companies/{$this->company->id}/integrations/{$connection->id}/pull")
            ->assertOk()->assertJson(['pulled' => 2]);

        $this->assertSame(2, Vendor::where('company_id', $this->company->id)->count());

        // Same payload again: matched on phone_normalized, so still two.
        $this->postJson("/api/companies/{$this->company->id}/integrations/{$connection->id}/pull")->assertOk();
        $this->assertSame(2, Vendor::where('company_id', $this->company->id)->count());
    }

    public function test_a_pulled_record_lands_on_the_connections_company_only(): void
    {
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $other = Company::create([
            'name' => 'Other Co', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);

        Http::fake(['partner.example/api/vendors' => Http::response([
            // A payload naming someone else's company must not be honoured —
            // company_id isn't a syncable field, so it can't be written.
            ['name' => 'Cross Tenant', 'phone_normalized' => '9818888888', 'company_id' => $other->id],
        ], 200)]);

        $connection = $this->connection();
        $this->postJson("/api/companies/{$this->company->id}/integrations/{$connection->id}/pull")->assertOk();

        $this->assertDatabaseHas('vendors', ['name' => 'Cross Tenant', 'company_id' => $this->company->id]);
        $this->assertSame(0, Vendor::where('company_id', $other->id)->count());
    }

    public function test_another_companys_connection_is_not_reachable(): void
    {
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        $other = Company::create([
            'name' => 'Someone Else', 'base_currency_id' => $npr->id, 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->user->id,
        ]);
        $theirs = $this->connection(['company_id' => $other->id]);

        $this->putJson("/api/companies/{$this->company->id}/integrations/{$theirs->id}", ['name' => 'Hijacked'])
            ->assertNotFound();
    }

    public function test_rotating_replaces_both_secrets(): void
    {
        $connection = $this->connection();
        $before = $connection->inbound_secret;

        $res = $this->postJson("/api/companies/{$this->company->id}/integrations/{$connection->id}/rotate");
        $res->assertOk();

        $this->assertNotEmpty($res->json('signing_secret'));
        $this->assertNotSame($before, $connection->fresh()->inbound_secret);

        // The old URL stops working immediately.
        $this->postJson("/api/integrations/{$before}/webhook", ['module' => 'vendors'])->assertNotFound();
    }

    public function test_the_inbound_secret_is_encrypted_at_rest_and_found_by_hash(): void
    {
        $connection = $this->connection();
        $plain = $connection->inbound_secret;

        // The stored value is not the plaintext the partner holds.
        $raw = \DB::table('integration_connections')->where('id', $connection->id)->value('inbound_secret');
        $this->assertNotSame($plain, $raw);

        // And the webhook still resolves it, now by the hash of that plaintext.
        $this->assertSame(
            $connection->id,
            IntegrationConnection::where('inbound_secret_hash', hash('sha256', $plain))->value('id'),
        );
    }

    public function test_the_signing_secret_is_encrypted_at_rest(): void
    {
        $connection = $this->connection();

        $raw = \DB::table('integration_connections')->where('id', $connection->id)->value('signing_secret');
        $this->assertNotSame('shared-key', $raw);
        $this->assertSame('shared-key', $connection->fresh()->signing_secret);
    }
}

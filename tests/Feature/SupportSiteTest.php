<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\GroupProblem;
use App\Models\LabelClient;
use App\Models\McpConnection;
use App\Models\NcmOrder;
use App\Models\TrackedParcel;
use App\Models\User;
use App\Models\VendorFigures;
use App\Models\VendorParcel;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** What the support system may read with its own key. Every shop and parcel is made up. */
class SupportSiteTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);
        $this->admin = $this->person('admin@example.test');
        $this->company = Company::create(['name' => 'Sample Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        $this->key = McpConnection::issue($this->company->id, $this->admin->id, 'Support', $this->admin->id, McpConnection::SUPPORT_SITE)['token'];
    }

    private function person(string $email): User
    {
        return User::create(['name' => 'Sample', 'email' => $email, 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'user', 'password_changed_at' => now()]);
    }

    private function ask(string $path, ?string $key = null)
    {
        return $this->withToken($key ?? $this->key)->getJson("/api/support/{$path}");
    }

    public function test_only_this_key_opens_it_and_it_opens_nothing_else(): void
    {
        $this->getJson('/api/support/vendors')->assertUnauthorized();
        $books = McpConnection::issue($this->company->id, $this->admin->id, 'Claude')['token'];
        $this->ask('vendors', $books)->assertUnauthorized();
        $this->ask('vendors', 'wrong')->assertUnauthorized();
        $this->ask('vendors')->assertOk();

        $this->withToken($this->key)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->withToken($this->key)->getJson('/api/marketing/vendor-figures')->assertStatus(401);
        $this->withToken($this->key)->getJson("/api/companies/{$this->company->id}/mcp-connections")->assertUnauthorized();
    }

    public function test_it_ends_when_it_is_revoked_or_its_admin_is_no_admin(): void
    {
        CompanyUser::where('user_id', $this->admin->id)->update(['role' => 'user']);
        $this->ask('vendors')->assertForbidden();
        CompanyUser::where('user_id', $this->admin->id)->update(['role' => 'company_admin']);
        $this->ask('vendors')->assertOk();
        McpConnection::query()->update(['is_active' => false]);
        $this->ask('vendors')->assertUnauthorized();
    }

    public function test_an_admin_makes_it_in_settings_and_it_never_writes(): void
    {
        $clerk = $this->person('clerk@example.test');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'user']);
        $url = "/api/companies/{$this->company->id}/mcp-connections";
        $this->actingAs($clerk)->postJson($url, ['name' => 'Mine', 'scope' => 'support_site'])->assertForbidden();

        $made = $this->actingAs($this->admin)->postJson($url, ['name' => 'Support', 'scope' => 'support_site'])->assertCreated();
        $made->assertJsonPath('tools', [])->assertJsonPath('allowed_count', 0);
        $this->actingAs($this->admin)->postJson("{$url}/{$made->json('id')}/writing", ['enabled' => true])->assertStatus(422);
        $this->assertFalse(McpConnection::find($made->json('id'))->can_write);
        app('auth')->forgetGuards();
        $this->ask('vendors', $made->json('token'))->assertOk();
    }

    public function test_vendors_come_with_their_figures_and_what_they_raised_in_their_group(): void
    {
        $this->ask('vendors')->assertJsonPath('read_at', null);
        // Asking is what makes accounting read the DMS and the Mac read the groups.
        $kept = VendorFigures::where('company_id', $this->company->id)->firstOrFail();
        $this->assertNotNull($kept->problems_asked_at);
        $kept->update(['lines' => [['name' => 'Mint Leaf', 'phone' => '9800000021', 'parcels' => 40, 'cod_delivered' => 15000.0]], 'read_at' => now()]);
        $group = LabelClient::create(['company_id' => $this->company->id, 'chat_key' => '120363000000000001@g.us', 'chat_name' => 'Mint leaf payment']);
        GroupProblem::create(['company_id' => $this->company->id, 'label_client_id' => $group->id, 'kind' => 'cod', 'times' => 2, 'said_at' => now()->subHour(), 'parcels' => ['OZLDI9MH']]);

        $this->ask('vendors')->assertJsonPath('vendors.0.name', 'Mint Leaf')->assertJsonPath('groups.list.0.vendor', 'Mint Leaf')
            ->assertJsonPath('groups.list.0.kind', 'cod')->assertJsonPath('groups.list.0.parcels', ['OZLDI9MH']);
    }

    public function test_parcels_by_number_say_where_they_are_and_nothing_about_the_customer(): void
    {
        $id = $this->company->id;
        foreach (['9800000031', '9800000032'] as $phone) {
            TrackedParcel::create(['company_id' => $id, 'package_number' => 'OZLDI9MH', 'phone' => $phone, 'shop' => 'Mint Leaf', 'status' => 'In Transit', 'changed_on' => '2026-12-24', 'since' => '2026-12-23', 'booked_on' => '2026-12-22']);
        }
        VendorParcel::create(['company_id' => $id, 'package_number' => 'OZLDI9MH', 'vendor_key' => 'mint leaf', 'status' => 'In Transit', 'since' => '2026-12-23', 'is_open' => true, 'cod' => 2950]);
        NcmOrder::create(['company_id' => $id, 'ncm_order_id' => '700001', 'vendor_order_ref' => 'OZLDI9MH', 'destination_branch' => 'POKHARA', 'ncm_status' => 'Arrived 25/12/2026']);
        $other = Company::create(['name' => 'Another', 'base_currency_id' => $this->company->base_currency_id, 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id]);
        VendorParcel::create(['company_id' => $other->id, 'package_number' => 'PSGJV8SV', 'vendor_key' => 'x', 'status' => 'Delivered', 'since' => '2026-12-23', 'cod' => 1]);

        $answer = $this->ask('parcels?numbers='.urlencode("ozldi9mh, PSGJV8SV NOTREAL1 9800000031'"))->assertOk();
        $answer->assertJsonCount(1, 'parcels')->assertJson(['parcels' => [['number' => 'OZLDI9MH', 'shop' => 'Mint Leaf', 'since' => '2026-12-23', 'cod' => 2950, 'ncm_branch' => 'POKHARA', 'ncm_status' => 'Arrived', 'ncm_on' => '2026-12-25']]]);
        $this->assertStringNotContainsString('98000000', $answer->getContent());
        $this->ask('parcels')->assertOk()->assertJsonPath('parcels', []);
    }
}

<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorKey;
use App\Models\VendorKeyUse;
use App\Services\Vendors\Keys\VendorTools;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** A vendor's key opens the ticked tools for its own records, and nothing else. Every shop here is made up. */
class VendorKeyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Vendor $sita;

    private Vendor $hari;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class]);
        $this->admin = $this->person('admin@example.test');
        $this->company = Company::create(['name' => 'Sample Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        $this->sita = $this->vendor('Sita Fashion');
        $this->hari = $this->vendor('Hari Shoes');
        $this->parcel('SITA0001', 'Sita Fashion', 1500);
        $this->parcel('HARI0001', 'Hari Shoes', 9000);
    }

    public function test_only_an_admin_makes_a_key_and_it_is_shown_once(): void
    {
        $clerk = $this->person('clerk@example.test');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'user']);
        $this->actingAs($clerk)->postJson($this->url(), ['vendor_id' => $this->sita->id, 'name' => 'Shop'])->assertForbidden();
        $this->actingAs($clerk)->getJson($this->url())->assertForbidden();

        $made = $this->actingAs($this->admin)->postJson($this->url(), ['vendor_id' => $this->sita->id, 'name' => 'Shop'])->assertCreated()->json();
        $this->assertSame([], $made['tools']);
        $this->assertDatabaseMissing('vendor_keys', ['token_hash' => $made['token']]);
        $this->assertStringNotContainsString($made['token'], $this->actingAs($this->admin)->getJson($this->url())->assertOk()->getContent());
    }

    public function test_a_new_company_is_a_vendor_record_without_books_or_a_login(): void
    {
        $before = [Company::count(), User::count()];
        $this->actingAs($this->admin)->postJson($this->url(), ['new_vendor' => ['name' => 'Gita Crafts'], 'name' => 'Shop'])->assertCreated();
        $this->assertSame($before, [Company::count(), User::count()]);
        $this->assertNull(Vendor::where('name', 'Gita Crafts')->sole()->portal_company_id);
        $this->actingAs($this->admin)->postJson($this->url(), ['new_vendor' => ['name' => ' gita crafts '], 'name' => 'Again'])->assertStatus(422);
    }

    public function test_it_does_only_what_was_ticked(): void
    {
        $token = $this->key($this->sita, []);
        foreach (VendorTools::all() as $name => $tool) {
            $this->withToken($token)->json($tool['writes'] ? 'POST' : 'GET', "/api/vendor/tools/{$name}")->assertForbidden();
        }
        $this->withToken($token)->getJson('/api/vendor/tools/bank_accounts')->assertForbidden();
        $this->assertSame(count(VendorTools::all()) + 1, VendorKeyUse::where('outcome', 'not_allowed')->count());
    }

    public function test_it_opens_no_screen_and_no_other_door(): void
    {
        $token = $this->key($this->sita, array_keys(VendorTools::all()));
        $this->withToken($token)->getJson("/api/companies/{$this->company->id}/vendors")->assertUnauthorized();
        $this->withToken($token)->getJson('/api/support/vendors')->assertUnauthorized();
        $this->withToken($token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->withToken($token)->getJson('/api/vendor-shop/get_cod_cashouts')->assertUnauthorized();
    }

    public function test_a_vendor_sees_only_its_own(): void
    {
        $this->cashout('Sita Fashion', 1400);
        $this->cashout('Hari Shoes', 8800);
        $token = $this->key($this->sita, array_keys(VendorTools::all()));

        $this->assertSame(['SITA0001'], array_column($this->ask($token, 'my_parcels')->assertOk()->json('rows'), 'number'));
        $this->ask($token, 'find_parcel', ['number' => 'HARI0001'])->assertNotFound();
        $this->ask($token, 'my_cod')->assertOk()->assertJson(['cod_collected' => 1500, 'paid_to_you' => 1400]);
        $this->assertCount(1, $this->ask($token, 'my_payments')->assertOk()->json('rows'));
    }

    public function test_two_vendors_with_one_name_see_no_money(): void
    {
        $this->cashout('Sita Fashion', 1400);
        $this->vendor('sita fashion ');
        $token = $this->key($this->sita, array_keys(VendorTools::all()));
        $this->ask($token, 'my_payments')->assertStatus(409);
        $this->ask($token, 'my_cod')->assertStatus(409);
        $this->assertSame(0, $this->ask($token, 'my_parcels')->assertOk()->json('total'));
    }

    public function test_an_order_cannot_be_written_on_another_vendors_parcel(): void
    {
        $token = $this->key($this->sita, ['send_orders']);
        $this->withToken($token)->postJson('/api/vendor/tools/send_orders', ['orders' => [
            ['order_serial_no' => 'S-1', 'package_number' => 'SITA0001'], ['order_serial_no' => 'S-2', 'package_number' => 'HARI0001'],
        ]])->assertOk()->assertJson(['received' => 2, 'parcels_linked' => 1]);
        $this->assertNull(DmsPackage::where('package_number', 'HARI0001')->value('order_ref'));
        $this->withToken($token)->getJson('/api/vendor/tools/send_orders')->assertStatus(405);
    }

    public function test_pausing_replacing_ending_and_the_daily_limit(): void
    {
        $token = $this->key($this->sita, ['my_parcels'], 2);
        $key = VendorKey::sole();
        $this->ask($token, 'my_parcels')->assertOk();
        $this->ask($token, 'my_parcels')->assertOk();
        $this->ask($token, 'my_parcels')->assertStatus(429);

        $this->actingAs($this->admin)->putJson($this->url("/{$key->id}"), ['paused' => true, 'daily_limit' => 50])->assertOk();
        $this->ask($token, 'my_parcels')->assertUnauthorized();
        $this->actingAs($this->admin)->putJson($this->url("/{$key->id}"), ['paused' => false])->assertOk();
        $this->ask($token, 'my_parcels')->assertOk();

        $new = $this->actingAs($this->admin)->postJson($this->url("/{$key->id}/replace"))->assertOk()->json('token');
        $this->ask($token, 'my_parcels')->assertUnauthorized();
        $this->ask($new, 'my_parcels')->assertOk();
        $this->actingAs($this->admin)->postJson($this->url("/{$key->id}/end"))->assertOk();
        $this->ask($new, 'my_parcels')->assertUnauthorized();
    }

    public function test_the_vendors_own_claude_is_offered_the_same_tools(): void
    {
        $token = $this->key($this->sita, ['find_parcel']);
        $rpc = fn (string $method, array $params = []) => $this->withToken($token)
            ->postJson('/api/vendor/claude', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk()->json('result');

        $this->assertSame(['find_parcel'], array_column($rpc('tools/list')['tools'], 'name'));
        $this->assertStringContainsString('SITA0001', $rpc('tools/call', ['name' => 'find_parcel', 'arguments' => ['number' => 'SITA0001']])['content'][0]['text']);
        $this->assertTrue($rpc('tools/call', ['name' => 'my_payments'])['isError']);
    }

    private function url(string $rest = ''): string
    {
        return "/api/companies/{$this->company->id}/vendor-keys{$rest}";
    }

    private function key(Vendor $vendor, array $tools, int $limit = 1000): string
    {
        $key = new VendorKey(['company_id' => $this->company->id, 'vendor_id' => $vendor->id, 'name' => 'Shop', 'tools' => $tools, 'daily_limit' => $limit]);
        $token = $key->renew();
        $key->save();

        return $token;
    }

    private function ask(string $token, string $tool, array $input = [])
    {
        return $this->withToken($token)->getJson("/api/vendor/tools/{$tool}?".http_build_query($input));
    }

    private function person(string $email): User
    {
        return User::create(['name' => 'Sample', 'email' => $email, 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'user', 'password_changed_at' => now()]);
    }

    private function vendor(string $name): Vendor
    {
        return Vendor::create(['company_id' => $this->company->id, 'name' => $name, 'is_active' => true, 'created_by' => $this->admin->id]);
    }

    private function parcel(string $number, string $shop, int $cod): void
    {
        DmsPackage::create(['company_id' => $this->company->id, 'package_number' => $number, 'vendor_name' => $shop, 'status' => 'Delivered',
            'cod_amount' => $cod, 'delivery_charge' => 100, 'created_date' => now()->subDays(3)->toDateString(), 'delivery_date' => now()->subDays(2)->toDateString()]);
    }

    private function cashout(string $shop, int $paid): void
    {
        CodCashout::create(['company_id' => $this->company->id, 'vendor_name' => $shop, 'date' => now()->subDay()->toDateString(), 'collection_amount' => $paid + 100,
            'cashout_amount' => $paid, 'total_cod_payment' => $paid, 'payment_method' => 'bank', 'reference_no' => 'R-'.$shop, 'status' => 'completed', 'created_by' => $this->admin->id]);
    }
}

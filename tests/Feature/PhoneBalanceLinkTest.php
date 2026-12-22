<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\ContraEntry;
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

/** The private link a phone widget reads balances from. Everything here is made up. */
class PhoneBalanceLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $shop;

    private Company $own;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->person('Owner', 'super_admin');
        $this->shop = $this->company('A shop', 'retail');
        $this->own = $this->company('Own money', 'personal');
    }

    private function person(string $name, string $role): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@phone.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function company(string $name, string $kind, bool $theirs = true): Company
    {
        $company = Company::create([
            'name' => $name, 'profile' => $kind, 'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'created_by_id' => $this->owner->id,
        ]);
        if ($theirs) {
            CompanyUser::create(['company_id' => $company->id, 'user_id' => $this->owner->id, 'role' => 'company_admin']);
        }

        return $company;
    }

    private function account(Company $company, string $key, string $label, float $opening, ?string $bank = null): void
    {
        PaymentMethod::create([
            'company_id' => $company->id, 'key' => $key, 'label' => $label,
            'opening_balance' => $opening, 'is_active' => true, 'bank_account_id' => $bank,
        ]);
    }

    private function makeLink(): string
    {
        Sanctum::actingAs($this->owner);

        return parse_url($this->postJson('/api/user/phone-link')->assertOk()->json('url'), PHP_URL_PATH);
    }

    public function test_it_shows_one_company_at_a_time_their_own_first(): void
    {
        $bank = BankAccount::create([
            'company_id' => $this->own->id, 'account_name' => 'Main', 'account_number' => '0009998887776', 'bank_name' => 'First Bank',
        ]);
        $this->account($this->own, 'cash', 'Cash', 50);
        $this->account($this->own, 'first', 'First Bank', 1000, $bank->id);
        $this->account($this->shop, 'till', 'Till', 77);
        $batch = ImportBatch::create([
            'company_id' => $this->own->id, 'file_name' => 'x.csv', 'file_type' => 'csv', 'imported_by' => $this->owner->id,
        ]);
        BankTransaction::create([
            'company_id' => $this->own->id, 'import_batch_id' => $batch->id, 'bank_account_id' => $bank->id,
            'date' => '2026-12-01', 'description' => 'Private words', 'debit' => 1, 'credit' => 0, 'balance' => 640.5,
        ]);
        ContraEntry::create([
            'company_id' => $this->own->id, 'date' => '2026-12-02', 'reference' => 'Secret note',
            'from_method' => 'first', 'to_method' => 'cash', 'amount' => 200, 'created_by' => $this->owner->id,
        ]);
        $this->company('Somebody else', 'retail', false);

        $path = $this->makeLink();
        $answer = $this->getJson($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $answer->assertJsonPath('company', $this->own->id);
        $this->assertSame(['Own money', 'A shop'], array_column($answer->json('companies'), 'name'));
        $this->assertEquals([
            ['name' => 'First Bank', 'balance' => 800, 'bank' => 640.5, 'bankOn' => '2026-12-01'],
            ['name' => 'Cash', 'balance' => 250, 'bank' => null, 'bankOn' => null],
        ], $answer->json('accounts'));
        $this->assertEquals(['on' => '2026-12-02', 'from' => 'First Bank', 'to' => 'Cash', 'amount' => 200],
            array_diff_key($answer->json('transfers.0'), ['id' => 1]));
        foreach (['0009998887776', 'Private words', 'Secret note', 'phone.example.test'] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }

        $this->getJson("{$path}?company={$this->shop->id}")->assertOk()
            ->assertJsonPath('company', $this->shop->id)->assertJsonPath('accounts.0.name', 'Till');
        // One that is not theirs is never answered for.
        $other = Company::where('name', 'Somebody else')->value('id');
        $this->getJson("{$path}?company={$other}")->assertOk()->assertJsonPath('company', $this->own->id);
    }

    public function test_replacing_and_switching_off_end_a_link(): void
    {
        $first = $this->makeLink();
        $second = $this->makeLink();
        $this->getJson($first)->assertNotFound();
        $this->getJson($second)->assertOk();

        $this->putJson('/api/user/phone-link', ['enabled' => false])->assertOk()->assertJsonPath('link.enabled', false);
        $this->getJson($second)->assertNotFound();
        $this->putJson('/api/user/phone-link', ['enabled' => true])->assertOk();
        $this->getJson($second)->assertOk();
        $this->assertStringNotContainsString(basename($second), $this->getJson('/api/user/phone-link')->assertOk()->getContent());
    }

    public function test_it_stops_with_its_owners_access(): void
    {
        $path = $this->makeLink();
        CompanyUser::where('company_id', $this->own->id)->delete();
        $this->getJson("{$path}?company={$this->own->id}")->assertOk()->assertJsonPath('company', $this->shop->id);

        $this->owner->forceFill(['role' => 'viewer'])->save();
        $this->getJson($path)->assertNotFound();
        $this->owner->forceFill(['role' => 'super_admin'])->save();
        $this->getJson($path)->assertOk();
        $this->owner->delete();
        $this->getJson($path)->assertNotFound();
    }

    public function test_only_a_super_admin_can_make_one(): void
    {
        Sanctum::actingAs($this->person('Clerk', 'accountant'));
        $this->getJson('/api/user/phone-link')->assertForbidden();
        $this->postJson('/api/user/phone-link')->assertForbidden();
        $this->putJson('/api/user/phone-link', ['enabled' => true])->assertForbidden();
        $this->getJson('/api/phone/balances/not-a-link')->assertNotFound();
    }

    public function test_the_example_link_shows_made_up_figures_in_the_same_shape(): void
    {
        $this->account($this->own, 'cash', 'Cash', 50);
        $this->account($this->own, 'first', 'First Bank', 10);
        ContraEntry::create([
            'company_id' => $this->own->id, 'date' => '2026-12-02', 'from_method' => 'first', 'to_method' => 'cash',
            'amount' => 5, 'created_by' => $this->owner->id,
        ]);
        $real = $this->getJson($this->makeLink())->json();
        $example = $this->getJson('/api/phone/balances/demo?company=two')->assertOk()->assertJsonPath('company', 'two')->json();

        $this->assertSame(array_keys($real), array_keys($example));
        foreach (['companies', 'accounts', 'transfers'] as $list) {
            $this->assertEqualsCanonicalizing(array_keys($real[$list][0]), array_keys($example[$list][0]));
        }
        $this->getJson('/api/phone/balances/demo')->assertOk()->assertJsonPath('company', 'one')
            ->assertDontSee('Own money');
    }
}

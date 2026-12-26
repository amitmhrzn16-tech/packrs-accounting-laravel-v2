<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\NewVendorRequest;
use App\Models\NewVendorSetting;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A vendor typed once in marketing, made here and in the DMS: once, with the
 * right role, and with a person told when it stops. The DMS is a small stand-in
 * with the fields and choices of its real "Add User" form.
 */
class NewVendorTest extends TestCase
{
    use RefreshDatabase;

    private const VENDOR = ['shop' => 'Sample Threads', 'firstName' => 'Test', 'lastName' => 'Owner', 'phone' => '+977 980-0000099',
        'email' => 'threads@example.com', 'city' => 'Lalitpur', 'branch' => 'Head Office', 'kind' => 'Clothing', 'address' => 'Sample Marg 1'];

    private Company $company;

    private User $admin;

    /** @var array<int, array<string, string>> the stand-in's users */
    private array $dms;

    /** @var list<array<string, string>> every form sent to it */
    private array $sent = [];

    /** saves, silent (saves without answering), lost (neither), down, changed, no role or no search */
    private string $panel = 'saves';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Sleep::fake();
        $this->admin = User::create(['name' => 'Admin', 'email' => 'new-vendors@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now()]);
        $this->company = Company::create(['name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1']);
        config(['app.marketing_api_token' => 'made-up', 'app.marketing_api_default_company_id' => $this->company->id,
            'app.marketing_clients_url' => 'https://marketing.example.test/clients']);
        $this->mode('live');

        $this->dms = [
            11 => ['vendor_name' => 'Old Sample Shop (Head Office)', 'mobile_number' => '9800000011', 'email' => 'old@example.com', 'user_role' => '5'],
            12 => ['vendor_name' => '', 'mobile_number' => '9800000012', 'email' => 'rider@example.com', 'user_role' => '7'],
        ];
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->panel($r));
    }

    private function mode(string $mode): void
    {
        NewVendorSetting::updateOrCreate(['company_id' => $this->company->id], ['mode' => $mode, 'choices_read_at' => now()]);
    }

    private function panel(Request $r): mixed
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/dmsadmin/login') {
            return Http::response('<form action="/dmsadmin/account/userLogin" method="post"><input name="username"><input type="password" name="password"></form>');
        }
        if ($path === '/dmsadmin/account/userLogin') {
            return Http::response('<h1>Dashboard</h1><a href="/dmsadmin/logout">Logout</a>');
        }
        if ($this->panel === 'down') {
            return Http::response('bad gateway', 502);
        }
        if ($path === '/dmsadmin/users/add') {
            return $r->method() === 'POST' ? $this->taken($this->read($r)) : Http::response($this->form());
        }
        $this->assertSame('/dmsadmin/users', $path);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $rows = '';
        foreach ($this->dms as $id => $u) {
            if ($this->panel !== 'no search' && ((isset($q['mobile_number']) && $u['mobile_number'] !== $q['mobile_number'])
                || (isset($q['email']) && $u['email'] !== $q['email'])
                || (isset($q['vendor']) && stripos($u['vendor_name'], $q['vendor']) === false))) {
                continue;
            }
            $role = $u['user_role'] === '5' ? 'Vendor' : 'Rider';
            $rows .= "<tr><td>1</td><td>Head Office</td><td>x</td><td>{$role}</td><td>".e($u['vendor_name'])."</td><td>{$u['mobile_number']}</td><td>{$u['email']}</td><td>1 Dec</td><td>Active</td><td><a href=\"https://dms.example.test/dmsadmin/users/edit/{$id}\">Edit</a></td></tr>";
        }

        return Http::response('<table><thead><tr><th>S.no.</th><th>Branch</th><th>Name</th><th>User Role</th><th>Vendor Name</th><th>Mobile Number</th><th>Email</th><th>Submitted Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>'
            .($rows ?: '<tr><td colspan="10">No Users Found</td></tr>').'</tbody></table>');
    }

    /** What PHP on the other side would make of it: nothing, when the header doesn't fit the body. */
    private function read(Request $r): array
    {
        if (! preg_match('/^multipart\/form-data; boundary=(.+)$/', implode(', ', $r->header('Content-Type')), $m)) {
            return [];
        }
        $form = [];
        foreach (explode("--{$m[1]}", $r->body()) as $part) {
            if (preg_match('/ name="([^"]+)"(; filename="[^"]*")?.*?\r\n\r\n(.*)\r\n$/s', $part, $p)) {
                $form[$p[1]] = ($p[2] === '' ? '' : 'file:').$p[3];
            }
        }

        return $form;
    }

    private function taken(array $form): mixed
    {
        $this->sent[] = $form;
        if ($this->panel === 'lost') {
            throw new ConnectionException('timed out');
        }
        $this->assertSame(['file:', '9800000099'], [$form['image'] ?? null, $form['mobile_number'] ?? null], 'The DMS can read the form.');
        if (in_array($form['email'], array_column($this->dms, 'email'), true)) {
            return Http::response('<div class="alert alert-danger">The Email Address field must contain a unique value.</div>'.$this->form());
        }
        $this->dms[] = $form;
        if ($this->panel === 'silent') {
            throw new ConnectionException('timed out');
        }

        return Http::response('<table><tr><td>All users</td></tr></table>');
    }

    private function form(): string
    {
        $select = fn (string $name, array $o) => "<select name=\"{$name}\">".implode('', array_map(fn ($v, $t) => "<option value=\"{$v}\">{$t}</option>", array_keys($o), $o)).'</select>';
        $inputs = ['first_name', 'middle_name', 'last_name', 'email', 'mobile_number', 'phone_number', 'street_address', 'postal_code'];
        if ($this->panel !== 'changed') {
            $inputs[] = 'vendor_name';
        }

        return '<form method="post"><input type="hidden" name="csrf_test_name" value="t1"><input type="hidden" name="phone_country_code" value="977"><input type="hidden" name="action" value="add_user"><input type="file" name="image">'
            .implode('', array_map(fn ($n) => "<input name=\"{$n}\">", $inputs))
            .$select('country', [1 => 'India', 153 => 'Nepal']).$select('province', [2566 => 'Bagmati']).$select('city', [29790 => 'Kathmandu', 29792 => 'Lalitpur'])
            .$select('designation', [7 => 'Sub Finance', 5 => 'Vendor']).$select('branch', [1 => 'Head Office', 2 => 'Chabahil'])
            .$select('user_role', $this->panel === 'no role' ? [2 => 'Admin'] : [2 => 'Admin', 5 => 'Vendor', 10 => 'Branch Vendor'])
            .$select('status', [1 => 'Active', 0 => 'Inactive']).$select('sms_status', ['yes' => 'Active', 'no' => 'Inactive']).$select('can_receive_daily_report', ['yes' => 'Active', 'no' => 'Inactive']).'</form>';
    }

    private function hand(array $change = [], string $ref = '7')
    {
        return $this->withToken('made-up')->postJson('/api/marketing/new-vendors', ['ref' => $ref, 'asked_by' => 'Sales', 'approved_by' => 'Admin', 'vendor' => $change + self::VENDOR]);
    }

    private function work(array $change = []): NewVendorRequest
    {
        $this->hand($change)->assertSuccessful();
        $this->artisan('vendors:make-new')->assertSuccessful();

        return NewVendorRequest::firstOrFail();
    }

    /** @return array{int, int} vendors here, users there */
    private function made(): array
    {
        return [Vendor::where('company_id', $this->company->id)->count(), count($this->dms) - 2];
    }

    public function test_typed_once_it_is_made_here_and_in_the_dms(): void
    {
        $r = $this->work();

        $this->assertSame('done', $r->state);
        $this->assertSame([1, 1], $this->made());
        $here = Vendor::firstOrFail();
        $this->assertSame(['Sample Threads', 'Test Owner', '9800000099', 'client', 'Clothing'], [$here->name, $here->contact_person, $here->phone, $here->vendor_type, $here->business_type]);
        $form = $this->sent[0];
        // The form's first role is Admin.
        $this->assertSame(['5', '5', '1', '1'], [$form['user_role'], $form['designation'], $form['branch'], $form['status']]);
        $this->assertSame(['Sample Threads', 'Test', 'Owner', '9800000099', '29792', '153', 't1', 'add_user'],
            [$form['vendor_name'], $form['first_name'], $form['last_name'], $form['mobile_number'], $form['city'], $form['country'], $form['csrf_test_name'], $form['action']]);
        $this->assertSame(['no', 'no'], [$form['sms_status'], $form['can_receive_daily_report']]);
        // It came from marketing, so it is not sent back there.
        Http::assertNotSent(fn (Request $q) => str_contains($q->url(), 'marketing.example.test'));
        $this->assertSame(['accounting' => 'made', 'dms' => 'made'], array_map(fn ($s) => $s['state'], $r->steps));
        $this->assertSame('13', $r->steps['dms']['ref']);
    }

    public function test_handed_in_twice_or_typed_twice_it_is_one_vendor(): void
    {
        $this->work();
        $this->hand()->assertOk();
        $this->hand([], '8')->assertCreated();
        $this->artisan('vendors:make-new');
        $this->assertSame([1, 1], $this->made());
        $this->assertCount(1, $this->sent);
        $this->assertSame('linked', NewVendorRequest::where('marketing_ref', '8')->first()->steps['dms']['state']);
    }

    public function test_the_same_number_written_another_way_is_linked_and_not_renamed(): void
    {
        Vendor::withoutEvents(fn () => Vendor::create(['company_id' => $this->company->id, 'name' => 'Old Sample Shop', 'phone' => '9800000011', 'phone_normalized' => '9800000011', 'vendor_type' => 'client', 'is_active' => true, 'created_by' => $this->admin->id]));
        $r = $this->work(['shop' => 'Old Sample', 'phone' => '0980 0000011']);
        $this->assertSame('done', $r->state);
        $this->assertSame([1, 0], $this->made());
        $this->assertSame('Old Sample Shop', Vendor::first()->name);
    }

    public function test_the_check_tells_what_is_there_and_changes_nothing(): void
    {
        $check = fn (array $v) => $this->withToken('made-up')->postJson('/api/marketing/new-vendors/check', ['vendor' => $v + self::VENDOR])->assertOk();
        $check(['phone' => '9800000011'])->assertJsonPath('same.dms.0.name', 'Old Sample Shop')->assertJsonMissingPath('same.dms.0.email');
        $check(['shop' => 'Old Sampel Shop', 'phone' => '9800000077'])->assertJsonPath('close.dms.0.phone', '9800000011')->assertJsonPath('same.dms', []);
        $check(['phone' => '98000000991', 'email' => 'lead-7@no-email.placeholder', 'lastName' => ''])->assertJsonStructure(['wrong' => ['lastName', 'phone', 'email']]);
        $this->panel = 'down';
        $check([])->assertJsonPath('unchecked.dms', 'The DMS answered with error 502.')->assertJsonPath('same.accounting', []);
        $this->mode('off');
        Http::fake(fn () => $this->fail('Off, and the DMS was asked.'));
        $check([])->assertJsonMissingPath('same.dms');
        $this->assertSame([0, 0], $this->made());
    }

    public function test_off_takes_nothing_and_practice_makes_nothing(): void
    {
        $this->mode('off');
        $this->hand()->assertConflict();
        $this->mode('practice');
        $r = $this->work();
        $this->assertSame(['practised', 'would make', 'would make'], [$r->state, $r->steps['accounting']['state'], $r->steps['dms']['state']]);
        $this->assertSame([0, 0], $this->made());
        $this->assertSame([], $this->sent);
        // Live later, on somebody's word: from the start.
        $this->mode('live');
        $this->withToken('made-up')->postJson('/api/marketing/new-vendors/7/again', ['vendor' => self::VENDOR])->assertOk();
        $this->artisan('vendors:make-new');
        $this->assertSame([1, 1], $this->made());
    }

    public function test_it_starts_off_and_then_nothing_is_asked_of_the_dms(): void
    {
        $this->hand()->assertCreated();
        NewVendorSetting::query()->delete();
        $this->artisan('vendors:make-new')->assertSuccessful();
        $this->withToken('made-up')->getJson('/api/marketing/new-vendors/setup')->assertOk()->assertExactJson(['mode' => 'off', 'cities' => [], 'branches' => []]);
        $this->withToken('made-up')->postJson('/api/marketing/new-vendors/check', ['vendor' => self::VENDOR])->assertOk()->assertJsonMissingPath('same.dms');
        $this->hand()->assertConflict();
        Http::assertNothingSent();
        $this->assertSame([0, 0], $this->made());
        $this->assertSame('approved', NewVendorRequest::sole()->state);
    }

    public function test_the_secret_both_sites_share_works_without_a_second_key(): void
    {
        config(['app.marketing_api_token' => '', 'app.marketing_api_default_company_id' => null, 'app.marketing_sync_secret' => 'shared-already']);
        $this->withToken('shared-already')->getJson('/api/marketing/new-vendors/setup')->assertOk()->assertJsonPath('mode', 'live');
        $this->withToken('wrong')->getJson('/api/marketing/new-vendors/setup')->assertUnauthorized();

        // The courier's own company can be switched, another one can't.
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/companies/{$this->company->id}/new-vendors/settings", ['mode' => 'practice'])->assertOk()->assertJsonPath('mode', 'practice');
        $shop = Company::create(['name' => 'Sample Shop', 'base_currency_id' => $this->company->base_currency_id, 'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id]);
        $this->putJson("/api/companies/{$shop->id}/new-vendors/settings", ['mode' => 'practice'])->assertStatus(422);
    }

    public function test_an_incomplete_vendor_is_not_taken(): void
    {
        $this->hand(['email' => ''])->assertStatus(422);
        $this->hand(['phone' => '12345'])->assertStatus(422);
        $this->withToken('wrong')->postJson('/api/marketing/new-vendors', [])->assertUnauthorized();
        $this->assertSame(0, NewVendorRequest::count());
    }

    public function test_dms_down_only_its_step_waits_and_after_four_tries_a_person_is_asked(): void
    {
        $this->panel = 'down';
        $r = $this->work();
        $this->assertSame('trying again', $r->state);
        $this->assertSame([1, 0], $this->made());
        // Not before its time.
        $this->artisan('vendors:make-new');
        $this->assertSame(1, $r->fresh()->steps['dms']['tries']);
        foreach ([3, 11, 31] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('vendors:make-new');
        }
        $r->refresh();
        $this->assertSame(['needs a person', 4], [$r->state, $r->steps['dms']['tries']]);
        $this->panel = 'saves';
        $this->withToken('made-up')->postJson('/api/marketing/new-vendors/7/again', ['vendor' => self::VENDOR])->assertOk()->assertJsonPath('steps.accounting.state', 'made');
        $this->artisan('vendors:make-new');
        $this->assertSame([1, 1], $this->made());
        $this->assertSame('done', $r->fresh()->state);
    }

    public function test_saved_without_an_answer_is_found_in_the_list_and_sent_once(): void
    {
        $this->panel = 'silent';
        $r = $this->work();
        $this->travel(5)->minutes();
        $this->artisan('vendors:make-new');
        $this->assertSame('done', $r->fresh()->state);
        $this->assertSame([1, 1], $this->made());
        $this->assertCount(1, $this->sent);
    }

    public function test_lost_without_an_answer_a_person_looks_and_it_is_not_sent_again(): void
    {
        $this->panel = 'lost';
        $r = $this->work();
        $this->panel = 'saves';
        $this->travel(5)->minutes();
        $this->artisan('vendors:make-new');
        $this->artisan('vendors:make-new');
        $this->assertSame('needs a person', $r->fresh()->state);
        $this->assertCount(1, $this->sent);
    }

    public function test_the_dms_says_no_and_the_corrected_mail_goes_through(): void
    {
        $r = $this->work(['email' => 'rider@example.com']);
        $this->assertSame('needs a person', $r->state);
        $this->assertStringContainsString('unique value', $r->steps['dms']['note']);
        $again = fn (array $v) => $this->withToken('made-up')->postJson('/api/marketing/new-vendors/7/again', ['vendor' => $v + self::VENDOR]);
        $again(['phone' => '9800000098'])->assertStatus(422);
        $again([])->assertOk();
        $this->artisan('vendors:make-new');
        $this->assertSame('done', $r->fresh()->state);
        $again([])->assertConflict();
        $this->assertSame([1, 1], $this->made());
    }

    #[DataProvider('formsThatStopIt')]
    public function test_a_form_it_does_not_know_gets_nothing(string $panel, array $change, string $state, string $note): void
    {
        $this->panel = $panel;
        $r = $this->work($change);
        $this->assertSame($state, $r->state);
        $this->assertStringContainsString($note, $r->steps['dms']['note']);
        $this->assertSame([], $this->sent);
    }

    public static function formsThatStopIt(): array
    {
        return [
            'no Vendor role to choose' => ['no role', [], 'needs a person', 'no single "Vendor"'],
            'a field is gone' => ['changed', [], 'needs a person', 'vendor_name'],
            'a branch it does not have' => ['saves', ['branch' => 'Pokhara'], 'needs a person', '"Pokhara"'],
            'its search does not work' => ['no search', [], 'trying again', 'did not search by number'],
        ];
    }

    public function test_the_page_shows_them_and_only_a_company_admin_switches(): void
    {
        $this->work();
        $url = "/api/companies/{$this->company->id}/new-vendors";
        Sanctum::actingAs($this->admin);
        $this->getJson($url)->assertOk()->assertJsonPath('vendors.0.shop', 'Sample Threads')->assertJsonPath('vendors.0.steps.dms.state', 'made')->assertJsonPath('settings.mode', 'live');
        $this->putJson("{$url}/settings", ['mode' => 'off'])->assertOk()->assertJsonPath('mode', 'off');
        config(['app.marketing_api_default_company_id' => 'another']);
        $this->putJson("{$url}/settings", ['mode' => 'live'])->assertStatus(422);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff-nv@example.test', 'password_hash' => Hash::make('StrongPass!234'), 'role' => 'user', 'password_changed_at' => now()]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $staff->id, 'role' => 'member']);
        Sanctum::actingAs($staff);
        $this->putJson("{$url}/settings", ['mode' => 'live'])->assertForbidden();
    }

    public function test_marketing_gets_the_cities_and_branches_of_the_form(): void
    {
        NewVendorSetting::query()->update(['choices_read_at' => null]);
        $this->artisan('vendors:make-new');
        $this->withToken('made-up')->getJson('/api/marketing/new-vendors/setup')->assertOk()
            ->assertExactJson(['mode' => 'live', 'cities' => ['Kathmandu', 'Lalitpur'], 'branches' => ['Head Office', 'Chabahil']]);
    }
}

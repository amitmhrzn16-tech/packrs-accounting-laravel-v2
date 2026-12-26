<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LabelParcel;
use App\Models\LabelReport;
use App\Models\McpConnection;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\LabelEntry\LabelEntryRunner;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * From a label handed in to a parcel in the DMS: only the certain ones, never
 * twice, and nothing at all in practice. The DMS here is a small stand-in that
 * keeps what is sent to its form.
 */
class LabelEntryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $token;

    /** @var list<array<string, string>> the stand-in's parcels, newest last */
    private array $dms = [];

    /** @var list<array<string, string>> every form sent to it */
    private array $sent = [];

    /** saves, refuses, silent (saves without answering) or lost (neither) */
    private string $panel = 'saves';

    private int $photos = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 11:00', 'Asia/Kathmandu')->utc());
        Sleep::fake();

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'labels@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);

        LabelEntrySetting::create(['company_id' => $this->company->id, 'mode' => 'live', 'branch_id' => '2', 'from_location_id' => '260']);
        LabelClient::create(['company_id' => $this->company->id, 'chat_key' => 'g1', 'chat_name' => 'Shop group',
            'dms_vendor_id' => '77', 'dms_vendor_name' => 'Test Shop', 'outside_delivery' => 'branch']);

        ['connection' => $reader, 'token' => $this->token] = McpConnection::issue(
            $this->company->id, $this->admin->id, 'Reader', $this->admin->id, McpConnection::LABEL_READER);
        $reader->update(['can_write' => true]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->panel($r));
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
        if ($path === '/dmsadmin/package/getDeliveryType') {
            return Http::response(['express_rate' => ['title' => 'Express Branch', 'rate' => 150], 'express_home_delivery_rate' => ['title' => 'Home', 'rate' => 200]]);
        }
        if ($path === '/dmsadmin/package/add' && $r->method() === 'POST') {
            $form = array_column($r->data(), 'contents', 'name');
            $this->sent[] = $form;
            if ($this->panel === 'refuses') {
                return Http::response($this->form('<div class="alert-danger">Vendor is blocked</div>'));
            }
            if ($this->panel !== 'lost') {
                $this->inDms('NEW'.(count($this->sent)), $form['customer_primary_phone'], $form['package_amount'], $form['customer_first_name'],
                    $form['package_type'] === '1' ? 'Inside Valley' : 'Outside Valley', $form['to_location'], $form['delivery_type']);
            }
            if ($this->panel !== 'saves') {
                throw new ConnectionException('timed out');
            }

            return Http::response('<div class="alert-success">New Package added successfully</div>');
        }
        // By phone it answers for any day, as the panel does.
        $phone = $r['customer_phone'] ?? null;
        if ($path === '/dmsadmin/package/add') {
            return Http::response($this->form());
        }
        if (preg_match('#/package/edit/(\d+)$#', $path, $m)) {
            $p = $this->dms[(int) $m[1]];

            return Http::response("<select name='to_location'><option value='{$p['town']}' selected>x</option></select><select name='delivery_type' data-default='{$p['delivery']}'></select>");
        }
        $rows = '';
        $only = ['77' => 'Test Shop', '78' => 'Other Shop'][$r['vendor'] ?? ''] ?? null;
        foreach ($this->dms as $i => $p) {
            if (($only !== null && $only !== $p['vendor']) || ($phone !== null && ! str_contains($p['phone'], $phone))) {
                continue;
            }
            $rows .= "<tr data-href='https://dms.example.test/dmsadmin/package/view/{$i}'><td>{$p['id']}</td><td>Receive</td><td>{$p['side']}</td>"
                ."<td>{$p['date']}</td><td>{$p['vendor']}</td><td>{$p['name']}</td><td>{$p['phone']}</td><td>x</td><td>{$p['amount']}</td></tr>";
        }

        return Http::response('<table class="table packages-list"><tr><th>Package ID</th><th>Status</th><th>Package Type</th><th>Created Date</th>'
            ."<th>Vendor Name</th><th>Customer Name</th><th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th></tr>{$rows}</table>");
    }

    private function form(string $above = ''): string
    {
        $inputs = '';
        foreach (['package_type', 'delivery_type', 'customer_first_name', 'customer_primary_phone', 'customer_second_phone', 'customer_address1',
            'customer_remarks', 'country', 'package_amount', 'package_weight', 'package_status', 'instant_package'] as $name) {
            $inputs .= "<input name=\"{$name}\">";
        }

        return "{$above}<form><input name=\"csrf_test_name\" value=\"tok\">{$inputs}<input type=\"checkbox\" name=\"is_paid\" value=\"1\">"
            .'<select name="branch"><option value="2">Chabahil</option></select><select name="vendor"><option value="77">Test Shop</option><option value="78">Other Shop (Head Office)</option></select>'
            .'<select name="from_location"><option value="260">CHABAHIL</option></select>'
            .'<select name="to_location"><option value="">Select</option><option value="1">POKHARA</option></select></form>';
    }

    private function inDms(string $id, string $phone, string $amount, string $name = 'Asha Test', string $side = 'Inside Valley',
        string $town = '', string $delivery = '', string $date = '2026-12-24', string $vendor = 'Test Shop'): void
    {
        $this->dms[] = compact('id', 'phone', 'amount', 'name', 'side', 'town', 'delivery', 'date', 'vendor');
    }

    private function call_(string $tool, array $arguments = []): TestResponse
    {
        $this->travel(1)->seconds();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->postJson('/api/mcp',
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    private function handIn(array ...$labels): void
    {
        $this->call_('add_labels', ['photos' => [$this->photo(...$labels)]])->assertOk()->assertJsonPath('result.isError', false);
    }

    private function photo(array ...$labels): array
    {
        return [
            'photo' => 'p'.++$this->photos, 'group' => 'g1', 'group_name' => 'Shop group', 'posted_at' => now()->subMinutes(5)->getTimestamp(),
            'labels' => array_map(function (array $change) {
                $label = $change + ['name' => 'Asha Test', 'phones' => ['9800000001'], 'address' => 'Baneshwor', 'cod' => 1500,
                    'paid' => false, 'delivery' => 'none', 'unclear' => false];

                return $label + ['second_look' => ['phones' => $label['phones'], 'cod' => $label['cod'], 'paid' => $label['paid']]];
            }, $labels),
        ];
    }

    private function run_(): string
    {
        $note = app(LabelEntryRunner::class)->work(CarbonImmutable::now())[0] ?? '';
        $this->travel(30)->minutes();

        return $note;
    }

    /** @return list<string> */
    private function states(): array
    {
        return LabelParcel::orderBy('created_at')->orderBy('bag')->pluck('state')->all();
    }

    public function test_a_certain_label_is_entered_once_and_read_back(): void
    {
        $this->handIn(['note' => 'Call first'], ['name' => 'Bina Test', 'phones' => ['9800000002'], 'address' => 'Pokhara', 'cod' => 0, 'paid' => true]);
        $note = $this->run_();
        $this->run_();

        $this->assertStringStartsWith('2 entered', $note);
        $this->assertCount(2, $this->sent);
        $this->assertSame(['entered', 'entered'], $this->states());
        $this->assertSame(['NEW1', 'NEW2'], LabelParcel::orderBy('bag')->pluck('package_number')->all());

        $inside = $this->sent[0];
        $this->assertSame(['1', '', '9800000001', '1500', '77', '2', 'tok', 'Call first'], [$inside['package_type'], $inside['to_location'],
            $inside['customer_primary_phone'], $inside['package_amount'], $inside['vendor'], $inside['branch'], $inside['csrf_test_name'], $inside['customer_remarks']]);
        $this->assertArrayNotHasKey('is_paid', $inside);
        $outside = $this->sent[1];
        $this->assertSame(['2', '260', '1', 'express_rate', '150.00', '1'], [$outside['package_type'], $outside['from_location'],
            $outside['to_location'], $outside['delivery_type'], $outside['rate'], $outside['is_paid']]);
    }

    public function test_practice_enters_nothing_and_compares(): void
    {
        LabelEntrySetting::query()->update(['mode' => 'practice']);
        $this->handIn([], ['name' => 'Bina Test', 'phones' => ['9800000002'], 'cod' => 700], ['name' => 'Chandra Test', 'phones' => ['9800000003'], 'cod' => 800]);
        $this->run_();
        $this->assertSame(['would', 'would', 'would'], $this->states());

        // The office types them: one the same, one with another amount, one with another phone.
        $this->inDms('A', '9800000001', '1,500');
        $this->inDms('B', '9800000002', '900', 'Bina Test');
        $this->inDms('C', '9800000008', '800', 'Chandra Test');
        $this->run_();

        $this->assertSame([], $this->sent);
        $this->assertSame([[], ['COD'], ['phone']], LabelParcel::orderBy('bag')->get()->map(fn ($p) => $p->compared['differs'])->all());
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/companies/{$this->company->id}/label-entry")->assertOk()
            ->assertJsonPath('practice', ['checked' => 3, 'same' => 1, 'not_in_dms' => 0]);
    }

    public function test_what_the_office_has_in_already_is_not_entered(): void
    {
        $this->inDms('OLD1', '9800000001', '1,500');
        $this->inDms('OLD2', '9800000002', '1,100');
        $this->handIn([], ['name' => 'Bina Test', 'phones' => ['9800000002'], 'cod' => 1000]);
        $this->run_();

        $this->assertSame([], $this->sent);
        $this->assertSame(['already', 'staff'], $this->states());
        $this->assertStringContainsString('OLD2', LabelParcel::where('state', 'staff')->value('reason'));
    }

    public function test_the_same_label_again_is_not_a_second_parcel(): void
    {
        $this->handIn([], ['cod' => 400]);
        $this->run_();
        $this->handIn([]);
        $this->handIn(['cod' => 2500]);
        $this->run_();

        $this->assertCount(1, $this->sent);
        $this->assertSame(['entered', 'staff', 'repeat', 'staff'], $this->states());
    }

    public function test_a_photo_handed_in_twice_or_posted_twice_counts_once(): void
    {
        $photo = $this->photo([]) + ['file_hash' => 'same'];
        $again = ['photo' => 'other'] + $photo;
        foreach ([$photo, $photo, $again] as $one) {
            $this->call_('add_labels', ['photos' => [$one]])->assertJsonPath('result.isError', false);
        }
        $this->run_();

        $this->assertCount(1, $this->sent);
        $this->assertSame(['entered', 'repeat'], $this->states());
    }

    public function test_no_answer_is_never_sent_again(): void
    {
        // Saved, though the answer never came: found in the list.
        $this->panel = 'silent';
        $this->handIn([]);
        $this->run_();
        $this->assertSame(['entered'], $this->states());

        // Not saved either: a person looks. It stops there, so the next label isn't tried.
        $this->panel = 'lost';
        $this->handIn(['name' => 'Bina Test', 'phones' => ['9800000002']], ['name' => 'Chandra Test', 'phones' => ['9800000003']]);
        $this->run_();
        $this->assertCount(2, $this->sent);
        $this->assertSame(['entered', 'staff', 'ready'], $this->states());

        $this->panel = 'saves';
        $this->run_();
        $this->assertSame(['9800000001', '9800000002', '9800000003'], array_column($this->sent, 'customer_primary_phone'));
    }

    public function test_a_run_cut_off_while_sending_is_settled_from_the_list(): void
    {
        $this->handIn([], ['name' => 'Bina Test', 'phones' => ['9800000002']]);
        LabelParcel::query()->update(['state' => 'sending', 'amount' => 1500, 'side' => 'inside']);
        $this->inDms('X1', '9800000001', '1,500');
        $this->run_();

        $this->assertSame([], $this->sent);
        $this->assertSame(['entered', 'staff'], $this->states());
    }

    public function test_the_dms_saying_no_goes_to_staff_and_three_in_a_row_stop_it(): void
    {
        $this->panel = 'refuses';
        $this->handIn(...array_map(fn ($i) => ['name' => "Test {$i}", 'phones' => ["980000001{$i}"]], range(1, 5)));
        $note = $this->run_();

        $this->assertCount(3, $this->sent);
        $this->assertStringContainsString('three', str_replace('3', 'three', $note));
        $this->assertSame(['staff', 'staff', 'staff', 'ready', 'ready'], $this->states());
        $this->assertStringContainsString('Vendor is blocked', LabelParcel::orderBy('bag')->value('reason'));
    }

    public function test_a_parcel_typed_by_the_office_in_the_same_minutes_is_told(): void
    {
        $this->handIn([]);
        LabelParcel::query()->update(['state' => 'sending', 'amount' => 1500, 'side' => 'inside']);
        $this->inDms('X1', '9800000001', '1,500');
        $this->inDms('X2', '9800000001', '1,500');
        $this->run_();

        $this->assertSame(['staff'], $this->states());
        $this->assertStringContainsString('twice', LabelParcel::value('reason'));
    }

    public function test_a_digit_saved_differently_is_told(): void
    {
        $this->handIn([]);
        LabelParcel::query()->update(['state' => 'sending', 'amount' => 1500, 'side' => 'inside']);
        $this->inDms('X1', '9800000001', '1,050');
        $this->run_();

        $row = LabelParcel::first();
        $this->assertSame('staff', $row->state);
        $this->assertStringContainsString('X1', $row->reason);
        $this->assertStringContainsString('COD', $row->reason);
    }

    public function test_switched_off_nothing_is_kept_read_or_entered(): void
    {
        $this->handIn([]);
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/companies/{$this->company->id}/label-entry/settings", ['mode' => 'off'])->assertOk();
        app('auth')->forgetGuards();

        $this->assertSame('', $this->run_());
        $this->assertSame([], $this->sent);
        $this->call_('add_labels', ['photos' => [$this->photo([])]])->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('"on": false', $this->call_('labels_to_read')->json('result.content.0.text'));
    }

    public function test_the_reader_is_told_what_it_has_read_and_sees_nothing_else(): void
    {
        $this->handIn([]);
        $next = json_decode($this->call_('labels_to_read')->json('result.content.0.text'), true);
        $this->assertTrue($next['on']);
        $this->assertSame([['p1'], []], [$next['read_already'], $next['skip_groups']]);
        LabelClient::query()->update(['by_hand' => true]);
        $this->assertStringContainsString('"g1"', $this->call_('labels_to_read')->json('result.content.0.text'));

        $tools = $this->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools');
        $this->assertSame(['labels_to_read', 'add_labels', 'add_chat_notes', 'add_group_problems'], array_column($tools, 'name'));
        $this->assertSame([], $next['ask_the_chats']);
        $this->call_('dms_and_ncm')->assertJsonPath('error.code', -32602);

        McpConnection::query()->update(['can_write' => false]);
        $this->call_('add_labels', ['photos' => [$this->photo([])]])->assertJsonPath('result.isError', true);
    }

    public function test_only_an_admin_switches_it_and_live_needs_a_branch(): void
    {
        LabelEntrySetting::query()->update(['mode' => 'practice', 'branch_id' => null]);
        $url = "/api/companies/{$this->company->id}/label-entry/settings";
        Sanctum::actingAs($this->admin);
        $this->putJson($url, ['mode' => 'live'])->assertStatus(422);

        $clerk = User::create(['name' => 'Clerk', 'email' => 'clerk@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now()]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'viewer']);
        Sanctum::actingAs($clerk);
        $this->putJson($url, ['mode' => 'off'])->assertForbidden();
        $this->assertSame('practice', LabelEntrySetting::value('mode'));
    }

    /** @param list<int> $numbers the last digits of the labels' phones */
    private function newGroup(string $name, int ...$numbers): LabelClient
    {
        $photo = ['group' => 'g2', 'group_name' => $name]
            + $this->photo(...array_map(fn ($n) => ['name' => "Test {$n}", 'phones' => ["980000001{$n}"]], $numbers));
        $this->call_('add_labels', ['photos' => [$photo]])->assertOk()->assertJsonPath('result.isError', false);

        return LabelClient::where('chat_key', 'g2')->first();
    }

    public function test_a_new_group_finds_its_client_from_what_the_office_typed(): void
    {
        LabelEntrySetting::query()->update(['mode' => 'practice']);
        $group = $this->newGroup('Packers and us', 1, 2, 3, 4);
        $this->run_();
        $this->assertSame([null, ['staff']], [$group->refresh()->dms_vendor_id, array_unique($this->states())]);

        foreach ([1, 2, 3] as $n) {
            $this->inDms("O{$n}", "980000001{$n}", '1,500', "Test {$n}", vendor: 'Other Shop');
        }
        $note = $this->run_();

        $group->refresh();
        $this->assertSame(['78', 'Other Shop', 'app'], [$group->dms_vendor_id, $group->dms_vendor_name, $group->matched_by]);
        $this->assertStringContainsString('matched to their client: 1.', $note);
        // Decided again under that client, and looked for in the DMS, in the same run.
        $this->assertSame([], $this->sent);
        $this->assertSame(['would', 'would', 'would', 'would'], $this->states());
        $this->assertSame(['in', 'in', 'in', 'missing'], LabelParcel::orderBy('bag')->get()->map->inDms()->all());
    }

    public function test_a_group_that_could_be_two_waits_for_a_person_whose_choice_stays(): void
    {
        LabelEntrySetting::query()->update(['mode' => 'practice']);
        $group = $this->newGroup('Packers and us', 1, 2);
        foreach (['Other Shop', 'Test Shop'] as $vendor) {
            $this->inDms('A'.$vendor[0], '9800000011', '1,500', vendor: $vendor);
        }
        $this->run_();
        $this->assertNull($group->refresh()->dms_vendor_id);
        $this->assertEqualsCanonicalizing(['77', '78'], array_column($group->offers, 'id'));

        Sanctum::actingAs($this->admin);
        $url = "/api/companies/{$this->company->id}/label-entry";
        $this->getJson($url)->assertOk()->assertJsonPath('parcels.0.in_dms', 'unknown');
        $this->putJson("{$url}/clients/{$group->id}", ['dms_vendor_id' => '78'])->assertOk()->assertJsonPath('matched_by', 'person');
        $this->putJson("{$url}/clients/{$group->id}", ['dms_vendor_id' => null])->assertOk();

        // Cleared by a person: it stays so, however sure the parcels are.
        foreach ([1, 2, 3, 4] as $n) {
            $this->inDms("O{$n}", "980000001{$n}", '1,500', vendor: 'Other Shop');
        }
        app('auth')->forgetGuards();
        $this->newGroup('Packers and us', 3, 4);
        $this->run_();
        $this->assertNull($group->refresh()->dms_vendor_id);
    }

    public function test_labels_left_for_staff_say_whether_they_are_in_the_dms(): void
    {
        $unclear = ['unclear' => true];
        $this->handIn($unclear, ['name' => 'Bina Test', 'phones' => ['9800000002'], 'cod' => 700] + $unclear,
            ['name' => 'Chandra Test', 'phones' => ['9800000003'], 'cod' => 800] + $unclear, ['name' => 'Dev Test', 'phones' => ['9800000024']] + $unclear);
        $this->inDms('A1', '9800000001', '1,500');
        $this->inDms('A2', '9800000001', '1,500');
        $this->inDms('B', '9800000002', '900', 'Bina');
        $this->inDms('C', '9800000008', '800', 'Chandra');
        $this->run_();

        $rows = LabelParcel::orderBy('bag')->get();
        $this->assertSame([], $this->sent);
        $this->assertSame(['staff', 'staff', 'staff', 'staff'], $this->states());
        $this->assertSame(['in', 'differs', 'differs', 'missing'], $rows->map->inDms()->all());
        $this->assertSame(['A1', 'A2'], $rows[0]->compared['tracking']);
        $this->assertSame([['COD'], ['phone']], [$rows[1]->compared['differs'], $rows[2]->compared['differs']]);

        // Staff correct one and type the missing one: it shows without anybody asking.
        $this->dms[2]['amount'] = '700';
        $this->inDms('D', '9800000024', '1,500', 'Dev');
        $this->run_();
        $this->assertSame(['in', 'in', 'differs', 'in'], LabelParcel::orderBy('bag')->get()->map->inDms()->all());
    }

    public function test_choosing_the_client_decides_its_labels_again(): void
    {
        $client = LabelClient::first();
        $client->update(['dms_vendor_id' => null, 'dms_vendor_name' => null]);
        $this->handIn([]);
        $this->run_();
        $this->assertSame(['staff'], $this->states());

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/companies/{$this->company->id}/label-entry/clients/{$client->id}", ['dms_vendor_id' => '77'])
            ->assertOk()->assertJsonPath('dms_vendor_name', 'Test Shop');
        $this->run_();
        $this->assertSame(['entered'], $this->states());
    }

    public function test_a_check_says_what_is_missing_and_what_the_rules_would_do_and_does_nothing(): void
    {
        LabelEntrySetting::query()->update(['mode' => 'practice']);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 11:20', 'Asia/Kathmandu')->utc());
        $this->handIn(
            ['name' => 'Asha Test', 'phones' => ['9800000001']],
            ['name' => 'Bina Test', 'phones' => ['9800000002'], 'cod' => null, 'note' => 'Red bag'],
            ['name' => 'Chandra Test', 'phones' => ['9800000003'], 'cod' => 800],
            ['name' => 'Dev Test', 'phones' => ['98000000041']],
            ['name' => 'Esha Test', 'phones' => ['9800000005'], 'cod' => 900],
        );
        $this->inDms('C', '9800000073', '800', 'Chandra');
        $this->inDms('E', '9800000005', '0', 'Esha');
        $this->inDms('OLD', '9800000001', '1,500', date: '2026-12-10');
        $this->run_();
        $this->assertSame(0, LabelReport::count());

        // Before noon the reader is asked to look in the chats.
        $ask = collect(json_decode($this->call_('labels_to_read')->json('result.content.0.text'), true)['ask_the_chats']);
        $notes = ['Bina Test' => 3600, 'Esha Test' => 0];
        $this->assertContains('Bina Test', $ask->pluck('name')->all());
        $this->call_('add_chat_notes', ['notes' => LabelParcel::whereIn('customer_name', array_keys($notes))->get()
            ->map(fn ($p) => ['label' => $p->id, 'cod' => $notes[$p->customer_name], 'phone' => null, 'new_parcel' => true])->all()])
            ->assertJsonPath('result.isError', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:01', 'Asia/Kathmandu')->utc());
        $this->run_();
        $this->run_();
        $report = LabelReport::sole();
        $this->assertSame('12:00', $report->slot);
        $c = $report->clients[0];
        // The older parcel is no new one, and Esha's COD was changed as asked.
        $this->assertSame([4, 2, 1, 1, []], [$c['labels'], $c['entered'], count($c['older']), count($c['ask']), $c['cod']]);
        $this->assertStringContainsString('Bina Test, Baneshwor, COD Rs 3,600 from the chat, phone ending 0002', implode($c['missing']));
        $this->assertEquals([['name' => 'Chandra Test', 'number' => 'C', 'from' => '9800000073', 'to' => '9800000003']], $c['changes']);
        $this->assertStringNotContainsString('9800000003', implode($report->messages));
        $this->assertSame([], $this->sent);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/companies/{$this->company->id}/label-entry")->assertOk()
            ->assertJsonPath('report.open.0.phone', '9800000002')->assertJsonPath('report.open.0.amount', 3600)
            ->assertJsonPath('report.open.0.note', 'Red bag')->assertJsonPath('report.texts.0.client', 'Test Shop');

        // Staff type it in: the next check says so.
        app('auth')->forgetGuards();
        $this->inDms('B', '9800000002', '3,600', 'Bina');
        $this->travelTo(CarbonImmutable::parse('2026-12-24 15:01', 'Asia/Kathmandu')->utc());
        $this->run_();
        $next = LabelReport::where('slot', '15:00')->sole();
        $this->assertSame(['Bina Test, Baneshwor.'], $next->clients[0]['since']);
        $this->assertSame([], $this->sent);
    }
}

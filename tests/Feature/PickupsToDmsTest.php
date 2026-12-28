<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\Pickup;
use App\Models\PickupSetting;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Checked pickups into the DMS's own list, against a stand-in shaped like its
 * pages. Everybody here is made up. The real DMS takes the same pickup twice
 * and shows no way to remove one, so what matters most is that each goes in once.
 */
class PickupsToDmsTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/dmsadmin/vendor-pickup-list';

    private Company $company;

    private User $admin;

    private Staff $asha;

    /** @var list<array<string, string>> rows in the stand-in */
    private array $dms = [];

    /** @var list<array<string, string>> */
    private array $sent = [];

    /** saves | lost | silent | down | changed | tomorrow | no search */
    private string $panel = 'saves';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 14:00', 'Asia/Kathmandu'));
        $this->admin = User::create(['name' => 'Admin', 'email' => 'pickups-dms@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now()]);
        $this->company = Company::create(['name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);
        DmsSyncConfig::create(['company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test', 'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1']);
        $this->asha = Staff::create(['company_id' => $this->company->id, 'name' => 'Asha Kumari Rai', 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id]);
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->panel($r));
    }

    public function test_a_checked_pickup_is_written_into_the_dms_once(): void
    {
        $p = $this->pickup();
        $this->mode('live');
        $this->work();
        $this->work();

        $this->assertCount(1, $this->sent);
        $this->assertSame(['t1', '', '21', 'Morning', '31', '4', '2'], array_map(fn ($k) => $this->sent[0][$k],
            ['csrf_test_name', 'scheduling_id', 'vendor_id', 'time_slot', 'rider_id', 'inside_valley', 'out_of_valley']));
        $this->assertSame([Pickup::DMS_DONE, null], [$p->refresh()->dms_state, $p->dms_note]);
    }

    public function test_off_asks_nothing_and_practice_sends_nothing(): void
    {
        $p = $this->pickup();
        $this->work();
        Http::assertNothingSent();

        $this->mode('practice');
        $this->work();
        $this->assertSame([], $this->sent);
        $this->assertSame(Pickup::DMS_WOULD, $p->refresh()->dms_state);

        $this->mode('live');
        $this->work();
        $this->assertCount(1, $this->sent);
    }

    public function test_only_checked_pickups_of_today_go(): void
    {
        $open = $this->pickup(['verified_at' => null]);
        $old = $this->pickup(['day' => '2026-12-26', 'slot' => 'afternoon']);
        $this->mode('live');
        $this->work();

        $this->assertSame([], $this->sent);
        $this->assertNull($open->refresh()->dms_state);
        $this->assertSame(Pickup::DMS_PERSON, $old->refresh()->dms_state);
        $this->assertStringContainsString('only today', $old->dms_note);
    }

    public function test_one_typed_there_by_hand_is_left_alone(): void
    {
        $this->dms[] = $this->row();
        $same = $this->pickup();
        $this->mode('live');
        $this->work();
        $this->assertSame([[], Pickup::DMS_DONE, 'It was in the DMS already.'], [$this->sent, $same->refresh()->dms_state, $same->dms_note]);

        $this->dms = [$this->row(['inside_valley' => '9'])];
        $same->update(['dms_state' => null]);
        $this->work();
        $this->assertSame([[], Pickup::DMS_PERSON, 'The DMS says 9 inside and 2 outside.'], [$this->sent, $same->refresh()->dms_state, $same->dms_note]);
    }

    public function test_saved_without_an_answer_is_found_in_the_list(): void
    {
        $p = $this->pickup();
        $this->mode('live');
        $this->panel = 'silent';
        $this->work();
        $this->assertSame(Pickup::DMS_SENDING, $p->refresh()->dms_state);
        $this->work();
        $this->assertSame([1, Pickup::DMS_DONE], [count($this->sent), $p->refresh()->dms_state]);
    }

    public function test_lost_without_an_answer_a_person_looks_and_it_is_not_sent_again(): void
    {
        $p = $this->pickup();
        $this->mode('live');
        $this->panel = 'lost';
        $this->work();
        $this->panel = 'saves';
        $this->work();
        $this->work();
        $this->assertSame([1, Pickup::DMS_PERSON], [count($this->sent), $p->refresh()->dms_state]);
        $this->assertStringContainsString('sent once', $p->dms_note);
    }

    /** @dataProvider troubles */
    public function test_when_the_dms_is_not_as_expected_nothing_goes_and_it_is_tried_again(string $panel, string $note): void
    {
        $p = $this->pickup();
        $this->mode('live');
        $this->panel = $panel;
        $this->work();
        $this->assertSame([[], null], [$this->sent, $p->refresh()->dms_state]);
        $this->assertStringContainsString($note, PickupSetting::sole()->dms_note);

        $this->panel = 'saves';
        $this->work();
        $this->assertSame([1, null], [count($this->sent), PickupSetting::sole()->dms_note]);
    }

    public static function troubles(): array
    {
        return [['down', 'error 502'], ['changed', 'rider_id'], ['tomorrow', 'another day'], ['no search', 'did not search']];
    }

    public function test_a_vendor_or_rider_it_cannot_tell_goes_to_a_person(): void
    {
        $bina = Staff::create(['company_id' => $this->company->id, 'name' => 'Bina Lama', 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->admin->id]);
        $rider = $this->pickup(['rider_id' => $bina->id]);
        $twins = $this->pickup([], 'Twin Shop', 'x');
        $named = $this->pickup([], 'Twin shop', '23');
        $this->mode('live');
        $this->work();

        $this->assertSame('The DMS has no rider who fits this one.', $rider->refresh()->dms_note);
        $this->assertSame('The DMS has 2 vendors with this name.', $twins->refresh()->dms_note);
        $this->assertSame([1, '23', Pickup::DMS_DONE], [count($this->sent), $this->sent[0]['vendor_id'], $named->refresh()->dms_state]);
    }

    public function test_a_change_here_afterwards_is_told_and_not_sent(): void
    {
        $p = $this->pickup();
        $this->mode('live');
        $this->work();
        Sanctum::actingAs($this->admin);
        $url = "/api/companies/{$this->company->id}/pickups";
        $this->putJson("{$url}/{$p->id}", ['inside' => 5])->assertOk()->assertJsonPath('dms_state', 'person');
        $this->work();
        $this->assertCount(1, $this->sent);

        $this->getJson($url)->assertOk()->assertJsonPath('settings.dms_mode', 'live');
        $this->putJson("{$url}/settings", ['dms_mode' => 'off'])->assertOk()->assertJsonPath('dms_mode', 'off');
        $this->putJson("{$url}/settings", ['dms_mode' => 'maybe'])->assertStatus(422);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function work(): void
    {
        $this->artisan('pickups:dms')->assertSuccessful();
    }

    private function mode(string $mode): void
    {
        PickupSetting::updateOrCreate(['company_id' => $this->company->id], ['dms_mode' => $mode]);
    }

    private function pickup(array $change = [], string $shop = 'Sample shoes', string $ref = '21'): Pickup
    {
        $vendor = DmsVendorAccount::firstOrCreate(['company_id' => $this->company->id, 'dms_vendor_ref' => $ref],
            ['config_id' => DmsSyncConfig::value('id'), 'vendor_name' => $shop, 'is_active' => true]);

        return Pickup::create($change + ['company_id' => $this->company->id, 'vendor_id' => $vendor->id, 'day' => '2026-12-27', 'slot' => 'morning',
            'status' => Pickup::PICKED, 'rider_id' => $this->asha->id, 'inside' => 4, 'outside' => 2, 'verified_at' => now(), 'verified_by' => $this->admin->id]);
    }

    private function row(array $change = []): array
    {
        return $change + ['vendor_id' => '21', 'time_slot' => 'Morning', 'rider_id' => '31', 'inside_valley' => '4', 'out_of_valley' => '2'];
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
        $vendors = [21 => 'Sample Shoes (Head Office)', 22 => 'Twin Shop (Head Office)', 23 => 'Twin Shop (Chabahil)'];
        $riders = [31 => 'Asha Rai · 9800000031', 32 => 'Chandra Lama · 9800000032'];
        if ($path === self::PAGE.'/today/save') {
            $this->sent[] = $form = $this->read($r);
            if ($this->panel === 'lost') {
                throw new ConnectionException('timed out');
            }
            $this->dms[] = $form;
            if ($this->panel === 'silent') {
                $this->panel = 'saves';
                throw new ConnectionException('timed out');
            }

            return Http::response($this->today($vendors, $riders));
        }
        if ($path === self::PAGE.'/today') {
            return Http::response($this->today($vendors, $riders));
        }
        $this->assertSame(self::PAGE, $path);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $this->assertSame([$q['from_date'], '50'], [$q['to_date'], $q['limit']]);
        $rows = array_filter($this->dms, fn ($x) => $x['vendor_id'] === $q['vendor']);
        if ($this->panel === 'no search') {
            $rows = [$this->row(['vendor_id' => '22'])];
        }
        $html = implode('', array_map(fn ($x) => "<tr><td>{$q['from_date']}</td><td>".preg_replace('/ \(.*/', '', $vendors[$x['vendor_id']])."</td><td>{$x['time_slot']}</td><td>".substr($riders[$x['rider_id']], 0, -8)."xxxxxx31</td><td>6</td><td>{$x['inside_valley']}</td><td>{$x['out_of_valley']}</td><td>04:50 PM</td><td>Admin</td></tr>", $rows));

        return Http::response('<table><thead><tr><th>Date</th><th>Vendor</th><th>Slot</th><th>Picked By (Rider)</th><th>Total Pkgs</th><th>Inside Valley</th><th>Out of Valley</th><th>Timestamp</th><th>Verified By</th></tr></thead><tbody>'
            .($html === '' ? '<tr><td colspan="9">No pickups found for the selected filters.</td></tr>' : $html.'<tr><td colspan="4">TOTAL (1 pickup)</td><td>6</td><td>4</td><td>2</td><td></td><td></td></tr>').'</tbody></table>');
    }

    private function today(array $vendors, array $riders): string
    {
        $select = fn (string $name, array $o) => "<select name=\"{$name}\"><option value=\"\">Select</option>".implode('', array_map(fn ($v, $t) => "<option value=\"{$v}\">{$t}</option>", array_keys($o), $o)).'</select>';

        return '<meta charset="utf-8"><h4>Logged pickups — '.($this->panel === 'tomorrow' ? '2026-12-28' : '2026-12-27').'</h4><form id="pickup-today-form" method="post"><input type="hidden" name="csrf_test_name" value="t1"><input type="hidden" name="scheduling_id">'
            .$select('vendor_id', $vendors).$select('time_slot', ['Morning' => 'Morning', 'Afternoon' => 'Afternoon']).($this->panel === 'changed' ? '' : $select('rider_id', $riders))
            .'<input type="number" name="inside_valley"><input type="number" name="out_of_valley"></form>';
    }

    /** What PHP on the other side would make of it. */
    private function read(Request $r): array
    {
        $this->assertSame(1, preg_match('/^multipart\/form-data; boundary=(.+)$/', implode(', ', $r->header('Content-Type')), $m));
        $form = [];
        foreach (explode("--{$m[1]}", $r->body()) as $part) {
            if (preg_match('/ name="([^"]+)".*?\r\n\r\n(.*)\r\n$/s', $part, $p)) {
                $form[$p[1]] = $p[2];
            }
        }

        return $form;
    }
}

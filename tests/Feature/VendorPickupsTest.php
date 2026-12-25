<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DeliveryArea;
use App\Models\DmsStatusReport;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\LeaveRequest;
use App\Models\Pickup;
use App\Models\PickupArea;
use App\Models\PickupAsk;
use App\Models\PickupSetting;
use App\Models\PickupVendor;
use App\Models\Staff;
use App\Models\User;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Services\Accounting\CompanyProvisioningService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The morning question, the answers, and the rider who goes. Everybody here is
 * made up, and WhatChimp, Aakash and Slack are fakes. What matters most: nothing
 * leaves before it is switched on, nobody is asked twice by mistake, and a yes
 * always ends with a rider or with a person being told that there is none.
 */
class VendorPickupsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'abcdefghijabcdefghijabcdefghijabcdefghij';

    private Company $company;

    private User $admin;

    private DmsVendorAccount $shoes;

    private DmsVendorAccount $bags;

    /** @var array<string, Staff> */
    private array $riders = [];

    /** @var list<array{to: string, text: string}> */
    private array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $slack = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->at('07:30');

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'pickups@example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id,
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['staff', 'attendance'], $this->admin);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);

        foreach (['Asha Rai', 'Bina Rai', 'Chandra Lama'] as $name) {
            $this->riders[explode(' ', $name)[0]] = Staff::create([
                'company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'is_active' => true,
                'email' => strtolower(explode(' ', $name)[0]).'@example.test', 'password' => 'StrongPass!234', 'can_login' => true, 'created_by' => $this->admin->id,
            ]);
        }
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);
        $this->shoes = $this->vendor('Sample shoes', '9841000001');
        $this->bags = $this->vendor('Sample bags', '9841000002');
        VendorMessageSettings::create([
            'company_id' => $this->company->id, 'mode' => 'live', 'whatchimp_token' => 'wc-key', 'whatchimp_phone_number_id' => '123456789012',
            'aakash_token' => 'aa-key', 'webhook_secret' => self::SECRET, 'facts' => ['whatsapp' => '9800000001'],
        ]);
        $this->set($this->shoes, ['rider_id' => $this->riders['Asha']->id, 'backup_id' => $this->riders['Bina']->id]);
        $this->set($this->bags, []);

        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'slack.com')) {
                $this->slack[] = $r->data();

                return Http::response(['ok' => true]);
            }
            if (str_contains($r->url(), 'aakashsms.com')) {
                $this->sent[] = ['to' => $r['to'], 'text' => $r['text']];

                return Http::response(['error' => false, 'data' => ['valid' => [['id' => count($this->sent), 'mobile' => $r['to'], 'credit' => 1, 'status' => 'queued']], 'invalid' => []]]);
            }
            $this->sent[] = ['to' => $r['phone_number'], 'text' => $r['template_name'] ?? $r['message']];

            return Http::response(['status' => '1', 'wa_message_id' => 'wamid.'.count($this->sent)]);
        });
    }

    public function test_nothing_happens_until_it_is_switched_on(): void
    {
        $this->runAt('08:05');
        $this->runAt('12:05');

        $this->assertSame([], $this->sent);
        $this->assertSame(0, PickupAsk::count());
    }

    public function test_vendors_are_asked_once_then_once_more_and_then_left_alone(): void
    {
        $this->on('whatsapp');
        $this->runAt('07:55');
        $this->assertSame([], $this->sent);

        $this->runAt('08:01');
        $this->runAt('08:02');
        $this->assertSame(['9779841000002', '9779841000001'], collect($this->sent)->pluck('to')->sortDesc()->values()->all());
        $this->assertSame('packrs_pickup_ask', $this->sent[0]['text']);

        $this->write('9841000001', 'chaina');
        $this->runAt('09:31');
        $this->runAt('09:40');
        $this->assertCount(3, $this->sent);
        $this->assertSame('9779841000002', $this->sent[2]['to']);

        $this->runAt('12:01');
        $this->assertCount(3, $this->sent);
        $this->assertSame('silent', $this->ask($this->bags)->status);
        $this->assertSame('no', $this->ask($this->shoes)->status);
        $this->assertSame(0, Pickup::count());
    }

    public function test_practice_mode_and_the_link_send_nothing(): void
    {
        VendorMessageSettings::query()->update(['mode' => 'practice']);
        $this->on('whatsapp');
        $this->runAt('08:01');
        $this->assertSame('Practice mode.', $this->ask($this->shoes)->note);

        PickupAsk::query()->delete();
        VendorMessageSettings::query()->update(['mode' => 'live']);
        VendorMessage::query()->delete();
        $this->on('link');
        $this->runAt('08:02');
        $this->runAt('09:31');

        $this->assertSame([], $this->sent);
        $this->assertSame(2, PickupAsk::where('status', 'waiting')->count());
    }

    public function test_a_yes_becomes_a_pickup_for_the_vendors_rider(): void
    {
        $this->on('whatsapp');
        $this->runAt('08:01');
        $this->write('9841000001', 'Yes, afternoon');

        $p = Pickup::sole();
        $this->assertSame(['afternoon', 'scheduled', $this->riders['Asha']->id], [$p->slot, $p->status, $p->rider_id]);
        $this->assertCount(2, $this->sent, 'No thank-you unless it is switched on.');

        // The vendor changes their mind, then changes it back.
        $this->write('9841000001', 'sorry aaja chaina');
        $this->assertSame('cancelled', $p->refresh()->status);
        $this->write('9841000001', 'both');
        $this->assertSame(['afternoon', 'morning'], Pickup::where('status', 'scheduled')->pluck('slot')->sort()->values()->all());
        $this->write('9841000001', 'ok thanks');
        $this->assertSame('yes', $this->ask($this->shoes)->status);
    }

    public function test_an_answer_it_is_not_sure_of_is_left_to_a_person(): void
    {
        $this->on('whatsapp');
        $this->runAt('08:01');
        $this->write('9841000002', 'bholi cha');

        $this->assertSame(['unclear', 'bholi cha'], [$this->ask($this->bags)->status, $this->ask($this->bags)->answer]);
        $this->assertSame(0, Pickup::count());

        Sanctum::actingAs($this->admin);
        $this->putJson($this->url('/answers/'.$this->bags->id), ['answer' => 'yes', 'slots' => ['morning'], 'parcels' => 3])->assertOk();
        $this->assertSame([3, null, 'No rider is set for this vendor or its area'], [Pickup::sole()->expected, Pickup::sole()->rider_id, Pickup::sole()->rider_why]);
    }

    public function test_the_backup_goes_when_the_rider_is_away(): void
    {
        $this->leave('Asha');
        $this->on('link');
        $this->runAt('08:01');
        $this->said($this->shoes);

        $p = Pickup::sole();
        $this->assertSame($this->riders['Bina']->id, $p->rider_id);
        $this->assertSame('Backup for this vendor, because Asha Rai is away', $p->rider_why);
    }

    public function test_a_leave_approved_later_moves_the_pickup_but_not_one_chosen_by_hand(): void
    {
        $this->on('link');
        $this->runAt('08:01');
        $this->said($this->shoes);
        $this->said($this->bags);
        Sanctum::actingAs($this->admin);
        $bags = Pickup::where('vendor_id', $this->bags->id)->sole();
        $this->putJson($this->url('/'.$bags->id), ['rider_id' => $this->riders['Asha']->id])->assertOk()->assertJsonPath('by_hand', true);

        $this->leave('Asha');
        $this->runAt('08:30');

        $this->assertSame($this->riders['Bina']->id, Pickup::where('vendor_id', $this->shoes->id)->sole()->rider_id);
        $this->assertSame($this->riders['Asha']->id, $bags->refresh()->rider_id);
    }

    public function test_the_areas_backup_goes_when_the_vendor_has_none(): void
    {
        $area = DeliveryArea::create(['company_id' => $this->company->id, 'name' => 'Imadol']);
        PickupArea::create(['company_id' => $this->company->id, 'area_id' => $area->id, 'rider_id' => $this->riders['Asha']->id, 'backup_id' => $this->riders['Chandra']->id]);
        $this->set($this->bags, ['area_id' => $area->id]);
        $this->leave('Asha');
        $this->on('link');
        $this->runAt('08:01');
        $this->said($this->bags);

        $this->assertSame('Backup for Imadol, because Asha Rai is away', Pickup::sole()->rider_why);
        $this->assertSame($this->riders['Chandra']->id, Pickup::sole()->rider_id);
    }

    public function test_a_vendor_with_a_pickup_every_day_is_not_asked(): void
    {
        $this->set($this->shoes, ['ask' => 'always']);
        $this->set($this->bags, ['ask' => 'never']);
        $this->on('whatsapp');
        $this->runAt('08:01');

        $this->assertSame([], $this->sent);
        $this->assertSame($this->shoes->id, Pickup::sole()->vendor_id);
        $this->assertSame('standing', PickupAsk::sole()->answered_by);
    }

    public function test_a_vendor_answers_on_their_own_link(): void
    {
        $key = PickupVendor::where('vendor_id', $this->shoes->id)->value('answer_key');
        $this->getJson("/api/pickup-answer/{$key}")->assertOk()->assertJsonPath('open', false);
        $this->postJson("/api/pickup-answer/{$key}", ['answer' => 'yes'])->assertStatus(422);

        $this->on('sms');
        $this->runAt('08:01');
        $this->assertStringContainsString("/pickup/{$key}", collect($this->sent)->firstWhere('to', '9841000001')['text']);
        $this->postJson("/api/pickup-answer/{$key}", ['answer' => 'yes', 'slots' => ['morning']])->assertOk()
            ->assertExactJson(['vendor' => 'Sample shoes', 'day' => '2026-12-27', 'open' => true, 'answer' => 'yes', 'slots' => ['morning'], 'parcels' => null]);
        $this->assertSame('link', $this->ask($this->shoes)->answered_by);

        $this->at('12:01');
        $this->postJson("/api/pickup-answer/{$key}", ['answer' => 'no'])->assertStatus(422);
        $this->getJson('/api/pickup-answer/'.str_repeat('x', 24))->assertNotFound();
    }

    public function test_the_rider_sees_only_their_own_and_writes_what_they_got(): void
    {
        $this->on('link');
        $this->runAt('08:01');
        $this->said($this->shoes);
        $p = Pickup::sole();

        Sanctum::actingAs($this->riders['Bina'], ['*'], 'staff');
        $this->getJson('/api/rider/pickups')->assertOk()->assertJsonCount(0, 'pickups');
        $this->putJson("/api/rider/pickups/{$p->id}", ['status' => 'picked', 'inside' => 1])->assertNotFound();

        Sanctum::actingAs($this->riders['Asha'], ['*'], 'staff');
        $this->getJson('/api/rider/pickups')->assertOk()->assertJsonPath('pickups.0.vendor', 'Sample shoes');
        $this->putJson("/api/rider/pickups/{$p->id}", ['status' => 'picked'])->assertStatus(422);
        $this->putJson("/api/rider/pickups/{$p->id}", ['status' => 'picked', 'inside' => 4, 'outside' => 2])->assertOk();

        // Gone and back: a later "no" doesn't undo it.
        $this->at('09:00');
        $key = PickupVendor::where('vendor_id', $this->shoes->id)->value('answer_key');
        $this->postJson("/api/pickup-answer/{$key}", ['answer' => 'no'])->assertOk();
        $this->assertSame('picked', $p->refresh()->status);

        Sanctum::actingAs($this->admin);
        $this->putJson($this->url('/'.$p->id), ['verified' => true])->assertOk()->assertJsonPath('verified_by', 'Admin');
    }

    public function test_the_scheduler_gets_the_list_in_slack_twice_a_day(): void
    {
        DmsStatusReport::create(['company_id' => $this->company->id, 'slack_bot_token' => 'xoxb-test', 'slack_channel_id' => 'C0000000001']);
        $this->on('link', ['slack_enabled' => true, 'slack_channel_id' => 'C0000000002']);
        $this->runAt('08:01');
        $this->said($this->shoes);
        $this->said($this->bags);
        $this->assertSame([], $this->slack);

        $this->runAt('10:01');
        $this->runAt('10:02');
        $this->assertCount(1, $this->slack);
        $text = json_encode($this->slack[0]);
        $this->assertStringContainsString('Asha Rai', $text);
        $this->assertStringContainsString('No rider yet', $text);
        $this->assertStringNotContainsString('9841', $text);

        $this->runAt('12:01');
        $this->runAt('12:02');
        $this->assertCount(2, $this->slack);
    }

    public function test_a_pasted_list_sets_riders_and_names_what_it_could_not_read(): void
    {
        Sanctum::actingAs($this->admin);
        PickupVendor::query()->delete();
        $this->postJson($this->url('/paste'), ['text' => "Vendor,Rider,Backup\nsample SHOES,Chandra,bina rai\nSample bags,Rai\nNobody shop,Asha"])
            ->assertOk()->assertJsonPath('set', 1)
            ->assertJsonPath('problems', ['Sample bags: "Rai" is not one rider.', 'Nobody shop: no vendor with this name.']);

        $v = PickupVendor::where('vendor_id', $this->shoes->id)->sole();
        $this->assertSame([$this->riders['Chandra']->id, $this->riders['Bina']->id, 'ask'], [$v->rider_id, $v->backup_id, $v->ask]);
    }

    public function test_the_page_the_settings_and_the_setup_answer(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson($this->url())->assertOk()->assertJsonPath('settings.enabled', false)->assertJsonPath('settings.send_by', 'link');
        $this->getJson($this->url('/setup'))->assertOk()->assertJsonCount(2, 'vendors');
        $this->putJson($this->url('/settings'), ['again_at' => '07:00'])->assertStatus(422);
        $this->putJson($this->url('/settings'), ['slack_enabled' => true])->assertStatus(422);
        $this->putJson($this->url('/settings'), ['enabled' => true, 'again_at' => '09:00'])->assertOk()->assertJsonPath('again_at', '09:00');
        $this->putJson($this->url('/vendors/'.$this->bags->id), ['ask' => 'always', 'rider_id' => $this->riders['Bina']->id])->assertOk()->assertJsonPath('ask', 'always');
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** A Sunday. */
    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-27 {$time}", 'Asia/Kathmandu'));
    }

    private function runAt(string $time): void
    {
        $this->at($time);
        $this->artisan('pickups:run')->assertSuccessful();
    }

    private function on(string $sendBy, array $more = []): void
    {
        PickupSetting::updateOrCreate(['company_id' => $this->company->id], ['enabled' => true, 'send_by' => $sendBy] + $more);
    }

    private function vendor(string $name, string $phone): DmsVendorAccount
    {
        return DmsVendorAccount::create([
            'company_id' => $this->company->id, 'config_id' => DmsSyncConfig::value('id'), 'dms_vendor_ref' => $phone, 'vendor_name' => $name, 'phone' => $phone, 'is_active' => true,
        ]);
    }

    private function set(DmsVendorAccount $vendor, array $values): void
    {
        PickupVendor::updateOrCreate(['vendor_id' => $vendor->id], ['company_id' => $this->company->id] + $values + ['ask' => 'ask']);
    }

    private function ask(DmsVendorAccount $vendor): PickupAsk
    {
        return PickupAsk::where('vendor_id', $vendor->id)->sole();
    }

    private function said(DmsVendorAccount $vendor): void
    {
        $key = PickupVendor::where('vendor_id', $vendor->id)->value('answer_key');
        $this->postJson("/api/pickup-answer/{$key}", ['answer' => 'yes', 'slots' => ['morning']])->assertOk();
    }

    private function write(string $phone, string $text): void
    {
        $this->travel(1)->minutes();
        $this->postJson('/api/vendor-messages/whatchimp/'.self::SECRET.'/in', ['phone_number' => '977'.$phone, 'message' => $text])->assertOk();
    }

    private function leave(string $rider): void
    {
        LeaveRequest::create([
            'company_id' => $this->company->id, 'staff_id' => $this->riders[$rider]->id, 'start_date' => '2026-12-27', 'end_date' => '2026-12-27',
            'is_half_day' => false, 'days_count' => 1, 'leave_type' => 'sick', 'status' => 'approved',
        ]);
    }

    private function url(string $more = ''): string
    {
        return "/api/companies/{$this->company->id}/pickups{$more}";
    }
}

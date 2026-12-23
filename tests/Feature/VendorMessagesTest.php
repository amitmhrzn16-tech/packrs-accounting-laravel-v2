<?php

namespace Tests\Feature;

use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsPackage;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use App\Models\NcmConfig;
use App\Models\NcmOrder;
use App\Models\User;
use App\Models\VendorChat;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Models\VendorNotice;
use App\Models\VendorOpenParcel;
use App\Services\Dms\RiderCodGroup;
use App\Services\VendorMessages\Notices;
use App\Services\VendorMessages\VendorPhones;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * WhatsApp and SMS to vendors, from the clock and the webhook to the provider.
 *
 * WhatChimp, Aakash and the DMS here are fakes that answer the way their
 * documentation says. What matters most is what must not happen: a message to
 * somebody who receives a parcel, one vendor's money told to another, the same
 * thing told twice, or anything leaving before it was switched on.
 */
class VendorMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'abcdefghijabcdefghijabcdefghijabcdefghij';

    private const RECEIVER = '9811111111';

    private Company $company;

    private User $admin;

    private VendorMessageSettings $settings;

    private DmsVendorAccount $kaapa;

    private DmsVendorAccount $deda;

    /** @var list<array{to: string, text: string, template: ?string, blanks: list<string>}> */
    private array $whatsApp = [];

    /** @var list<array{to: string, text: string}> */
    private array $sms = [];

    private string $whatsAppStatus = 'delivered';

    private ?string $whatChimpError = null;

    private ?string $aakashError = null;

    /** @var list<array{string, DmsVendorAccount, string}> number, vendor, status: what the DMS shows as open */
    private array $open = [];

    private bool $dmsBroken = false;

    /** @var array<int, string> page => html */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Sleep::fake();
        $this->at('2026-12-23 19:05');

        $this->admin = $this->user('admin@example.test', 'super_admin');
        $this->company = $this->company('Packrs Courier');
        DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);
        $this->settings = VendorMessageSettings::create([
            'company_id' => $this->company->id, 'mode' => 'live',
            'replies_on' => true, 'day_on' => true, 'paid_on' => true, 'paid_since' => now()->subDay(),
            'whatchimp_token' => 'wc-key', 'whatchimp_phone_number_id' => '123456789012', 'aakash_token' => 'aa-key',
            'webhook_secret' => self::SECRET, 'webhook_last_at' => now(), 'facts' => ['whatsapp' => '9800000001'],
        ]);
        $this->kaapa = $this->vendor('Kaapa footwear', '9841000001');
        $this->deda = $this->vendor('deda colllection', '9841000002');

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
    }

    // ── The evening report ──────────────────────────────────────────────────

    public function test_each_vendor_gets_one_report_with_only_their_own_figures(): void
    {
        $this->busyDay();
        $this->run1();
        $this->run1();

        $this->assertCount(2, $this->whatsApp);
        $this->assertSame([], $this->sms);
        $kaapa = $this->whatsApp[0];
        $this->assertSame('9779841000001', $kaapa['to']);
        $this->assertSame(Notices::DAY_TEMPLATE, $kaapa['template']);
        $this->assertSame(['Kaapa footwear', '23 Dec', '1', '2', 'Rs 3,000', '1', 'not checked today'], $kaapa['blanks']);
        $this->assertSame(['deda colllection', '23 Dec', '0', '1', 'Rs 700', '0', 'not checked today'], $this->whatsApp[1]['blanks']);
        $this->assertNobodyElseHeardAnything();
    }

    public function test_the_receiver_of_a_parcel_never_gets_a_message(): void
    {
        $this->busyDay();
        $this->paid('Kaapa footwear', 5000);
        $this->run1();
        $this->write(self::RECEIVER, 'mero parcel kaha pugyo KAAPA001');
        $this->travel(5)->minutes();
        $this->run1();

        $this->assertNobodyElseHeardAnything();
        $this->assertSame(0, VendorMessage::where('phone', self::RECEIVER)->count());
        $this->assertSame(0, VendorChat::where('phone', self::RECEIVER)->count());
    }

    public function test_nothing_leaves_in_practice_mode_and_only_the_test_phone_in_test_mode(): void
    {
        $this->busyDay();
        $this->settings->update(['mode' => 'practice']);
        $this->run1();
        $this->assertSame([[], []], [$this->whatsApp, $this->sms]);
        $this->assertSame(2, VendorMessage::where('status', VendorMessage::HELD)->count());

        VendorNotice::query()->delete();
        $this->settings->update(['mode' => 'test', 'test_phone' => '9841000002']);
        $this->run1();
        $this->assertSame(['9779841000002'], array_column($this->whatsApp, 'to'));
    }

    public function test_a_new_company_has_everything_off(): void
    {
        $this->busyDay();
        $this->settings->delete();
        Sanctum::actingAs($this->admin);
        $this->getJson($this->url())->assertOk()
            ->assertJson(['mode' => 'practice', 'replies_on' => false, 'day_on' => false, 'paid_on' => false]);
        $this->run1();
        $this->assertSame(0, VendorMessage::count());
    }

    public function test_the_report_waits_for_its_hour_and_for_fresh_dms_figures(): void
    {
        $this->busyDay();
        $this->at('2026-12-23 18:59');
        $this->run1();
        $this->at('2026-12-23 21:01');
        $this->run1();
        $this->assertSame([], $this->whatsApp);

        $this->at('2026-12-23 20:00');
        DmsRiderAssignment::query()->update(['last_seen_at' => now()->subHours(3)]);
        $this->run1();
        $this->assertSame([], $this->whatsApp);

        DmsRiderAssignment::query()->update(['last_seen_at' => now()->subHour()]);
        $this->run1();
        $this->assertCount(2, $this->whatsApp);
    }

    public function test_a_parcel_that_waited_yesterday_too_is_no_news_on_its_own(): void
    {
        $this->rider('KAAPA009', $this->kaapa, 'Postponed', ['assigned_date' => '2026-12-22', 'created_date' => '2026-12-21']);
        $this->run1();
        $this->assertSame([], $this->whatsApp);
        $this->assertSame('Nothing new today.', VendorNotice::sole()->note);
    }

    // ── Late parcels ────────────────────────────────────────────────────────

    public function test_a_parcel_that_stood_still_for_two_days_is_named_to_its_own_vendor(): void
    {
        $this->open = [['KAAPA011', $this->kaapa, 'Receive'], ['KAAPA012', $this->kaapa, 'Receive'], ['KAAPA013', $this->kaapa, 'Postponed'], ['DEDA0011', $this->deda, 'Receive']];
        $this->evening('2026-12-21');
        $this->assertSame([], $this->whatsApp);
        $this->open[1][2] = 'Ready to Deliver';
        $this->evening('2026-12-22');
        // Handed over on the last day, so it is no longer open.
        unset($this->open[3]);
        $this->evening('2026-12-23');

        // Nothing else happened to Kaapa that day: becoming late is the news.
        $this->assertSame(['9779841000001'], array_column($this->whatsApp, 'to'));
        $this->assertSame('KAAPA011 (at our office), KAAPA013 (moved to another day)', $this->whatsApp[0]['blanks'][6]);

        // The next evening the same parcels are no news, and the third joins them.
        $this->evening('2026-12-24');
        $this->assertCount(2, $this->whatsApp);
        $this->assertStringContainsString('KAAPA012 (out for delivery)', $this->whatsApp[1]['blanks'][6]);
        $this->evening('2026-12-25');
        $this->assertCount(2, $this->whatsApp);
    }

    public function test_a_parcel_ncm_delivered_or_is_bringing_back_is_not_called_late(): void
    {
        foreach (['NCMDONE1', 'NCMBACK1', 'NCMSLOW1', 'NCMNONE1', 'NCMMOVE1'] as $number) {
            $this->open[] = [$number, $this->kaapa, 'In Transit'];
        }
        $this->ncm('1', 'NCMDONE1', 'Delivered 21/12/2026', 'cod_pending');
        $this->ncm('2', 'NCMBACK1', 'Arrived', 'in_transit');
        $this->ncm('2-RTV', 'NCMBACK1', 'Dispatched', 'in_transit');
        $this->ncm('3', 'NCMSLOW1', 'Arrived', 'in_transit');
        $this->ncm('4', 'NCMSLOW1', 'Cancelled', 'cancelled');
        $moving = $this->ncm('5', 'NCMMOVE1', 'Dispatched', 'in_transit');
        $this->evening('2026-12-21');
        $moving->update(['ncm_status' => 'Sent for Delivery']);
        $this->evening('2026-12-22');
        $this->evening('2026-12-23');

        $this->assertSame('NCMSLOW1 (at the delivery branch)', $this->whatsApp[0]['blanks'][6]);
    }

    public function test_no_list_today_reads_as_not_checked_and_never_as_none(): void
    {
        $this->open = [['KAAPA011', $this->kaapa, 'Receive']];
        $this->evening('2026-12-21');
        $this->evening('2026-12-22');
        $this->busyDay();
        $this->dmsBroken = true;
        $this->evening('2026-12-23', works: false);
        $this->assertSame(['not checked today', 'not checked today'], array_column(array_column($this->whatsApp, 'blanks'), 6));
        $this->assertSame('2026-12-21', VendorOpenParcel::sole()->since->toDateString(), 'What was known stays.');
    }

    public function test_stale_ncm_figures_stop_the_read(): void
    {
        $this->open = [['KAAPA011', $this->kaapa, 'Receive']];
        NcmConfig::create(['company_id' => $this->company->id, 'base_url' => 'https://ncm.example.test', 'last_sync_at' => now()->subHours(5)]);
        $this->artisan('vendors:messages', ['--open' => true])->assertFailed();
        $this->assertNull($this->settings->fresh()->open_read_on);
    }

    public function test_five_are_named_the_rest_counted_and_report_lists_them(): void
    {
        foreach (range(1, 7) as $i) {
            $this->open[] = ["KAAPA02{$i}", $this->kaapa, 'Receive'];
        }
        $this->evening('2026-12-21');
        $this->evening('2026-12-22');
        $this->evening('2026-12-23');
        $names = $this->whatsApp[0]['blanks'][6];
        $this->assertStringContainsString('KAAPA025 (at our office) and 2 more', $names);
        $this->assertStringNotContainsString('KAAPA026', $names);

        $this->settings->update(['day_on' => false]);
        $report = $this->ask('report please send');
        $this->assertStringNotContainsString('KAAPA027', $report);
        $this->assertStringContainsString("No change for 2 days: 7\n", $this->ask('report'));
        $this->assertStringContainsString('KAAPA027: at our office', end($this->whatsApp)['text']);

        VendorNotice::query()->delete();
        $this->settings->update(['day_on' => true, 'send_by' => 'sms']);
        $this->run1();
        $this->assertStringContainsString('7 not moved for 2 days.', $this->sms[0]['text']);
        $this->assertLessThanOrEqual(160, strlen($this->sms[0]['text']));
    }

    public function test_where_a_parcel_is_comes_from_ncm_when_ncm_has_it(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->parcel('NCMDONE1', $this->kaapa, 'In Transit');
        $this->parcel('NCMNONE1', $this->kaapa, 'In Transit');
        $this->ncm('1', 'NCMDONE1', 'Delivered 21/12/2026', 'cod_pending');
        $this->assertStringContainsString('NCMDONE1: delivered', $this->ask('where is NCMDONE1'));
        $this->assertStringContainsString('NCMNONE1: on the way', $this->ask('where is NCMNONE1'));
    }

    // ── SMS ─────────────────────────────────────────────────────────────────

    public function test_sms_only_sends_one_plain_sms_of_160_letters_at_most(): void
    {
        $long = $this->vendor('Rashmila’s facial house & Beauty care and spa of Kathmandu valley', '9841000003');
        $this->parcel('LONG0001', $long, 'Delivered', ['cod_amount' => 1234567, 'delivery_date' => '2026-12-23']);
        $this->rider('LONG0002', $long, 'Postponed');
        $this->settings->update(['send_by' => 'sms']);
        $this->run1();

        $this->assertSame([], $this->whatsApp);
        $text = $this->sms[0]['text'];
        $this->assertSame('9841000003', $this->sms[0]['to']);
        $this->assertLessThanOrEqual(160, strlen($text));
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $text);
        $this->assertStringContainsString('1 delivered, COD Rs 1,234,567. 1 need your answer.', $text);
        $this->assertStringEndsWith('wa.me/9779800000001?text=REPORT', $text);
    }

    public function test_an_sms_follows_only_a_whatsapp_message_that_did_not_arrive(): void
    {
        $this->busyDay();
        $this->whatsAppStatus = 'sent';
        $this->run1();
        $this->travel(30)->minutes();
        $this->run1();
        $this->assertSame([], $this->sms);

        $this->travel(20)->minutes();
        $this->run1();
        $this->run1();
        $this->assertCount(2, $this->sms);
        $this->assertCount(2, $this->whatsApp);
        $this->assertNobodyElseHeardAnything();
    }

    public function test_no_sms_follows_a_delivered_one(): void
    {
        $this->busyDay();
        $this->run1();
        $this->travel(50)->minutes();
        $this->run1();
        $this->assertSame([], $this->sms);
        $this->assertSame(2, VendorMessage::where('status', VendorMessage::DELIVERED)->count());
    }

    public function test_when_whatchimp_is_down_the_reports_go_by_sms(): void
    {
        $this->busyDay();
        $this->whatChimpError = 'Your API token expired';
        $this->run1();
        $this->assertCount(2, $this->sms);
        $this->assertSame('WhatChimp said: Your API token expired', $this->settings->fresh()->last_problem);
    }

    public function test_an_empty_sms_account_stops_the_run_and_says_so(): void
    {
        $this->busyDay();
        $this->settings->update(['send_by' => 'sms']);
        $this->aakashError = 'Insufficient balance aa-key';
        $this->run1();
        $this->assertSame(1, VendorNotice::count());
        $this->assertSame('Aakash said: Insufficient balance [hidden]', $this->settings->fresh()->last_problem);
    }

    public function test_the_daily_limit_holds(): void
    {
        $this->busyDay();
        $this->settings->update(['send_by' => 'sms', 'sms_daily_limit' => 1]);
        $this->run1();
        $this->assertCount(1, $this->sms);
        $this->assertSame("Today's limit is used up.", VendorNotice::where('status', VendorNotice::FAILED)->sole()->note);
    }

    // ── COD paid ────────────────────────────────────────────────────────────

    public function test_a_completed_cash_out_is_told_once_to_that_vendor_only(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->paid('Kaapa Footwear (Chabahil)', 12500);
        $this->paid('Kaapa footwear', 900, ['status' => 'pending']);
        $this->run1();
        $this->assertSame([], $this->whatsApp, 'It waits ten minutes for a correction.');

        $this->travel(11)->minutes();
        $this->run1();
        $this->run1();
        $this->assertCount(1, $this->whatsApp);
        $this->assertSame('9779841000001', $this->whatsApp[0]['to']);
        $this->assertSame(Notices::PAID_TEMPLATE, $this->whatsApp[0]['template']);
        $this->assertSame('Rs 12,500', $this->whatsApp[0]['blanks'][1]);
    }

    public function test_money_with_an_unclear_name_is_told_to_nobody(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->vendor('KAAPA FOOTWEAR (Bhaktapur)', '9841000009');
        $this->paid('Kaapa footwear', 5000);
        $this->paid('Kaapa', 700);
        $this->travel(11)->minutes();
        $this->run1();
        $this->assertSame([[], []], [$this->whatsApp, $this->sms]);
        $this->assertSame(2, VendorNotice::where('status', VendorNotice::SKIPPED)->count());
    }

    public function test_switching_payments_on_does_not_announce_old_ones(): void
    {
        $this->settings->update(['day_on' => false, 'paid_on' => false]);
        $this->paid('Kaapa footwear', 5000);
        $this->travel(20)->minutes();
        Sanctum::actingAs($this->admin);
        $this->putJson($this->url(), ['paid_on' => true])->assertOk();
        $this->run1();
        $this->assertSame([], $this->whatsApp);
    }

    // ── Who the number belongs to ───────────────────────────────────────────

    public function test_office_numbers_and_shared_fillers_are_not_vendors(): void
    {
        $this->busyDay();
        $this->kaapa->update(['phone' => '9801367015']);
        $this->deda->update(['phone' => '9812345678']);
        foreach (['A', 'B', 'C'] as $n) {
            $this->vendor("Shop {$n}", '9812345678');
        }
        $this->run1();
        $this->assertSame([[], []], [$this->whatsApp, $this->sms]);
        $this->assertSame(2, VendorNotice::where('note', 'No usable mobile number in the DMS.')->count());
    }

    public function test_the_numbers_come_from_the_vendor_rows_of_the_dms(): void
    {
        $this->users[1] = $this->usersPage([
            ['Vendor', 'Kaapa footwear', '+977 984-1777777'],
            ['Rider', 'deda colllection', '9841888888'],
            ['Vendor', 'Not known here', '9841999999'],
        ]);
        $done = app(VendorPhones::class)->sync($this->company->id);
        $this->assertSame(['read' => 2, 'saved' => 1, 'unclear' => 0], $done);
        $this->assertSame('9841777777', $this->kaapa->fresh()->phone);
        $this->assertNull($this->deda->fresh()->phone, 'No longer an active vendor in the DMS.');
    }

    public function test_two_numbers_for_one_vendor_are_not_guessed_between(): void
    {
        $this->users[1] = $this->usersPage([
            ['Vendor', 'Kaapa footwear', '9841777777'], ['Vendor', 'Kaapa footwear', '9841666666'],
            ['Vendor', 'deda colllection', '9841000002'], ['Vendor', 'deda colllection', '9841555555'],
        ]);
        $this->assertSame(2, app(VendorPhones::class)->sync($this->company->id)['unclear']);
        $this->assertNull($this->kaapa->fresh()->phone);
        $this->assertSame('9841000002', $this->deda->fresh()->phone);
    }

    public function test_a_changed_dms_page_keeps_the_numbers_we_have(): void
    {
        $this->users[1] = '<html><body><p>Moved</p></body></html>';
        try {
            app(VendorPhones::class)->sync($this->company->id);
            $this->fail('It should have said so.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('page may have changed', $e->getMessage());
        }
        $this->assertSame('9841000001', $this->kaapa->fresh()->phone);
    }

    // ── Answers ─────────────────────────────────────────────────────────────

    public function test_a_vendor_who_writes_is_answered_after_the_team_had_two_minutes(): void
    {
        $this->busyDay();
        $this->settings->update(['day_on' => false]);
        $this->write('9841000001', 'HISAB');
        $this->run1();
        $this->assertSame([], $this->whatsApp);

        $this->travel(3)->minutes();
        $this->run1();
        $this->run1();
        $this->assertCount(1, $this->whatsApp);
        $this->assertNull($this->whatsApp[0]['template']);
        $text = $this->whatsApp[0]['text'];
        $this->assertStringContainsString('Deliver bhayo: 2, COD Rs 3,000', $text);
        $this->assertStringContainsString('KAAPA004: receiver le phone uthaena', $text);
        $this->assertStringContainsString('Packrs auto reply', $text);
        $this->assertStringNotContainsString('DEDA', $text);
    }

    public function test_the_team_answering_first_keeps_the_bot_quiet(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->write('9841000001', 'pickup chahiyo');
        $this->write('9841000001', 'Huncha, 4 baje aauchhau', 'out');
        $this->travel(3)->minutes();
        $this->run1();
        $this->assertSame([], $this->whatsApp);
    }

    public function test_another_vendors_parcel_reads_like_one_that_does_not_exist(): void
    {
        $this->busyDay();
        $this->settings->update(['day_on' => false]);
        $theirs = $this->ask('DEDA0001 kaha pugyo');
        $none = $this->ask('ZZZZ9999 kaha pugyo');
        $this->assertSame(str_replace('DEDA0001', '#', $theirs), str_replace('ZZZZ9999', '#', $none));
        $this->assertStringContainsString('bhetiyena', $theirs);
    }

    public function test_a_decision_on_a_parcel_goes_to_a_person(): void
    {
        $this->busyDay();
        $this->settings->update(['day_on' => false]);
        $this->ask('KAAPA004 bholi pathaidinu');
        $this->assertSame('Decision on KAAPA004.', VendorChat::sole()->needs_person_why);
    }

    public function test_a_changed_payment_account_is_never_taken_by_chat(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->assertStringContainsString('call garera confirm', $this->ask('mero bank account change garnu paryo'));
        $this->assertStringContainsString('Phone them', VendorChat::sole()->needs_person_why);
    }

    public function test_it_says_it_is_a_bot_and_hands_over_on_request(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->assertStringContainsString('not a person', $this->ask('is this a bot?'));
        $this->assertNull(VendorChat::sole()->needs_person_at);
        $this->ask('human');
        $this->assertSame('Asks for a person.', VendorChat::sole()->needs_person_why);
    }

    public function test_stop_ends_the_reports_and_start_brings_them_back(): void
    {
        $this->busyDay();
        $this->settings->update(['day_on' => false]);
        $this->ask('STOP');
        $this->settings->update(['day_on' => true, 'send_by' => 'both']);
        $before = count($this->whatsApp);
        $this->run1();
        $this->assertSame(['9779841000002'], array_column(array_slice($this->whatsApp, $before), 'to'));
        $this->assertSame([], $this->sms);

        $this->ask('start');
        $this->assertNull(VendorChat::where('phone', '9841000001')->sole()->stopped_at);
    }

    public function test_a_report_to_somebody_who_wrote_today_is_a_plain_message(): void
    {
        $this->busyDay();
        VendorChat::create(['company_id' => $this->company->id, 'phone' => '9841000001', 'vendor_name' => 'Kaapa footwear', 'last_in_at' => now()->subHours(3)]);
        $this->run1();
        $this->assertSame([null, Notices::DAY_TEMPLATE], array_column($this->whatsApp, 'template'));
    }

    // ── The web address ─────────────────────────────────────────────────────

    public function test_the_web_address_needs_its_secret_and_drops_a_repeat(): void
    {
        $post = ['phone_number' => '9779841000001', 'message' => 'hello', 'wa_message_id' => 'wamid.1'];
        $this->postJson('/api/vendor-messages/whatchimp/'.str_repeat('x', 40).'/in', $post)->assertUnauthorized();
        $this->postJson('/api/vendor-messages/whatchimp/short/in', $post)->assertUnauthorized();
        $this->assertSame(0, VendorMessage::count());

        $url = '/api/vendor-messages/whatchimp/'.self::SECRET.'/in';
        $this->postJson($url, $post)->assertOk();
        $this->postJson($url, $post)->assertOk();
        $this->assertSame(1, VendorMessage::count());
    }

    public function test_it_finds_the_phone_and_text_in_a_nested_post_and_notes_one_it_cannot_read(): void
    {
        $url = '/api/vendor-messages/whatchimp/'.self::SECRET.'/in';
        $this->postJson($url, ['data' => ['to' => '9779800000001', 'subscriber_id' => '9779841000001-104', 'message' => ['text' => 'hisab']]])->assertOk();
        $this->assertSame('hisab', VendorMessage::sole()->body);

        $this->postJson($url, ['odd' => ['thing' => 'private words']])->assertOk();
        $this->assertSame('odd.thing', $this->settings->fresh()->webhook_unread);
    }

    // ── The settings card ───────────────────────────────────────────────────

    public function test_only_a_company_admin_sees_the_card_and_no_key_ever_comes_back(): void
    {
        $staff = $this->user('staff@example.test', 'accountant');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $staff->id, 'role' => 'accountant']);
        Sanctum::actingAs($staff);
        $this->getJson($this->url())->assertForbidden();
        $this->putJson($this->url(), ['mode' => 'live'])->assertForbidden();
        $this->postJson($this->url('test'), ['channel' => 'sms'])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $body = $this->getJson($this->url())->assertOk()->assertJson(['has_whatchimp_token' => true, 'has_aakash_token' => true])->getContent();
        $this->assertStringNotContainsString('wc-key', $body);
        $this->assertStringNotContainsString('aa-key', $body);
        $this->putJson($this->url(), ['aakash_token' => '', 'whatsapp_daily_limit' => 10])->assertOk();
        $this->assertSame('aa-key', $this->settings->fresh()->aakash_token);
    }

    public function test_going_live_is_refused_while_something_is_missing(): void
    {
        $this->settings->update(['mode' => 'practice', 'aakash_token' => null, 'webhook_last_at' => null]);
        DmsVendorAccount::query()->update(['phone' => null]);
        Sanctum::actingAs($this->admin);
        $this->assertCount(3, $this->putJson($this->url(), ['mode' => 'live'])->assertUnprocessable()->json('problems'));
        $this->assertSame('practice', $this->settings->fresh()->mode);
    }

    public function test_the_test_button_reaches_the_test_phone_and_the_check_sends_nothing(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson($this->url('test'), ['channel' => 'sms'])->assertUnprocessable();
        $this->putJson($this->url(), ['mode' => 'test', 'test_phone' => '+977 9860000000'])->assertOk();
        $this->postJson($this->url('test'), ['channel' => 'sms'])->assertOk();
        $this->assertSame(['9860000000'], array_column($this->sms, 'to'));

        $this->postJson($this->url('check'))->assertOk()
            ->assertJson(['sms_left' => 450, 'templates' => [Notices::DAY_TEMPLATE => 'approved', Notices::PAID_TEMPLATE => 'not made yet'], 'problems' => []]);
        $this->postJson($this->url('try'), ['message' => 'hello', 'vendor_name' => 'Kaapa footwear'])->assertOk()->assertJson(['intent' => 'hello']);
        $this->assertCount(1, $this->sms);
        $this->assertSame([], $this->whatsApp);
    }

    // ── Setting the scene ───────────────────────────────────────────────────

    private function busyDay(): void
    {
        $this->parcel('KAAPA001', $this->kaapa, 'Receive', ['created_date' => '2026-12-23']);
        // In both lists, and only the older copy says when it was delivered.
        $this->parcel('KAAPA002', $this->kaapa, 'Ready to Deliver', ['cod_amount' => 1000]);
        $this->rider('KAAPA002', $this->kaapa, 'Delivered', ['cod_amount' => 1000, 'delivery_date' => '2026-12-23']);
        $this->rider('KAAPA003', $this->kaapa, 'Verified', ['cod_amount' => 2000, 'delivery_date' => '2026-12-23']);
        $this->rider('KAAPA004', $this->kaapa, 'Call Not Received');
        $this->rider('KAAPA005', $this->kaapa, 'Cancelled', ['cod_amount' => 9000, 'delivery_date' => '2026-12-23']);
        $this->rider('KAAPA006', $this->kaapa, 'Delivered', ['cod_amount' => 4000, 'delivery_date' => '2026-12-22']);
        $this->rider('DEDA0001', $this->deda, 'Delivered', ['cod_amount' => 700, 'delivery_date' => '2026-12-23']);
        // A shop whose name begins the same way.
        $this->rider('OTHER001', $this->vendor('Kaapa footwear kids', null), 'Delivered', ['cod_amount' => 50000, 'delivery_date' => '2026-12-22']);
    }

    private function parcel(string $number, DmsVendorAccount $vendor, string $status, array $more = []): void
    {
        DmsPackage::create($more + [
            'company_id' => $this->company->id, 'package_number' => $number, 'vendor_name' => $vendor->vendor_name,
            'customer_name' => 'Receiver', 'customer_phone' => self::RECEIVER, 'status' => $status,
            'cod_amount' => 0, 'delivery_charge' => 0, 'created_date' => '2026-12-21',
        ]);
    }

    private function rider(string $number, DmsVendorAccount $vendor, string $status, array $more = []): void
    {
        DmsRiderAssignment::create($more + [
            'company_id' => $this->company->id, 'package_number' => $number, 'vendor_name' => $vendor->vendor_name,
            'customer_name' => 'Receiver', 'customer_phone' => self::RECEIVER, 'status' => $status,
            'cod_group' => RiderCodGroup::forStatus($status), 'rider_name' => 'Rider', 'rider_key' => 'rider',
            'cod_amount' => 0, 'created_date' => '2026-12-21', 'assigned_date' => '2026-12-23',
            'first_seen_at' => now(), 'last_seen_at' => now()->addSecond(),
        ]);
    }

    /** The DMS is read at 18:07 and the report goes out at 19:05. */
    private function evening(string $day, bool $works = true): void
    {
        $this->at("{$day} 18:07");
        // Run now: kept in a variable, it would wait for the end of this method.
        $this->artisan('vendors:messages', ['--open' => true])->assertExitCode($works ? 0 : 1)->run();
        $this->at("{$day} 19:05");
        // Somebody else's parcel, so that the DMS figures count as fresh.
        DmsRiderAssignment::where('package_number', 'FRESH001')->delete();
        $this->rider('FRESH001', new DmsVendorAccount(['vendor_name' => 'Nobody we know']), 'Delivered', ['delivery_date' => $day]);
        DmsRiderAssignment::query()->update(['last_seen_at' => now()]);
        $this->run1();
    }

    private function ncm(string $id, string $number, string $status, string $bucket): NcmOrder
    {
        return NcmOrder::create([
            'company_id' => $this->company->id, 'ncm_order_id' => $id, 'vendor_order_ref' => $number,
            'ncm_status' => $status, 'payment_bucket' => $bucket, 'order_date' => '2026-12-20',
        ]);
    }

    private function paid(string $vendor, float $amount, array $more = []): void
    {
        CodCashout::create($more + [
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'date' => '2026-12-23',
            'collection_amount' => $amount, 'cashout_amount' => $amount, 'payment_method' => 'cash',
            'reference_no' => uniqid('R'), 'status' => 'completed', 'created_by' => $this->admin->id,
        ]);
    }

    private function vendor(string $name, ?string $phone): DmsVendorAccount
    {
        return DmsVendorAccount::create([
            'company_id' => $this->company->id, 'config_id' => DmsSyncConfig::value('id'),
            'dms_vendor_ref' => uniqid(), 'vendor_name' => $name, 'phone' => $phone, 'is_active' => true,
        ]);
    }

    private function write(string $phone, string $text, string $way = 'in'): void
    {
        $this->postJson('/api/vendor-messages/whatchimp/'.self::SECRET.'/'.$way, ['phone_number' => '977'.$phone, 'message' => $text])->assertOk();
    }

    /** Kaapa writes, two minutes pass, and this is the answer. */
    private function ask(string $text): string
    {
        $this->write('9841000001', $text);
        $this->travel(3)->minutes();
        $this->run1();

        return end($this->whatsApp)['text'];
    }

    private function run1(): void
    {
        $this->artisan('vendors:messages')->assertSuccessful();
    }

    private function url(string $more = ''): string
    {
        return rtrim("/api/companies/{$this->company->id}/integrations/vendor-messages/{$more}", '/');
    }

    private function at(string $kathmandu): void
    {
        $this->travelTo(CarbonImmutable::parse($kathmandu, 'Asia/Kathmandu'));
    }

    private function assertNobodyElseHeardAnything(): void
    {
        $to = array_merge(array_column($this->whatsApp, 'to'), array_column($this->sms, 'to'));
        $this->assertSame([], array_diff($to, ['9779841000001', '9779841000002', '9841000001', '9841000002']));
        foreach (array_merge(array_column($this->whatsApp, 'text'), array_column($this->sms, 'text')) as $text) {
            $this->assertStringNotContainsString(self::RECEIVER, $text);
        }
    }

    private function company(string $name): Company
    {
        return Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->admin->id,
        ]);
    }

    private function user(string $email, string $role): User
    {
        return User::create([
            'name' => 'U', 'email' => $email, 'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    // ── The other side ──────────────────────────────────────────────────────

    private function answer(Request $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $host = parse_url($r->url(), PHP_URL_HOST);

        if ($host === 'app.whatchimp.com') {
            $this->assertStringNotContainsString('wc-key', $r->url());
            if ($this->whatChimpError !== null) {
                return Http::response(['status' => '0', 'message' => $this->whatChimpError]);
            }

            return match ($path) {
                '/api/v1/whatsapp/send' => $this->takeWhatsApp($r),
                '/api/v1/whatsapp/get/conversation' => Http::response(['status' => '1', 'message' => array_map(
                    fn (int $i) => ['wa_message_id' => "wamid.{$i}", 'message_status' => $this->whatsAppStatus, 'failed_reason' => null],
                    array_keys($this->whatsApp),
                )]),
                '/api/v1/whatsapp/template/list' => Http::response(['status' => '1', 'message' => ['template_name' => Notices::DAY_TEMPLATE, 'status' => 'Approved']]),
            };
        }
        if ($host === 'sms.aakashsms.com') {
            if ($this->aakashError !== null) {
                return Http::response(['error' => true, 'message' => $this->aakashError]);
            }
            if ($path === '/sms/v1/credit') {
                return Http::response(['available_credit' => 450, 'total_sms_sent' => 0]);
            }
            $this->sms[] = ['to' => $r['to'], 'text' => $r['text']];

            return Http::response(['error' => false, 'data' => ['valid' => [['id' => count($this->sms), 'mobile' => $r['to'], 'credit' => 1, 'status' => 'queued']], 'invalid' => []]]);
        }

        return match ($path) {
            '/dmsadmin/login' => Http::response('<form action="/dmsadmin/account/userLogin" method="post"><input name="username"><input type="password" name="password"></form>'),
            '/dmsadmin/account/userLogin' => Http::response('<html>Dashboard</html>'),
            '/dmsadmin/package' => $this->openPage($r),
            '/dmsadmin/users' => Http::response($this->users[(int) $r['page']] ?? $this->usersPage([])),
        };
    }

    private function takeWhatsApp(Request $r)
    {
        $blanks = [];
        for ($i = 1; isset($r['variable'.$i]); $i++) {
            $blanks[] = $r['variable'.$i];
        }
        $this->whatsApp[] = ['to' => $r['phone_number'], 'text' => $r['message'] ?? '', 'template' => $r['template_name'] ?? null, 'blanks' => $blanks];

        return Http::response(['status' => '1', 'wa_message_id' => 'wamid.'.(count($this->whatsApp) - 1), 'message' => 'Message sent successfully.']);
    }

    /** All Packages, answering for the family of statuses it was asked for. */
    private function openPage(Request $r)
    {
        if ($this->dmsBroken) {
            return Http::response('Busy', 503);
        }
        $late = array_intersect((array) ($r['package_status'] ?? []), ['103', '104']) !== [];
        $body = implode('', array_map(
            fn ($p) => "<tr><td>1</td><td>Chabahil</td><td>{$p[0]}</td><td>{$p[1]->vendor_name}</td><td>Receiver</td><td>".self::RECEIVER."</td><td>2026-12-20</td><td>500</td><td>Inside Valley</td><td>{$p[2]}</td></tr>",
            array_filter($this->open, fn ($p) => in_array($p[2], ['Postponed', 'Call Not Received'], true) === $late),
        ));

        return Http::response('<html><body><table><thead><tr><th>S.no.</th><th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer</th><th>Mobile</th><th>Created Date</th><th>Package Amount</th><th>Package Type</th><th>Status</th></tr></thead><tbody>'.$body.'</tbody></table></body></html>');
    }

    /** @param list<array{string, string, string}> $rows role, vendor, mobile */
    private function usersPage(array $rows): string
    {
        $body = implode('', array_map(fn ($r) => "<tr><td>1</td><td>Chabahil</td><td>Somebody</td><td>{$r[0]}</td><td>{$r[1]}</td><td>{$r[2]}</td><td>a@b.test</td><td>2026-01-01</td><td>Active</td><td></td></tr>", $rows));

        return "<html><body><table><thead><tr><th>S.no.</th><th>Branch</th><th>Name</th><th>User Role</th><th>Vendor Name</th><th>Mobile Number</th><th>Email</th><th>Submitted Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>{$body}</tbody></table></body></html>";
    }
}

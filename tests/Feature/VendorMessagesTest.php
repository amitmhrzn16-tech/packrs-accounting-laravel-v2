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

    private const NEW_KEY = 'wc_live_made-up-for-tests';

    private const RECEIVER = '9811111111';

    private Company $company;

    private User $admin;

    private VendorMessageSettings $settings;

    private DmsVendorAccount $sample;

    private DmsVendorAccount $second;

    /** @var list<array{to: string, text: string, template: ?string, blanks: list<string>}> */
    private array $whatsApp = [];

    /** @var list<array{to: string, text: string}> */
    private array $sms = [];

    private string $whatsAppStatus = 'delivered';

    private ?string $whatChimpError = null;

    private ?string $aakashError = null;

    /** @var array<string, array<string, mixed>> number => the parcel as the DMS has it */
    private array $dms = [];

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
        $this->sample = $this->vendor('Sample shoes', '9841000001');
        $this->second = $this->vendor('second shop', '9841000002');

        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
    }

    // ── The evening report ──────────────────────────────────────────────────

    public function test_each_vendor_gets_one_report_with_only_their_own_figures(): void
    {
        $this->countedBusyDay();
        $this->run1();
        $this->run1();

        $this->assertCount(2, $this->whatsApp);
        $this->assertSame([], $this->sms);
        $sample = $this->whatsApp[0];
        $this->assertSame('9779841000001', $sample['to']);
        $this->assertSame(Notices::DAY_TEMPLATE, $sample['template']);
        $this->assertSame(['Sample shoes', '23 Dec', '22 Dec', '1', '2', 'Rs 3,000', '1', 'not known yet'], $sample['blanks']);
        $this->assertSame(['second shop', '23 Dec', '22 Dec', '0', '1', 'Rs 700', '0', 'not known yet'], $this->whatsApp[1]['blanks']);
        $this->assertNobodyElseHeardAnything();
    }

    public function test_the_receiver_of_a_parcel_never_gets_a_message(): void
    {
        $this->countedBusyDay();
        $this->paid('Sample shoes', 5000);
        $this->run1();
        $this->write(self::RECEIVER, 'mero parcel kaha pugyo SHOES001');
        $this->travel(5)->minutes();
        $this->run1();

        $this->assertNobodyElseHeardAnything();
        $this->assertSame(0, VendorMessage::where('phone', self::RECEIVER)->count());
        $this->assertSame(0, VendorChat::where('phone', self::RECEIVER)->count());
    }

    public function test_nothing_leaves_in_practice_mode_and_only_the_test_phone_in_test_mode(): void
    {
        $this->countedBusyDay();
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
        $this->countedBusyDay();
        $this->settings->delete();
        Sanctum::actingAs($this->admin);
        $this->getJson($this->url())->assertOk()
            ->assertJson(['mode' => 'practice', 'replies_on' => false, 'day_on' => false, 'paid_on' => false]);
        $this->run1();
        $this->assertSame(0, VendorMessage::count());
    }

    public function test_the_report_waits_for_its_hour_and_for_the_count_of_the_day(): void
    {
        $this->evening('2026-12-22');
        $this->busyDay();
        $this->at('2026-12-23 19:05');
        $this->run1();
        $this->assertSame([], $this->whatsApp, 'Yesterday was counted, today was not.');

        $this->countDay('2026-12-23');
        foreach (['18:59', '21:01'] as $time) {
            $this->at("2026-12-23 {$time}");
            $this->run1();
        }
        $this->assertSame([], $this->whatsApp);
        $this->at('2026-12-23 20:00');
        $this->run1();
        $this->assertCount(2, $this->whatsApp);
    }

    // ── The evening count ───────────────────────────────────────────────────

    public function test_ncm_deliveries_and_prepaid_parcels_are_in_the_figures(): void
    {
        // The DMS writes no delivery date for what NCM delivered. One it knows of, one it is still behind on.
        $this->dms('NCMVERI1', $this->sample, 'In Transit', ['cod' => 1500, 'outside' => true]);
        $this->dms('NCMLATE1', $this->sample, 'In Transit', ['cod' => 700, 'outside' => true]);
        $this->dms('PREPAID1', $this->sample, 'Receive');
        $veri = $this->ncm('1', 'NCMVERI1', 'Dispatched', 'in_transit', 1500);
        $late = $this->ncm('2', 'NCMLATE1', 'Arrived', 'in_transit', 700);
        $this->evening('2026-12-21');
        $this->evening('2026-12-22');
        $this->assertSame([], $this->whatsApp);

        $veri->update(['ncm_status' => 'Delivered 23/12/2026', 'payment_bucket' => 'cod_pending']);
        $late->update(['ncm_status' => 'Delivered 23/12/2026', 'payment_bucket' => 'cod_pending']);
        $this->dms('NCMVERI1', $this->sample, 'Verified', ['cod' => 1500, 'outside' => true, 'modified' => '2026-12-23']);
        $this->dms('PREPAID1', $this->sample, 'Delivered', ['delivered' => '2026-12-23']);
        $this->evening('2026-12-23');
        $this->assertSame(['Sample shoes', '23 Dec', '22 Dec', '0', '3', 'Rs 2,200'], array_slice($this->whatsApp[0]['blanks'], 0, 6));

        // Next day the DMS catches up and the office invoices. Nobody hears of the same money twice.
        $this->dms('NCMLATE1', $this->sample, 'Verified', ['cod' => 700, 'outside' => true, 'modified' => '2026-12-24']);
        $this->dms('NCMVERI1', $this->sample, 'Invoiced # 10001', ['cod' => 1500, 'outside' => true, 'modified' => '2026-12-24']);
        $this->evening('2026-12-24');
        $this->assertCount(1, $this->whatsApp);
    }

    public function test_what_happens_after_the_count_is_in_the_next_report(): void
    {
        $this->evening('2026-12-22');
        $this->dms('SHOES031', $this->sample, 'Delivered', ['cod' => 500, 'created' => '2026-12-23', 'delivered' => '2026-12-23']);
        $this->evening('2026-12-23');
        // Late the same evening.
        $this->dms('SHOES032', $this->sample, 'Delivered', ['cod' => 900, 'created' => '2026-12-23', 'delivered' => '2026-12-23']);
        $this->evening('2026-12-24');
        $this->assertSame([['1', '1', 'Rs 500'], ['1', '1', 'Rs 900']], array_map(fn ($m) => array_slice($m['blanks'], 3, 3), $this->whatsApp));
    }

    public function test_an_old_parcel_that_is_only_invoiced_now_is_not_counted(): void
    {
        $this->evening('2026-12-22');
        $this->dms('OLDONE01', $this->sample, 'Invoiced', ['cod' => 5000, 'outside' => true, 'created' => '2026-11-20', 'modified' => '2026-12-23']);
        $this->evening('2026-12-23');
        $this->assertSame([], $this->whatsApp);
    }

    public function test_no_report_when_ncm_money_fits_no_vendor(): void
    {
        $this->evening('2026-12-22');
        $this->busyDay();
        foreach (range(1, 3) as $i) {
            $this->ncm("9{$i}", "NOBODY0{$i}", 'Delivered 23/12/2026', 'cod_pending', 1000);
        }
        $this->evening('2026-12-23');
        $this->assertSame([], $this->whatsApp);
        $this->assertStringContainsString('3 of the 3 COD parcels', $this->settings->fresh()->count_problem);
        Sanctum::actingAs($this->admin);
        $this->settings->update(['mode' => 'practice']);
        $this->assertStringContainsString('3 of the 3', $this->putJson($this->url(), ['mode' => 'live'])->assertUnprocessable()->json('problems.0'));
    }

    public function test_live_is_refused_until_the_day_was_counted_twice(): void
    {
        $this->settings->update(['mode' => 'practice']);
        Sanctum::actingAs($this->admin);
        $live = fn () => $this->putJson($this->url(), ['mode' => 'live']);
        $this->assertStringContainsString('two evening counts', $live()->assertUnprocessable()->json('problems.0'));
        $this->evening('2026-12-22');
        $live()->assertUnprocessable();
        // Without the evening report there are no figures to get wrong.
        $this->putJson($this->url(), ['day_on' => false, 'mode' => 'live'])->assertOk();
        $this->putJson($this->url(), ['day_on' => true])->assertUnprocessable();
        $this->putJson($this->url(), ['day_on' => true, 'mode' => 'practice'])->assertOk();
        $this->evening('2026-12-23');
        $live()->assertOk();
    }

    public function test_stale_ncm_figures_or_a_broken_dms_stop_the_count_and_the_report(): void
    {
        $this->evening('2026-12-22');
        $this->busyDay();
        $ncm = NcmConfig::create(['company_id' => $this->company->id, 'base_url' => 'https://ncm.example.test']);
        $ncm->forceFill(['last_sync_at' => CarbonImmutable::parse('2026-12-23 10:00', 'Asia/Kathmandu')->utc()])->save();
        $this->evening('2026-12-23', works: false);
        $ncm->forceFill(['last_sync_at' => CarbonImmutable::parse('2026-12-23 17:00', 'Asia/Kathmandu')->utc()])->save();
        $this->dmsBroken = true;
        $this->evening('2026-12-23', works: false);
        $this->assertSame([], $this->whatsApp);

        $this->dmsBroken = false;
        $this->evening('2026-12-23');
        $this->assertCount(2, $this->whatsApp);
    }

    // ── Late parcels ────────────────────────────────────────────────────────

    public function test_a_parcel_that_stood_still_for_two_days_is_named_to_its_own_vendor(): void
    {
        $this->dms('SHOES011', $this->sample, 'Receive');
        $this->dms('SHOES012', $this->sample, 'Receive');
        $this->dms('SHOES013', $this->sample, 'Postponed');
        $this->dms('SCND0011', $this->second, 'Receive');
        $this->evening('2026-12-21');
        $this->dms('SHOES012', $this->sample, 'Ready to Deliver');
        $this->evening('2026-12-22');
        $this->assertSame([], $this->whatsApp);
        // Handed back on the last day, so it is no longer open.
        $this->dms('SCND0011', $this->second, 'Return Complete');
        $this->evening('2026-12-23');

        // Nothing else happened to Sample that day: becoming late is the news.
        $this->assertSame(['9779841000001'], array_column($this->whatsApp, 'to'));
        $this->assertSame('SHOES011 (at our office), SHOES013 (moved to another day)', $this->whatsApp[0]['blanks'][7]);

        // The next evening the same parcels are no news, and the third joins them.
        $this->evening('2026-12-24');
        $this->assertCount(2, $this->whatsApp);
        $this->assertStringContainsString('SHOES012 (out for delivery)', $this->whatsApp[1]['blanks'][7]);
        $this->evening('2026-12-25');
        $this->assertCount(2, $this->whatsApp);
    }

    public function test_a_parcel_ncm_is_moving_or_bringing_back_is_not_called_late(): void
    {
        foreach (['NCMBACK1', 'NCMSLOW1', 'NCMNONE1', 'NCMMOVE1'] as $number) {
            $this->dms($number, $this->sample, 'In Transit', ['outside' => true]);
        }
        $this->ncm('2', 'NCMBACK1', 'Arrived', 'in_transit');
        $this->ncm('2-RTV', 'NCMBACK1', 'Dispatched', 'in_transit');
        $this->ncm('3', 'NCMSLOW1', 'Arrived', 'in_transit');
        $this->ncm('4', 'NCMSLOW1', 'Cancelled', 'cancelled');
        $moving = $this->ncm('5', 'NCMMOVE1', 'Dispatched', 'in_transit');
        $this->evening('2026-12-21');
        $moving->update(['ncm_status' => 'Sent for Delivery']);
        $this->evening('2026-12-22');
        $this->evening('2026-12-23');

        $this->assertSame('NCMSLOW1 (at the delivery branch)', $this->whatsApp[0]['blanks'][7]);
    }

    public function test_five_are_named_the_rest_counted_and_report_lists_them(): void
    {
        foreach (range(1, 7) as $i) {
            $this->dms("SHOES02{$i}", $this->sample, 'Receive');
        }
        $this->evening('2026-12-21');
        $this->evening('2026-12-22');
        $this->evening('2026-12-23');
        $names = $this->whatsApp[0]['blanks'][7];
        $this->assertStringContainsString('SHOES025 (at our office) and 2 more', $names);
        $this->assertStringNotContainsString('SHOES026', $names);

        $this->settings->fresh()->update(['day_on' => false]);
        $this->assertStringContainsString("from the evening of 22 Dec to 23 Dec 5:52 PM\n", $this->ask('report'));
        $this->assertStringContainsString("No change for 2 days: 7\n", end($this->whatsApp)['text']);
        $this->assertStringContainsString('SHOES027: at our office', end($this->whatsApp)['text']);

        VendorNotice::query()->delete();
        $this->settings->fresh()->update(['day_on' => true, 'send_by' => 'sms']);
        $this->run1();
        $this->assertStringContainsString('7 not moved for 2 days.', $this->sms[0]['text']);
        $this->assertLessThanOrEqual(160, strlen($this->sms[0]['text']));
    }

    public function test_where_a_parcel_is_comes_from_ncm_when_ncm_has_it(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->parcel('NCMDONE1', $this->sample, 'In Transit');
        $this->parcel('NCMNONE1', $this->sample, 'In Transit');
        $this->ncm('1', 'NCMDONE1', 'Delivered 21/12/2026', 'cod_pending');
        $this->assertStringContainsString('NCMDONE1: delivered', $this->ask('where is NCMDONE1'));
        $this->assertStringContainsString('NCMNONE1: on the way', $this->ask('where is NCMNONE1'));
        // Prepaid, so only the evening count has it.
        $this->dms('PREPAID1', $this->sample, 'Receive');
        $this->artisan('vendors:messages', ['--count' => true])->assertSuccessful()->run();
        $this->assertStringContainsString('PREPAID1: at our office', $this->ask('where is PREPAID1'));
    }

    // ── SMS ─────────────────────────────────────────────────────────────────

    public function test_sms_only_sends_one_plain_sms_of_160_letters_at_most(): void
    {
        $long = $this->vendor('Somebody’s made up shop & a name that is much too long for one SMS', '9841000003');
        $this->settings->update(['send_by' => 'sms']);
        $this->evening('2026-12-22');
        $this->dms('LONG0001', $long, 'Delivered', ['cod' => 1234567, 'delivered' => '2026-12-23']);
        $this->dms('LONG0002', $long, 'Postponed');
        $this->evening('2026-12-23');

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
        $this->countedBusyDay();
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
        $this->countedBusyDay();
        $this->run1();
        $this->travel(50)->minutes();
        $this->run1();
        $this->assertSame([], $this->sms);
        $this->assertSame(2, VendorMessage::where('status', VendorMessage::DELIVERED)->count());
    }

    public function test_when_whatchimp_is_down_the_reports_go_by_sms(): void
    {
        $this->countedBusyDay();
        $this->whatChimpError = 'Your API token expired';
        $this->run1();
        $this->assertCount(2, $this->sms);
        $this->assertSame('WhatChimp said: Your API token expired', $this->settings->fresh()->last_problem);
    }

    public function test_an_empty_sms_account_stops_the_run_and_says_so(): void
    {
        $this->countedBusyDay();
        $this->settings->update(['send_by' => 'sms']);
        $this->aakashError = 'Insufficient balance aa-key';
        $this->run1();
        $this->assertSame(1, VendorNotice::count());
        $this->assertSame('Aakash said: Insufficient balance [hidden]', $this->settings->fresh()->last_problem);
    }

    public function test_the_daily_limit_holds(): void
    {
        $this->countedBusyDay();
        $this->settings->update(['send_by' => 'sms', 'sms_daily_limit' => 1]);
        $this->run1();
        $this->assertCount(1, $this->sms);
        $this->assertSame("Today's limit is used up.", VendorNotice::where('status', VendorNotice::FAILED)->sole()->note);
    }

    // ── COD paid ────────────────────────────────────────────────────────────

    public function test_a_completed_cash_out_is_told_once_to_that_vendor_only(): void
    {
        $this->settings->update(['day_on' => false]);
        $this->paid('Sample Shoes (Chabahil)', 12500);
        $this->paid('Sample shoes', 900, ['status' => 'pending']);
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
        $this->vendor('SAMPLE SHOES (Bhaktapur)', '9841000009');
        $this->paid('Sample shoes', 5000);
        $this->paid('Sample', 700);
        $this->travel(11)->minutes();
        $this->run1();
        $this->assertSame([[], []], [$this->whatsApp, $this->sms]);
        $this->assertSame(2, VendorNotice::where('status', VendorNotice::SKIPPED)->count());
    }

    public function test_switching_payments_on_does_not_announce_old_ones(): void
    {
        $this->settings->update(['day_on' => false, 'paid_on' => false]);
        $this->paid('Sample shoes', 5000);
        $this->travel(20)->minutes();
        Sanctum::actingAs($this->admin);
        $this->putJson($this->url(), ['paid_on' => true])->assertOk();
        $this->run1();
        $this->assertSame([], $this->whatsApp);
    }

    // ── Who the number belongs to ───────────────────────────────────────────

    public function test_office_numbers_and_shared_fillers_are_not_vendors(): void
    {
        $this->countedBusyDay();
        $this->sample->update(['phone' => '9801367015']);
        $this->second->update(['phone' => '9812345678']);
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
            ['Vendor', 'Sample shoes', '+977 984-1777777'],
            ['Rider', 'second shop', '9841888888'],
            ['Vendor', 'Not known here', '9841999999'],
        ]);
        $done = app(VendorPhones::class)->sync($this->company->id);
        $this->assertSame(['read' => 2, 'saved' => 1, 'unclear' => 0], $done);
        $this->assertSame('9841777777', $this->sample->fresh()->phone);
        $this->assertNull($this->second->fresh()->phone, 'No longer an active vendor in the DMS.');
    }

    public function test_two_numbers_for_one_vendor_are_not_guessed_between(): void
    {
        $this->users[1] = $this->usersPage([
            ['Vendor', 'Sample shoes', '9841777777'], ['Vendor', 'Sample shoes', '9841666666'],
            ['Vendor', 'second shop', '9841000002'], ['Vendor', 'second shop', '9841555555'],
        ]);
        $this->assertSame(2, app(VendorPhones::class)->sync($this->company->id)['unclear']);
        $this->assertNull($this->sample->fresh()->phone);
        $this->assertSame('9841000002', $this->second->fresh()->phone);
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
        $this->assertSame('9841000001', $this->sample->fresh()->phone);
    }

    // ── Answers ─────────────────────────────────────────────────────────────

    public function test_a_vendor_who_writes_is_answered_after_the_team_had_two_minutes(): void
    {
        $this->countedBusyDay();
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
        $this->assertStringContainsString('SHOES004: receiver le phone uthaena', $text);
        $this->assertStringContainsString('Packrs auto reply', $text);
        $this->assertStringNotContainsString('SCND', $text);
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
        $this->countedBusyDay();
        $this->settings->update(['day_on' => false]);
        $theirs = $this->ask('SCND0001 kaha pugyo');
        $none = $this->ask('ZZZZ9999 kaha pugyo');
        $this->assertSame(str_replace('SCND0001', '#', $theirs), str_replace('ZZZZ9999', '#', $none));
        $this->assertStringContainsString('bhetiyena', $theirs);
    }

    public function test_a_decision_on_a_parcel_goes_to_a_person(): void
    {
        $this->countedBusyDay();
        $this->settings->update(['day_on' => false]);
        $this->ask('SHOES004 bholi pathaidinu');
        $this->assertSame('Decision on SHOES004.', VendorChat::sole()->needs_person_why);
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
        $this->countedBusyDay();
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
        $this->countedBusyDay();
        VendorChat::create(['company_id' => $this->company->id, 'phone' => '9841000001', 'vendor_name' => 'Sample shoes', 'last_in_at' => now()->subHours(3)]);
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

    // ── WhatChimp's newer keys ──────────────────────────────────────────────

    private function newKey(): void
    {
        $this->settings->update(['whatchimp_token' => self::NEW_KEY, 'whatchimp_phone_number_id' => null]);
    }

    public function test_a_newer_key_goes_to_the_newer_address_without_a_phone_number_id(): void
    {
        $this->newKey();
        $this->countedBusyDay();
        $this->run1();

        $this->assertCount(2, $this->whatsApp);
        $this->assertSame('9779841000001', $this->whatsApp[0]['to']);
        $this->assertSame(Notices::DAY_TEMPLATE, $this->whatsApp[0]['template']);
        $this->assertSame(['Sample shoes', '23 Dec', '22 Dec', '1', '2', 'Rs 3,000', '1', 'not known yet'], $this->whatsApp[0]['blanks']);
        $this->assertSame(['msg_0', 'msg_1'], VendorMessage::orderBy('provider_id')->pluck('provider_id')->all());
        Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_HOST) === 'app.whatchimp.com');

        $this->travel(50)->minutes();
        $this->run1();
        $this->assertSame([], $this->sms);
        $this->assertSame(2, VendorMessage::where('status', VendorMessage::DELIVERED)->count());
    }

    public function test_a_newer_message_that_failed_is_followed_by_an_sms(): void
    {
        $this->newKey();
        $this->countedBusyDay();
        $this->run1();
        $this->whatsAppStatus = 'failed';
        $this->travel(50)->minutes();
        $this->run1();
        $this->assertCount(2, $this->sms);
        $this->assertSame('No WhatsApp here', VendorMessage::where('channel', 'whatsapp')->first()->note);
    }

    public function test_a_revoked_newer_key_says_so_sends_by_sms_and_is_not_shown(): void
    {
        $this->newKey();
        $this->countedBusyDay();
        $this->whatChimpError = 'This API key was revoked: '.self::NEW_KEY;
        $this->run1();
        $this->assertCount(2, $this->sms);
        $this->assertSame('WhatChimp said: This API key was revoked: [hidden] Create a new one.', $this->settings->fresh()->last_problem);

        Sanctum::actingAs($this->admin);
        $problems = $this->postJson($this->url('check'))->assertOk()->json('problems');
        $this->assertStringContainsString('revoked', $problems[0]);
        $this->assertStringNotContainsString(self::NEW_KEY, $this->getJson($this->url())->getContent());
    }

    public function test_the_check_reads_the_templates_with_a_newer_key(): void
    {
        $this->newKey();
        Sanctum::actingAs($this->admin);
        $this->postJson($this->url('check'))->assertOk()->assertJson(['problems' => [], 'templates' => [
            Notices::DAY_TEMPLATE => 'approved', Notices::PAID_TEMPLATE => 'pending in en_US, but it has to be in en',
        ]]);
        $this->assertSame([], $this->whatsApp);
        // The key alone is enough to go live with.
        $this->putJson($this->url(), ['mode' => 'practice'])->assertOk();
        $this->settings->fresh()->update(['day_on' => false]);
        $this->putJson($this->url(), ['mode' => 'live'])->assertOk();
    }

    /** What WhatChimp's newer webhooks post, as its documentation has it. */
    private function event(string $type, string $id, string $text, array $over = []): array
    {
        return array_replace_recursive([
            'id' => 'evt_'.$id, 'type' => $type, 'test' => false, 'data_test' => false,
            'channel' => ['id' => 'ch_1', 'type' => 'whatsapp', 'name' => 'Packrs', 'phone' => '+9779800000001'],
            'contact' => ['id' => 'ct_1', 'name' => 'Somebody', 'phone' => '+9779841000001', 'channel_user_id' => 'NP.13491208655302741918'],
            'actor' => ['type' => $type === 'message.incoming' ? 'customer' : 'person', 'id' => 'x'],
            'data' => ['message' => ['id' => 'msg_'.$id, 'channel' => ['phone' => '+9779800000001'], 'type' => 'text', 'text' => $text]],
        ], $over);
    }

    public function test_the_newer_webhooks_are_read_from_one_address(): void
    {
        $url = '/api/vendor-messages/whatchimp/'.self::SECRET.'/in';
        $this->settings->update(['webhook_last_at' => null, 'facts' => ['whatsapp' => '']]);

        // A test event, a receipt and Instagram are no message.
        $this->postJson($url, $this->event('message.incoming', 'a', 'x', ['test' => true]))->assertOk();
        $this->postJson($url, ['id' => 'evt_t', 'type' => 'webhook.test', 'data' => []])->assertOk();
        $this->postJson($url, $this->event('message.delivered', 'b', 'x'))->assertOk();
        $this->postJson($url, $this->event('message.incoming', 'c', 'x', ['channel' => ['type' => 'instagram']]))->assertOk();
        $this->assertSame(0, VendorMessage::count());
        $this->assertNull($this->settings->fresh()->webhook_last_at);

        $this->postJson($url, $this->event('message.incoming', 'd', 'hisab'))->assertOk();
        $this->postJson($url, $this->event('message.incoming', 'd', 'hisab'))->assertOk();
        $message = VendorMessage::sole();
        $this->assertSame(['9841000001', 'hisab', 'msg_d', VendorMessage::WAITING], [$message->phone, $message->body, $message->provider_id, $message->status]);

        // Our own answer and a bot's leave it waiting. The team's settles it.
        foreach (['api_key', 'bot'] as $who) {
            $this->postJson($url, $this->event('message.outgoing', $who, 'auto', ['actor' => ['type' => $who]]))->assertOk();
        }
        $this->assertSame(VendorMessage::WAITING, $message->fresh()->status);
        $this->postJson($url, $this->event('message.outgoing', 'e', 'I will check'))->assertOk();
        $this->assertSame(VendorMessage::LEFT, $message->fresh()->status);
    }

    public function test_a_newer_message_without_a_number_is_noted_by_its_names_only(): void
    {
        $post = $this->event('message.incoming', 'f', 'private words');
        $post['contact']['phone'] = null;
        $this->postJson('/api/vendor-messages/whatchimp/'.self::SECRET.'/in', $post)->assertOk();
        $this->assertSame(0, VendorMessage::count());
        $this->assertStringContainsString('contact.phone', $this->settings->fresh()->webhook_unread);
        $this->assertStringNotContainsString('private', $this->settings->fresh()->webhook_unread);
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
        $this->assertCount(4, $this->putJson($this->url(), ['mode' => 'live'])->assertUnprocessable()->json('problems'));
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
        $this->postJson($this->url('try'), ['message' => 'hello', 'vendor_name' => 'Sample shoes'])->assertOk()->assertJson(['intent' => 'hello']);
        $this->assertCount(1, $this->sms);
        $this->assertSame([], $this->whatsApp);
    }

    // ── Follow-ups the marketing site asks for ──────────────────────────────

    private function followUp(array $over = []): array
    {
        config(['app.marketing_sync_secret' => 'shared-already', 'app.marketing_api_token' => '']);

        return $this->withToken('shared-already')->postJson('/api/marketing/follow-ups', $over + [
            'ref' => '11111111-1111-4111-8111-111111111111', 'vendor' => 'SAMPLE  shoes (Head Office)', 'template' => 'packrs_vendor_back', 'agreed_on' => '2026-12-20', 'agreed_how' => 'phone',
        ])->assertOk()->json();
    }

    public function test_a_follow_up_goes_once_to_the_vendors_own_number_and_no_sms_follows(): void
    {
        $this->settings->update(['day_on' => false, 'paid_on' => false]);
        $this->at('2026-12-23 12:00');
        $this->assertSame('sent', $this->followUp()['status']);
        $this->assertSame('sent', $this->followUp()['status']);
        $this->assertSame([['to' => '9779841000001', 'text' => '', 'template' => 'packrs_vendor_back', 'blanks' => ['Sample shoes']]], $this->whatsApp);
        $this->assertStringStartsWith('Namaste Sample shoes, this is Packrs Courier.', VendorMessage::sole()->body);
        $this->assertSame('Agreed by phone, 2026-12-20.', VendorNotice::sole()->note);

        $this->whatsAppStatus = 'failed';
        $this->travel(50)->minutes();
        $this->run1();
        $this->assertSame([], $this->sms);
        $ask = ['refs' => ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222']];
        $r = $this->withToken('shared-already')->postJson('/api/marketing/follow-ups/results', $ask)->assertOk()->json('results');
        $this->assertSame(['failed'], array_column($r, 'status'));
    }

    public function test_a_follow_up_holds_to_stop_practice_and_the_clock(): void
    {
        $this->settings->update(['day_on' => false, 'paid_on' => false]);
        $this->at('2026-12-23 20:00');
        $this->assertSame('later', $this->followUp()['status']);
        $this->assertSame(0, VendorNotice::count());

        $this->at('2026-12-24 12:00');
        $chat = VendorChat::create(['company_id' => $this->company->id, 'phone' => '9841000001', 'vendor_name' => 'Sample shoes', 'stopped_at' => now()]);
        $this->assertSame(['status' => 'failed', 'note' => 'They asked for no more messages.'], $this->followUp());
        $this->assertSame(['Sample shoes'], $this->withToken('shared-already')->getJson('/api/marketing/follow-ups')->json('stopped'));

        $chat->delete();
        $this->settings->update(['mode' => 'practice']);
        $this->assertSame('held', $this->followUp(['ref' => '33333333-3333-4333-8333-333333333333'])['status']);
        $this->assertSame([], $this->whatsApp);
    }

    public function test_a_follow_up_for_a_name_that_is_not_one_vendor_goes_to_nobody(): void
    {
        $this->at('2026-12-23 12:00');
        $this->vendor('Twin shop', '9841000005');
        $this->vendor('twin shop', '9841000006');
        $this->assertSame('skipped', $this->followUp(['vendor' => 'Twin shop'])['status']);
        $this->assertSame('skipped', $this->followUp(['vendor' => 'Nobody', 'ref' => '33333333-3333-4333-8333-333333333333'])['status']);
        // Two DMS accounts with one number are one shop.
        $this->vendor('Sample shoes', '9841000001');
        $this->assertSame('sent', $this->followUp(['ref' => '44444444-4444-4444-8444-444444444444'])['status']);
        $this->assertCount(1, $this->whatsApp);
    }

    public function test_follow_ups_need_the_secret_an_agreement_and_our_own_words(): void
    {
        $this->at('2026-12-23 12:00');
        $this->postJson('/api/marketing/follow-ups')->assertUnauthorized();
        $this->followUp();
        $ok = ['ref' => '55555555-5555-4555-8555-555555555555', 'vendor' => 'second shop', 'template' => 'packrs_vendor_back', 'agreed_on' => '2026-12-20', 'agreed_how' => 'phone'];
        foreach ([['agreed_on' => null], ['agreed_how' => 'guess'], ['template' => Notices::DAY_TEMPLATE], ['ref' => 'x']] as $wrong) {
            $this->withToken('shared-already')->postJson('/api/marketing/follow-ups', $wrong + $ok)->assertUnprocessable();
        }
        $this->withToken('wrong')->postJson('/api/marketing/follow-ups', $ok)->assertUnauthorized();
        $this->assertCount(1, $this->whatsApp);
    }

    public function test_marketing_hears_what_still_has_to_be_done_and_no_key_or_number(): void
    {
        $this->newKey();
        config(['app.marketing_sync_secret' => 'shared-already', 'app.marketing_api_token' => '']);
        $r = $this->withToken('shared-already')->getJson('/api/marketing/follow-ups')->assertOk();
        $this->assertSame(['live', ['WhatsApp has not approved all the follow-up messages yet.'], 'not made yet'], [$r->json('mode'), $r->json('problems'), $r->json('templates.packrs_vendor_back')]);
        $this->assertStringNotContainsString(self::NEW_KEY, $r->getContent());
        $this->assertStringNotContainsString('98410', $r->getContent());
        $this->settings->delete();
        $this->assertSame(['Messages to vendors are not set up in accounting yet.'], $this->getJson('/api/marketing/follow-ups')->json('problems'));
    }

    // ── Setting the scene ───────────────────────────────────────────────────

    private function busyDay(): void
    {
        $day = ['delivered' => '2026-12-23'];
        $this->dms('SHOES001', $this->sample, 'Receive', ['created' => '2026-12-23']);
        $this->dms('SHOES002', $this->sample, 'Delivered', $day + ['cod' => 1000]);
        $this->dms('SHOES003', $this->sample, 'Verified', $day + ['cod' => 2000]);
        $this->dms('SHOES004', $this->sample, 'Call Not Received');
        $this->dms('SHOES005', $this->sample, 'Cancelled', $day + ['cod' => 9000]);
        $this->dms('SHOES006', $this->sample, 'Delivered', ['cod' => 4000, 'delivered' => '2026-12-21']);
        $this->dms('SCND0001', $this->second, 'Delivered', $day + ['cod' => 700]);
        // A shop whose name begins the same way.
        $this->dms('OTHER001', $this->vendor('Sample shoes kids', null), 'Delivered', ['cod' => 50000, 'delivered' => '2026-12-21']);
        // The accounting app's own copy, which answers for one parcel at any hour.
        $this->rider('SHOES004', $this->sample, 'Call Not Received');
        $this->rider('SCND0001', $this->second, 'Delivered', ['cod_amount' => 700, 'delivery_date' => '2026-12-23']);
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

    /** The day is counted at 17:52 and the report goes out at 19:05. */
    private function evening(string $day, bool $works = true): void
    {
        $this->countDay($day, $works);
        $this->at("{$day} 19:05");
        $this->run1();
    }

    private function countDay(string $day, bool $works = true): void
    {
        // Somebody else's parcel, because a DMS with nothing open is a page that didn't work.
        $this->dms['FRESH001'] ??= ['vendor' => 'Nobody we know', 'status' => 'Receive', 'created' => '2026-12-20'];
        $this->at("{$day} 17:52");
        $this->artisan('vendors:messages', ['--count' => true])->assertExitCode($works ? 0 : 1)->run();
    }

    /** A busy day after a quiet one, counted, and now it is time for the report. */
    private function countedBusyDay(): void
    {
        $this->countDay('2026-12-22');
        $this->busyDay();
        $this->countDay('2026-12-23');
        $this->at('2026-12-23 19:05');
    }

    /** @param array{cod?: int, created?: string, delivered?: string, modified?: string, outside?: bool} $more */
    private function dms(string $number, DmsVendorAccount $vendor, string $status, array $more = []): void
    {
        $this->dms[$number] = $more + ['vendor' => $vendor->vendor_name, 'status' => $status, 'created' => '2026-12-20'];
    }

    private function ncm(string $id, string $number, string $status, string $bucket, int $cod = 0): NcmOrder
    {
        return NcmOrder::create([
            'company_id' => $this->company->id, 'ncm_order_id' => $id, 'vendor_order_ref' => $number,
            'ncm_status' => $status, 'payment_bucket' => $bucket, 'cod_amount' => $cod, 'order_date' => '2026-12-20',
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

    /** Sample writes, two minutes pass, and this is the answer. */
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
        if ($host === 'api.whatchimp.com') {
            $this->assertSame(['Bearer '.self::NEW_KEY], $r->header('Authorization'));
            $this->assertStringNotContainsString(self::NEW_KEY, $r->url().$r->body());
            if ($this->whatChimpError !== null) {
                return Http::response(['error' => 'api_key_revoked', 'message' => $this->whatChimpError, 'fix' => 'Create a new one.', 'retryable' => false], 401);
            }

            return match (true) {
                $path === '/v1/messages' => $this->takeNewWhatsApp($r),
                str_starts_with($path, '/v1/messages/msg_') => Http::response(['id' => basename($path), 'status' => $this->whatsAppStatus,
                    'error' => $this->whatsAppStatus === 'failed' ? ['code' => 'not_on_whatsapp', 'message' => 'No WhatsApp here'] : null]),
                $path === '/v1/templates' && ! isset($r['cursor']) => Http::response(['data' => [['name' => Notices::DAY_TEMPLATE, 'language' => 'en', 'status' => 'approved']], 'has_more' => true, 'next_cursor' => 'two']),
                $path === '/v1/templates' => Http::response(['data' => [
                    ['name' => Notices::DAY_TEMPLATE, 'language' => 'ne', 'status' => 'rejected'], ['name' => Notices::PAID_TEMPLATE, 'language' => 'en_US', 'status' => 'pending'],
                ], 'has_more' => false, 'next_cursor' => null]),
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

    private function takeNewWhatsApp(Request $r)
    {
        $this->assertNotEmpty($r->header('Idempotency-Key')[0] ?? '');
        $this->assertSame('+9779800000001', $r['from']);
        $this->assertStringStartsWith('+977', $r['to']);
        $this->whatsApp[] = ['to' => ltrim($r['to'], '+'), 'text' => $r['text'] ?? '', 'template' => $r['template']['name'] ?? null, 'blanks' => $r['template']['values'] ?? []];

        return Http::response(['id' => 'msg_'.(count($this->whatsApp) - 1), 'status' => 'accepted'], 201);
    }

    /** All Packages, with the filters the evening count uses. */
    private function openPage(Request $r)
    {
        if ($this->dmsBroken) {
            return Http::response('Busy', 503);
        }
        $codes = ['4' => 'Receive', '6' => 'Ready to Deliver', '8' => 'In Transit', '9' => 'Verified', '10' => 'Invoiced', '103' => 'Call Not Received', '104' => 'Postponed'];
        $field = ['created' => 'created', 'delivery_date_time' => 'delivered', 'modified' => 'modified'][$r['match_with']];
        $words = array_intersect_key($codes, array_flip((array) ($r['package_status'] ?? [])));
        $rows = array_filter($this->dms, fn ($p) => ($p[$field] ?? '') >= $r['from_date'] && ($p[$field] ?? '') <= $r['to_date'] && isset($p[$field])
            && (($r['package_type'] ?? '') !== '2' || ($p['outside'] ?? false))
            && (! isset($r['package_status']) || in_array(trim(explode('#', $p['status'])[0]), $words, true)));
        $body = implode('', array_map(fn ($number, $p) => "<tr><td>1</td><td>Chabahil</td><td>{$number}</td><td>{$p['vendor']}</td><td>Receiver</td><td>".self::RECEIVER
            ."</td><td>{$p['created']}</td><td>".($p['cod'] ?? 0)."</td><td>x</td><td>{$p['status']}</td></tr>", array_keys($rows), $rows));

        return Http::response('<html><body><table><thead><tr><th>S.no.</th><th>Branch</th><th>Package ID</th><th>Vendor Name</th><th>Customer</th><th>Mobile</th><th>Created Date</th><th>Package Amount</th><th>Package Type</th><th>Status</th></tr></thead><tbody>'.$body.'</tbody></table></body></html>');
    }

    /** @param list<array{string, string, string}> $rows role, vendor, mobile */
    private function usersPage(array $rows): string
    {
        $body = implode('', array_map(fn ($r) => "<tr><td>1</td><td>Chabahil</td><td>Somebody</td><td>{$r[0]}</td><td>{$r[1]}</td><td>{$r[2]}</td><td>a@b.test</td><td>2026-01-01</td><td>Active</td><td></td></tr>", $rows));

        return "<html><body><table><thead><tr><th>S.no.</th><th>Branch</th><th>Name</th><th>User Role</th><th>Vendor Name</th><th>Mobile Number</th><th>Email</th><th>Submitted Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>{$body}</tbody></table></body></html>";
    }
}

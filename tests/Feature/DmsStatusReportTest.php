<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\DmsStatusReport;
use App\Models\DmsStatusReportRun;
use App\Models\DmsSyncConfig;
use App\Models\User;
use App\Services\Dms\StatusReport\StatusReportReader;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The 10 AM and 6 PM DMS report, from the clock to the Slack channel.
 *
 * The DMS and Slack here are fakes that answer the way the real ones do. What
 * matters most is what must not happen: a slot missed without a trace, the
 * same report twice, and a change nobody was told about being forgotten.
 */
class DmsStatusReportTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNEL = 'C0TESTCHAN';

    private Company $company;

    private User $admin;

    private DmsStatusReport $report;

    /** package id => [internal id, status, who, when, remark, created] */
    private array $parcels = [];

    /** What is in the Slack channel, oldest first. */
    private array $channel = [];

    /** @var string[] */
    private array $files = [];

    private bool $dmsDown = false;

    private int $dmsRequests = 0;

    /** Slack answers this error once this many messages have been taken. */
    private ?int $slackBreaksAfter = null;

    private string $scopes = 'chat:write,files:write,channels:history';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Sleep::fake();

        $this->admin = $this->user('admin@example.test', 'super_admin');
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'timezone' => 'Asia/Kathmandu',
            'created_by_id' => $this->admin->id,
        ]);
        DmsSyncConfig::create([
            'company_id' => $this->company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1',
        ]);
        $this->report = DmsStatusReport::create([
            'company_id' => $this->company->id,
            'enabled' => true, 'enabled_at' => '2026-12-01 00:00:00',
            'slack_bot_token' => 'xoxb-test-token', 'slack_channel_id' => self::CHANNEL,
            'wait_for_mac' => true,
        ]);

        $this->parcels = [
            'WAREHSE1' => [1, 'Receive', 'Counter', '2026-12-20 12:00', '', '2026/12/20'],
            'NEWTODAY' => [2, 'Receive', 'Counter', '2026-12-22 09:00', '', '2026/12/22'],
            'OUTLONG1' => [3, 'In Transit', 'Rider One', '2026-12-21 20:00', '', '2026/12/20'],
            'OUTSHORT' => [4, 'In Transit', 'Rider One', '2026-12-22 09:30', '', '2026/12/21'],
            'POSTPON1' => [5, 'Postponed', 'Rider Two', '2026-12-18 17:00', 'dec 25 <receive>', '2026/12/17'],
            'NOANSWER' => [6, 'Call Not Received', 'Rider One', '2026-12-21 16:00', 'switched off', '2026/12/20'],
        ];

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->answer($request));
    }

    // ── The clock ───────────────────────────────────────────────────────────

    public function test_it_waits_for_the_mac_and_then_posts_the_whole_report(): void
    {
        $this->at('2026-12-22 10:11');
        $this->assertSame([], $this->posted());
        $this->assertSame(0, $this->dmsRequests);

        $this->at('2026-12-22 10:12');

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::POSTED, $run->status, (string) $run->note);
        $this->assertNull($run->note);
        $this->assertNull($run->outbox);
        $this->assertSame(['not_warehoused' => 1, 'out_for_delivery' => 1, 'changed' => 0, 'open' => 2], $run->counts);

        $text = $this->posted();
        $this->assertStringContainsString(':package: DMS daily package check', $text[0]);
        $this->assertStringContainsString('2026-12-22 10:12 (Asia/Kathmandu) · 6 packages scanned', $text[0]);
        $this->assertStringContainsString('WAREHSE1', $text[1]);
        $this->assertStringNotContainsString('NEWTODAY', $text[1]);
        $this->assertStringContainsString(':bust_in_silhouette: *Rider One* – 1', $text[2]);
        $this->assertStringContainsString('|OUTLONG1>*  `In Transit`  14h', $text[2]);
        $this->assertStringNotContainsString('OUTSHORT', $text[2]);
        $this->assertStringContainsString('_None_', $text[3]);
        $this->assertStringContainsString(':warning: *<https://dms.example.test/dmsadmin/package/view/5|POSTPON1>*  `Postponed` for 3d', $text[4]);
        $this->assertStringContainsString('dec 25 &lt;receive&gt;', $text[4]);
        $this->assertStringContainsString(':hourglass_flowing_sand: *<https://dms.example.test/dmsadmin/package/view/6|NOANSWER>*', $text[4]);

        $this->assertCount(1, $this->files);
        $this->assertStringStartsWith('%PDF-1.4', $this->files[0]);

        // Once is enough.
        $this->at('2026-12-22 10:13');
        $this->at('2026-12-22 12:00');
        $this->assertCount(5, $this->posted());
        $this->assertSame(1, DmsStatusReportRun::count());
    }

    public function test_it_starts_on_the_hour_once_the_mac_is_out_of_the_picture(): void
    {
        $this->report->update(['wait_for_mac' => false]);

        $this->at('2026-12-22 09:59');
        $this->assertSame([], $this->posted());
        $this->at('2026-12-22 10:00');
        $this->assertCount(5, $this->posted());
    }

    public function test_switching_it_on_at_eleven_does_not_send_the_ten_oclock_report(): void
    {
        $this->report->update(['enabled_at' => CarbonImmutable::parse('2026-12-22 11:00', 'Asia/Kathmandu')->utc()]);

        $this->at('2026-12-22 11:01');
        $this->assertSame([], $this->posted());
        $this->at('2026-12-22 18:12');
        $this->assertCount(5, $this->posted());
    }

    public function test_switched_off_it_does_nothing(): void
    {
        $this->report->update(['enabled' => false]);
        $this->at('2026-12-22 10:30');

        $this->assertSame(0, DmsStatusReportRun::count());
        $this->assertSame(0, $this->dmsRequests);
    }

    // ── What changed since last time ────────────────────────────────────────

    public function test_the_next_report_says_what_changed(): void
    {
        $this->at('2026-12-22 10:12');
        $this->channel = [];

        $this->parcels['POSTPON1'][1] = 'Invoiced # 27498';
        $this->parcels['POSTPON1'][2] = 'Office';
        $this->parcels['NOANSWER'][1] = 'Postponed';
        $this->parcels['NOANSWER'][3] = '2026-12-22 15:00';
        $this->at('2026-12-22 18:12');

        $text = $this->posted();
        $this->assertStringContainsString(':white_check_mark: *<https://dms.example.test/dmsadmin/package/view/5|POSTPON1>*  `Postponed` → `Invoiced # 27498`  by Office', $text[3]);
        // Went from one follow-up status to another: still open, clock restarted.
        $this->assertStringContainsString('|NOANSWER>*  `Postponed` for 3h', $text[4]);
        $this->assertStringNotContainsString('POSTPON1', $text[4]);

        // And said once.
        $this->channel = [];
        $this->at('2026-12-23 10:12');
        $this->assertStringContainsString('(0)', $this->posted()[3]);
    }

    public function test_a_parcel_the_dms_no_longer_has_is_kept_and_marked(): void
    {
        $this->at('2026-12-22 10:12');
        $this->channel = [];
        unset($this->parcels['POSTPON1']);
        $this->at('2026-12-22 18:12');

        $this->assertStringContainsString('POSTPON1>*  `Postponed` for 4d  _(not in DMS list any more)_', $this->posted()[4]);
    }

    // ── The Mac mini ────────────────────────────────────────────────────────

    public function test_it_stays_quiet_when_the_mac_has_posted_and_remembers_what_it_left_open(): void
    {
        $this->macPosted('2026-12-22 10:03', [
            ['POSTPON1', 'Postponed', '3d', 'Rider Two'],
            ['OLDONE99', 'Cancelled', '68d', 'Rider Three'],
        ]);
        $this->at('2026-12-22 10:12');

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::SKIPPED, $run->status);
        $this->assertSame(0, $this->dmsRequests);
        $this->assertSame(['OLDONE99', 'POSTPON1'], $this->report->followups()->orderBy('tracking')->pluck('tracking')->all());

        // The Mac dies. The next report compares with the one people saw.
        $this->parcels['POSTPON1'][1] = 'Delivered';
        $this->parcels['OLDONE99'] = [9, 'Cancelled', 'Rider Three', '2026-10-15 12:00', '', '2026/10/14'];
        $before = count($this->channel);
        $this->at('2026-12-22 18:12');

        $text = array_slice($this->posted(), $before);
        $this->assertStringContainsString('POSTPON1>*  `Postponed` → `Delivered`', $text[3]);
        $this->assertStringContainsString('OLDONE99>*  `Cancelled` for 68d', $text[4]);
    }

    public function test_a_failure_notice_from_the_mac_is_not_a_report(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:05', 'Asia/Kathmandu'));
        $this->channel[] = ['ts' => (string) now()->timestamp, 'text' => 'DMS daily package check failed', 'blocks' => [
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => ':rotating_light: *DMS daily package check failed*']],
        ]];
        $this->at('2026-12-22 10:12');

        $this->assertSame(DmsStatusReportRun::POSTED, DmsStatusReportRun::sole()->status);
    }

    public function test_a_report_the_mac_broke_off_is_posted_again_whole(): void
    {
        $this->macPosted('2026-12-22 10:03', []);
        array_pop($this->channel);
        $this->at('2026-12-22 10:12');

        $this->assertSame(DmsStatusReportRun::POSTED, DmsStatusReportRun::sole()->status);
        $this->assertCount(6, $this->channel);
    }

    // ── When something is down ──────────────────────────────────────────────

    public function test_a_dms_that_is_down_is_tried_again(): void
    {
        $this->dmsDown = true;
        $this->at('2026-12-22 10:12');

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::RETRYING, $run->status);
        $this->assertStringContainsString('HTTP 503', $run->note);

        $this->dmsDown = false;
        $this->at('2026-12-22 10:14');
        $this->assertSame([], $this->posted());
        $this->at('2026-12-22 10:15');

        $this->assertSame(DmsStatusReportRun::POSTED, $run->fresh()->status);
        $this->assertCount(5, $this->posted());
    }

    public function test_a_dms_that_stays_down_ends_as_a_failure_people_can_see(): void
    {
        $this->dmsDown = true;
        foreach (['10:12', '10:15', '10:20', '10:30', '10:50', '11:30'] as $time) {
            $this->at("2026-12-22 {$time}");
        }

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::FAILED, $run->status);
        $this->assertSame(5, $run->attempts);
        $this->assertCount(1, $this->channel);
        $this->assertStringContainsString('The 10:00 DMS report could not be made', $this->channel[0]['text']);
        // The login it failed with is for the app, not the channel.
        $this->assertStringNotContainsString('master', $this->channel[0]['text']);
    }

    public function test_slack_breaking_off_half_way_does_not_post_the_first_half_twice(): void
    {
        $this->slackBreaksAfter = 2;
        $this->at('2026-12-22 10:12');

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::RETRYING, $run->status);
        $this->assertSame(2, $run->sent);
        $this->assertSame(0, $this->report->followups()->count(), 'Nothing is remembered until the report is out.');
        $asked = $this->dmsRequests;

        $this->slackBreaksAfter = null;
        $this->at('2026-12-22 10:15');

        $this->assertSame(DmsStatusReportRun::POSTED, $run->fresh()->status);
        $this->assertCount(5, $this->posted());
        $this->assertSame($asked, $this->dmsRequests, 'What was read is used again.');
        $this->assertSame(2, $this->report->followups()->count());
    }

    public function test_a_pdf_slack_will_not_take_does_not_hold_up_the_report(): void
    {
        $this->scopes = 'chat:write,channels:history';
        $this->at('2026-12-22 10:12');

        $run = DmsStatusReportRun::sole();
        $this->assertSame(DmsStatusReportRun::POSTED, $run->status);
        $this->assertStringContainsString('without the PDF', $run->note);
        $this->assertCount(5, $this->posted());
    }

    public function test_a_channel_it_may_not_read_still_gets_its_report(): void
    {
        $this->scopes = 'chat:write,files:write';
        $this->at('2026-12-22 10:12');

        $this->assertSame(DmsStatusReportRun::POSTED, DmsStatusReportRun::sole()->status);
        $this->assertCount(5, $this->posted());
    }

    // ── Settings ────────────────────────────────────────────────────────────

    public function test_only_a_company_admin_gets_near_it_and_nobody_sees_the_token(): void
    {
        $url = "/api/companies/{$this->company->id}/integrations/dms-status-report";

        $accountant = $this->user('accountant@example.test', 'accountant');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $accountant->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant);
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, ['enabled' => false])->assertForbidden();
        $this->postJson("{$url}/send")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $res = $this->getJson($url)->assertOk()->assertJsonPath('has_token', true);
        $this->assertStringNotContainsString('xoxb', $res->getContent());
        $this->assertStringNotContainsString('xoxb', (string) $this->report->getRawOriginal('slack_bot_token'));
    }

    public function test_it_will_not_switch_on_without_what_it_needs_but_keeps_the_token(): void
    {
        $this->report->update(['enabled' => false, 'enabled_at' => null, 'slack_bot_token' => null]);
        $this->scopes = 'chat:write,files:write';
        $url = "/api/companies/{$this->company->id}/integrations/dms-status-report";
        Sanctum::actingAs($this->admin);

        $this->putJson($url, ['enabled' => true, 'slack_bot_token' => 'xoxb-new'])
            ->assertStatus(422)->assertJsonCount(1, 'problems');
        $this->assertFalse($this->report->fresh()->enabled);
        $this->assertSame('xoxb-new', $this->report->fresh()->slack_bot_token);

        $this->scopes .= ',channels:history';
        $this->postJson("{$url}/check")->assertOk()->assertJsonPath('ok', true);
        $this->putJson($url, ['enabled' => true])->assertOk()->assertJsonPath('enabled', true);
        $this->assertNotNull($this->report->fresh()->enabled_at);
        $this->assertSame([], $this->channel, 'Checking posts nothing.');
    }

    public function test_a_report_can_be_sent_by_hand(): void
    {
        $this->report->update(['enabled' => false]);
        $this->macPosted('2026-12-22 14:00', []);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 14:05', 'Asia/Kathmandu'));
        $url = "/api/companies/{$this->company->id}/integrations/dms-status-report/send";
        Sanctum::actingAs($this->admin);

        $this->postJson($url)->assertStatus(202);
        $this->postJson($url)->assertStatus(409);

        $before = count($this->channel);
        $this->at('2026-12-22 14:06');
        $this->assertCount($before + 5, $this->channel);
    }

    // ── The fakes ───────────────────────────────────────────────────────────

    public function test_the_panel_lists_its_riders_and_what_one_of_them_took(): void
    {
        $asked = [];
        Http::swap(new Factory);
        Http::fake(function (Request $r) use (&$asked) {
            if (str_contains($r->url(), '/dmsadmin/package')) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $asked[] = $q;

                return Http::response('<select name="pickup_rider_id"><option value="">Select</option><option value="7">asha </option></select>'
                    .'<table class="packages-list"><tr><th>Package ID</th><th>Status</th><th>Customer Address</th><th>Created Date</th></tr>'
                    .'<tr data-href="https://dms.example.test/dmsadmin/package/view/1"><td>AB1</td><td>Verified</td><td>Balkot</td><td>2026-11-02 11:00 AM</td></tr></table>');
            }

            return $this->dms($r);
        });
        $config = DmsSyncConfig::sole();
        $reader = app(StatusReportReader::class);

        $this->assertSame(['7' => 'asha'], array_map('trim', $reader->riders($config, now()->toImmutable())));
        $took = $reader->takenBy($config, '7', new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-15'));
        $this->assertSame(['AB1'], array_map(fn ($p) => $p->tracking, $took));
        $last = end($asked);
        $this->assertSame(['7', '1', 'created', '2026-11-01', '2026-11-15'],
            [$last['pickup_rider_id'], $last['package_type'], $last['match_with'], $last['from_date'], $last['to_date']]);
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, 'Asia/Kathmandu'));
        $this->artisan('dms:status-report')->assertSuccessful();
    }

    /** @return string[] every message in the channel, all its text run together */
    private function posted(): array
    {
        return array_map(function (array $m) {
            $text = '';
            foreach ($m['blocks'] ?? [] as $b) {
                $text .= ($b['text']['text'] ?? '')."\n"
                    .implode("\n", array_column($b['elements'] ?? [], 'text'))
                    .implode("\n", array_column($b['fields'] ?? [], 'text'));
            }

            return $text;
        }, $this->channel);
    }

    private function macPosted(string $local, array $open): void
    {
        $ts = CarbonImmutable::parse($local, 'Asia/Kathmandu')->timestamp;
        $lines = array_map(
            fn ($o) => [":bust_in_silhouette: {$o[3]} – 1", ":warning: *<https://dms.example.test/dmsadmin/package/view/77|{$o[0]}>*  `{$o[1]}` for {$o[2]}  Shop"],
            $open,
        );
        $header = fn (string $t) => ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $t]];

        $this->channel[] = ['ts' => $ts.'.000100', 'text' => '', 'blocks' => [
            $header(':package: DMS daily package check'),
            ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => 'x · 443 packages scanned · full lists follow']]],
        ]];
        $this->channel[] = ['ts' => ($ts + 5).'.000100', 'text' => '', 'blocks' => [
            $header('3b. Call Not Received / Postponed / Cancelled – unchanged, by user ('.count($open).')'),
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", array_merge(...$lines ?: [[]]))]],
        ]];
    }

    private function answer(Request $request)
    {
        $host = parse_url($request->url(), PHP_URL_HOST);

        return $host === 'dms.example.test' ? $this->dms($request) : $this->slack($request, $host);
    }

    private function dms(Request $request)
    {
        $this->dmsRequests++;
        $path = parse_url($request->url(), PHP_URL_PATH);

        if ($this->dmsDown) {
            return Http::response('Busy', 503);
        }
        if ($path === '/dmsadmin/login') {
            return Http::response('<form action="https://dms.example.test/dmsadmin/account/userLogin" method="post">'
                .'<input name="csrf_test_name" value="t"><input name="username"><input name="password"></form>');
        }
        if ($path === '/dmsadmin/account/userLogin') {
            return Http::response('<h1>Dashboard</h1>');
        }
        if (preg_match('#/package/view/(\d+)$#', $path, $m)) {
            foreach ($this->parcels as [$id, $status, $who, $when, $remark]) {
                if ($id === (int) $m[1]) {
                    $row = fn (...$c) => '<tr><td>'.implode('</td><td>', array_map('e', $c)).'</td></tr>';

                    return Http::response('<table><tr><th>User Name</th><th>Package Status</th><th>Remarks</th><th>Date &amp; Time</th></tr>'
                        .$row($who, preg_replace('/ #.*/', '', $status), $remark, date('F j, Y h:i A', strtotime($when)))
                        .$row('Somebody Else', 'Pick Up', '', 'December 1, 2026 01:00 PM').'</table>');
                }
            }

            return Http::response('', 404);
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        $codes = [1 => 'Ready to Pick', 2 => 'Pick Up', 3 => 'Picked', 4 => 'Receive', 6 => 'Ready to Deliver',
            8 => 'In Transit', 102 => 'Cancelled', 103 => 'Call Not Received', 104 => 'Postponed'];
        $wanted = array_map(fn ($c) => $codes[$c], $q['package_status'] ?? []);

        $rows = '';
        foreach ($this->parcels as $tracking => [$id, $status, , , , $created]) {
            $match = isset($q['package_id'])
                ? $q['package_id'] === (string) $tracking
                : in_array($status, $wanted, true) && $created >= str_replace('-', '/', $q['from_date']) && (int) $q['page'] === 1;
            if ($match) {
                $rows .= "<tr data-href=\"https://dms.example.test/dmsadmin/package/view/{$id}\"><td></td><td>HO</td><td>{$tracking}</td>"
                    .'<td>Shop</td><td>Customer</td><td>9800000000</td><td>Baneshwor</td><td>1500</td><td>Inside Valley</td>'
                    ."<td>{$created}</td><td>{$status}</td><td></td></tr>";
            }
        }

        return Http::response('<table class="table packages-list table-sticky-actions"><thead><tr><th></th><th>Branch</th><th>Package ID</th>'
            .'<th>Vendor Name</th><th>Customer Name</th><th>Customer Mobile</th><th>Customer Address</th><th>Package Amount</th>'
            .'<th>Package Type</th><th>Created Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>'
            .($rows ?: '<tr><td colspan="12">No Package Found</td></tr>').'<tr><th>Total</th><th>0</th></tr></tbody></table>');
    }

    private function slack(Request $request, string $host)
    {
        if ($host === 'files.slack.com') {
            $this->files[] = $request->body();

            return Http::response('OK');
        }

        $this->assertSame('Bearer '.$this->report->fresh()->slack_bot_token, $request->header('Authorization')[0]);
        $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $needs = ['chat.postMessage' => 'chat:write', 'conversations.history' => 'channels:history',
            'files.getUploadURLExternal' => 'files:write', 'files.completeUploadExternal' => 'files:write'][$method] ?? null;
        if ($needs && ! str_contains($this->scopes, $needs)) {
            return Http::response(['ok' => false, 'error' => 'missing_scope']);
        }

        switch ($method) {
            case 'auth.test':
                return Http::response(['ok' => true, 'team' => 'Packrs', 'user' => 'bot'], 200, ['x-oauth-scopes' => $this->scopes]);
            case 'conversations.history':
                return Http::response(['ok' => true, 'messages' => array_reverse(array_values(array_filter(
                    $this->channel, fn ($m) => (float) $m['ts'] >= (float) $request['oldest'],
                )))]);
            case 'files.getUploadURLExternal':
                return Http::response(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/abc', 'file_id' => 'F1']);
            case 'files.completeUploadExternal':
                return Http::response(['ok' => true]);
            case 'chat.postMessage':
                if ($this->slackBreaksAfter !== null && count($this->channel) >= $this->slackBreaksAfter) {
                    return Http::response(['ok' => false, 'error' => 'internal_error']);
                }
                $this->assertSame(self::CHANNEL, $request['channel']);
                $this->channel[] = ['ts' => now()->timestamp.'.'.sprintf('%06d', count($this->channel))] + $request->data();

                return Http::response(['ok' => true]);
        }

        return Http::response(['ok' => false, 'error' => 'unknown_method']);
    }

    private function user(string $email, string $role): User
    {
        return User::create([
            'name' => 'U', 'email' => $email, 'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }
}

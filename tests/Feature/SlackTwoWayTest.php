<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifySlackSignature;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\ExpenseVoucher;
use App\Models\PaymentMethod;
use App\Models\SlackAction;
use App\Models\SlackIdentity;
use App\Models\SlackLinkCode;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Slack\SlackBridge;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Slack, both ways, and never a way past the permission model.
 *
 * Slack is another screen. Whoever presses a button there is the app user
 * their Slack account was linked to — by a code they made while logged in —
 * and every read and write re-asks that person's own module switch, grant and
 * voucher rules. These tests are mostly about what Slack must NOT let through.
 */
class SlackTwoWayTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-signing-secret';

    private const TEAM = 'T0PACKRS';

    private const RESPONSE_URL = 'https://hooks.slack.com/commands/T0PACKRS/1/abc';

    private Company $company;

    private User $admin;

    private User $verifier;

    private User $clerk;

    private Category $fuel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        config(['services.slack.signing_secret' => self::SECRET]);
        Http::fake(['hooks.slack.com/*' => Http::response('ok', 200)]);

        $this->admin = User::create([
            'name' => 'Amit', 'email' => 'slack-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
            'slack_commands_enabled' => true,
            'slack_actions_enabled' => true,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'staff', 'expense_vouchers'], $this->admin,
        );
        $this->admin->assignRole('Owner');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);

        $this->verifier = $this->member('Verifier', 'accountant', ['view', 'verify']);
        $this->clerk = $this->member('Clerk', 'accountant', ['view', 'add']);

        foreach (['expense_vouchers', 'reports'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => 'cash', 'label' => 'Cash',
            'opening_balance' => 50_000, 'is_active' => true,
        ]);
        $this->fuel = Category::create([
            'company_id' => $this->company->id, 'name' => 'Fuel & Petrol', 'type' => 'expense',
        ]);
    }

    private function member(string $name, string $role, array $voucherActions): User
    {
        $user = User::create([
            'name' => $name, 'email' => strtolower($name).'@slack.example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role]);
        foreach ($voucherActions as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $user->id,
                'module_key' => 'expense_vouchers', 'action' => $action,
            ]);
        }

        return $user;
    }

    /** Link a Slack user to an app user, the way a person would: via a code. */
    private function link(User $user, string $slackUser): void
    {
        $code = SlackLinkCode::issue($this->company->id, $user->id)['code'];
        $this->slash($slackUser, "link {$code}")->assertOk();
    }

    /** A signed slash command. */
    private function slash(string $slackUser, string $text, ?int $timestamp = null, ?string $secret = null)
    {
        $fields = [
            'team_id' => self::TEAM, 'user_id' => $slackUser, 'user_name' => strtolower($slackUser),
            'command' => '/packrs', 'text' => $text, 'response_url' => self::RESPONSE_URL,
        ];

        return $this->signed('/api/slack/commands', $fields, $timestamp, $secret);
    }

    /** A signed button press. */
    private function press(string $slackUser, string $actionId, string $voucherId)
    {
        $payload = json_encode([
            'type' => 'block_actions',
            'team' => ['id' => self::TEAM],
            'user' => ['id' => $slackUser, 'username' => strtolower($slackUser)],
            'response_url' => self::RESPONSE_URL,
            'actions' => [['action_id' => $actionId, 'value' => $voucherId]],
        ]);

        return $this->signed('/api/slack/interactions', ['payload' => $payload]);
    }

    private function signed(string $uri, array $fields, ?int $timestamp = null, ?string $secret = null)
    {
        $body = http_build_query($fields);
        $ts = $timestamp ?? time();

        return $this->call('POST', $uri, $fields, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $ts,
            'HTTP_X_SLACK_SIGNATURE' => VerifySlackSignature::sign($body, $secret ?? self::SECRET, $ts),
        ], $body);
    }

    private function voucher(array $overrides = []): ExpenseVoucher
    {
        return ExpenseVoucher::create(array_merge([
            'company_id' => $this->company->id,
            'date' => now()->toDateString(),
            'particulars' => [['label' => 'Fuel', 'amount' => 500]],
            'amount' => 500,
            'category_id' => $this->fuel->id,
            'payment_method' => 'cash',
            'status' => 'pending',
            'voucher_no' => 'EV-0001',
            'created_by_id' => $this->clerk->id,
        ], $overrides));
    }

    /** The last thing posted back to Slack's response_url. */
    private function lastSlackPost(): array
    {
        $posts = Http::recorded()->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => str_starts_with($r->url(), 'https://hooks.slack.com/'))
            ->values();
        $this->assertNotEmpty($posts, 'Nothing was posted back to Slack.');

        return $posts->last()->data();
    }

    // ── Only Slack ──────────────────────────────────────────────────────────

    public function test_an_unsigned_request_is_refused(): void
    {
        $this->post('/api/slack/commands', ['team_id' => self::TEAM, 'user_id' => 'U1', 'text' => 'help'])
            ->assertStatus(401);
    }

    public function test_a_request_signed_with_another_secret_is_refused(): void
    {
        $this->slash('U1', 'help', null, 'not-the-secret')->assertStatus(401);
    }

    public function test_an_old_signed_request_cannot_be_replayed(): void
    {
        $this->slash('U1', 'help', time() - 600)->assertStatus(401);
    }

    public function test_nothing_is_accepted_until_a_secret_is_configured(): void
    {
        config(['services.slack.signing_secret' => null]);
        $this->slash('U1', 'help')->assertStatus(503);
    }

    public function test_a_secret_saved_in_settings_is_accepted_without_the_server_one(): void
    {
        config(['services.slack.signing_secret' => null]);
        $secret = str_repeat('ab12', 8);

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/companies/{$this->company->id}/integrations/slack/signing-secret", ['signing_secret' => $secret])
            ->assertOk()->assertJsonPath('has_signing_secret', true);

        $this->slash('U1', 'help', null, $secret)->assertOk();
        $this->slash('U1', 'help', null, self::SECRET)->assertStatus(401);
        $this->assertNotSame($secret, $this->company->fresh()->getRawOriginal('slack_signing_secret'));
        $this->assertArrayNotHasKey('slack_signing_secret', $this->company->fresh()->toArray());
    }

    public function test_only_an_admin_can_save_the_secret_and_it_must_look_like_one(): void
    {
        Sanctum::actingAs($this->clerk);
        $this->putJson("/api/companies/{$this->company->id}/integrations/slack/signing-secret", ['signing_secret' => str_repeat('ab12', 8)])
            ->assertStatus(403);

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/companies/{$this->company->id}/integrations/slack/signing-secret", ['signing_secret' => 'xoxb-not-a-secret'])
            ->assertStatus(422);
        $this->assertNull($this->company->fresh()->getRawOriginal('slack_signing_secret'));
    }

    // ── Linking ─────────────────────────────────────────────────────────────

    public function test_an_unlinked_slack_user_is_told_how_to_link_and_gets_nothing(): void
    {
        $this->slash('U_STRANGER', 'pl today')
            ->assertOk()
            ->assertJsonPath('response_type', 'ephemeral');
        $this->assertStringContainsString('not linked', $this->slash('U_STRANGER', 'pl today')->json('text'));
        $this->assertSame('refused', SlackAction::latest('created_at')->first()->outcome);
    }

    public function test_a_code_from_the_app_links_the_slack_user_to_that_person(): void
    {
        Sanctum::actingAs($this->clerk);
        $code = $this->postJson("/api/companies/{$this->company->id}/integrations/slack/link-code")
            ->assertCreated()
            ->json('code');

        $this->slash('U_CLERK', "link {$code}")->assertOk();

        $identity = SlackIdentity::where('slack_user_id', 'U_CLERK')->first();
        $this->assertSame($this->clerk->id, $identity->user_id);
        $this->assertStringContainsString('Clerk', $this->slash('U_CLERK', 'whoami')->json('text'));
    }

    public function test_a_code_works_once(): void
    {
        $code = SlackLinkCode::issue($this->company->id, $this->clerk->id)['code'];
        $this->slash('U_CLERK', "link {$code}");
        $text = $this->slash('U_OTHER', "link {$code}")->json('text');

        $this->assertStringContainsString('wrong or has expired', $text);
        $this->assertNull(SlackIdentity::where('slack_user_id', 'U_OTHER')->first());
    }

    public function test_an_expired_code_links_nobody(): void
    {
        $code = SlackLinkCode::issue($this->company->id, $this->clerk->id)['code'];
        $this->travel(SlackLinkCode::TTL_MINUTES + 1)->minutes();

        $this->slash('U_CLERK', "link {$code}");
        $this->assertNull(SlackIdentity::where('slack_user_id', 'U_CLERK')->first());
    }

    public function test_unlink_ends_it(): void
    {
        $this->link($this->clerk, 'U_CLERK');
        $this->slash('U_CLERK', 'unlink');
        $this->assertStringContainsString('not linked', $this->slash('U_CLERK', 'whoami')->json('text'));
    }

    // ── Switches ────────────────────────────────────────────────────────────

    public function test_commands_switched_off_answer_nothing(): void
    {
        $this->link($this->admin, 'U_AMIT');
        $this->company->forceFill(['slack_commands_enabled' => false])->save();

        $this->assertStringContainsString('switched off', $this->slash('U_AMIT', 'pl today')->json('text'));
        Http::assertNothingSent();
    }

    public function test_voucher_actions_switched_off_raise_nothing(): void
    {
        $this->link($this->clerk, 'U_CLERK');
        $this->company->forceFill(['slack_actions_enabled' => false])->save();

        $this->assertStringContainsString('switched off', $this->slash('U_CLERK', 'voucher 450 Petrol')->json('text'));
        $this->assertSame(0, ExpenseVoucher::count());
    }

    public function test_only_a_company_admin_can_flip_the_switches(): void
    {
        Sanctum::actingAs($this->clerk);
        $this->putJson("/api/companies/{$this->company->id}", ['slack_actions_enabled' => false])
            ->assertStatus(403);
        $this->assertTrue($this->company->fresh()->slack_actions_enabled);
    }

    // ── Reads: the MCP tools ────────────────────────────────────────────────

    public function test_a_read_runs_the_connector_tool_and_posts_the_report_back(): void
    {
        $this->link($this->admin, 'U_AMIT');

        $ack = $this->slash('U_AMIT', 'pl 2026-12-01 2026-12-21')->assertOk();
        $this->assertStringContainsString('Running `profit_and_loss`', $ack->json('text'));

        $post = $this->lastSlackPost();
        $this->assertSame('ephemeral', $post['response_type']);
        $this->assertStringContainsString('Profit & Loss', $post['text']);
        $this->assertSame('ok', SlackAction::where('name', 'profit_and_loss')->first()->outcome);
    }

    public function test_share_posts_to_the_channel(): void
    {
        $this->link($this->admin, 'U_AMIT');
        $this->slash('U_AMIT', 'vouchers month share');

        $this->assertSame('in_channel', $this->lastSlackPost()['response_type']);
    }

    public function test_a_read_the_person_cannot_open_in_the_app_is_refused(): void
    {
        $this->link($this->clerk, 'U_CLERK');

        $text = $this->slash('U_CLERK', 'pl today')->json('text');

        $this->assertStringContainsString("don't have access", $text);
        Http::assertNothingSent();
    }

    public function test_a_bad_date_is_explained_not_guessed(): void
    {
        $this->link($this->admin, 'U_AMIT');
        $this->assertStringContainsString('not a real date', $this->slash('U_AMIT', 'pl 2026-02-30')->json('text'));
        $this->assertStringContainsString("don't know the period", $this->slash('U_AMIT', 'pl lastyear')->json('text'));
    }

    // ── Writes: vouchers ────────────────────────────────────────────────────

    public function test_raising_a_voucher_makes_a_pending_request_and_logs_it_as_slack(): void
    {
        $this->link($this->clerk, 'U_CLERK');

        $text = $this->slash('U_CLERK', 'voucher 1,250 Petrol for bike on 2026-12-20')->json('text');
        $this->assertStringContainsString('pending', $text);

        $v = ExpenseVoucher::first();
        $this->assertSame('pending', $v->status);
        $this->assertEquals(1250, (float) $v->amount);
        $this->assertSame('2026-12-20', $v->date->toDateString());
        $this->assertSame($this->clerk->id, $v->created_by_id);
        $this->assertSame(0, Transaction::count());

        $log = EntryLog::where('entry_id', $v->id)->where('action', 'created')->first();
        $this->assertNotNull($log);
        $this->assertSame('slack', $log->via);
        $this->assertSame($this->clerk->id, $log->performed_by);
    }

    public function test_raising_needs_the_add_grant(): void
    {
        $this->link($this->verifier, 'U_VER');

        $this->assertStringContainsString('permission', $this->slash('U_VER', 'voucher 450 Petrol')->json('text'));
        $this->assertSame(0, ExpenseVoucher::count());
    }

    public function test_review_offers_only_the_buttons_this_person_may_press(): void
    {
        $v = $this->voucher();
        $this->link($this->verifier, 'U_VER');
        $this->link($this->clerk, 'U_CLERK');

        $buttons = fn ($res) => collect($res->json('blocks'))
            ->where('type', 'actions')->flatMap(fn ($b) => $b['elements'])->pluck('action_id')->all();

        $this->assertSame(['voucher_verify'], $buttons($this->slash('U_VER', 'review EV-0001')));
        $this->assertSame([], $buttons($this->slash('U_CLERK', 'review EV-0001')));
        $this->assertSame($v->id, $this->slash('U_VER', 'review EV-0001')->json('blocks.1.elements.0.value'));
    }

    public function test_verify_then_approve_by_two_people_posts_the_expense(): void
    {
        $v = $this->voucher();
        $this->link($this->verifier, 'U_VER');
        $this->link($this->admin, 'U_AMIT');

        $this->press('U_VER', 'voucher_verify', $v->id)->assertOk();
        $this->assertTrue($v->fresh()->isVerified());

        $this->press('U_AMIT', 'voucher_approve', $v->id)->assertOk();

        $v->refresh();
        $this->assertSame('approved', $v->status);
        $this->assertSame($this->admin->id, $v->approved_by);
        $this->assertSame(1, Transaction::count());
        $this->assertStringContainsString('Approved by Amit from Slack', json_encode($this->lastSlackPost()));

        $log = EntryLog::where('entry_id', $v->id)->where('action', 'approved')->first();
        $this->assertSame('slack', $log->via);
        $this->assertSame('Slack @u_amit', $log->via_name);
    }

    public function test_a_button_cannot_skip_verification(): void
    {
        $v = $this->voucher();
        $this->link($this->admin, 'U_AMIT');

        $this->press('U_AMIT', 'voucher_approve', $v->id)->assertOk();

        $this->assertSame('pending', $v->fresh()->status);
        $this->assertStringContainsString('verified before', json_encode($this->lastSlackPost()));
        $this->assertSame('refused', SlackAction::where('name', 'voucher_approve')->first()->outcome);
    }

    public function test_the_verifier_cannot_approve_by_pressing_approve(): void
    {
        $v = $this->voucher();
        $this->link($this->verifier, 'U_VER');
        $this->press('U_VER', 'voucher_verify', $v->id);

        $this->press('U_VER', 'voucher_approve', $v->id);

        $this->assertSame('pending', $v->fresh()->status);
        $this->assertSame(0, Transaction::count());
    }

    public function test_a_grant_withdrawn_after_the_card_was_shown_bites_on_the_press(): void
    {
        $v = $this->voucher();
        $this->link($this->verifier, 'U_VER');
        CompanyUserModule::where('user_id', $this->verifier->id)->where('action', 'verify')->delete();

        $this->press('U_VER', 'voucher_verify', $v->id);

        $this->assertFalse($v->fresh()->isVerified());
    }

    /** Above the rider's usual, the card says so and only an admin gets Approve. */
    public function test_a_claim_above_usual_offers_approve_to_an_admin_only(): void
    {
        $rider = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram', 'position' => 'Rider',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        for ($day = 1; $day <= 5; $day++) {
            $this->voucher([
                'staff_id' => $rider->id, 'voucher_no' => "EV-100{$day}",
                'date' => now()->subDays($day)->toDateString(),
            ]);
        }
        $v = $this->voucher([
            'staff_id' => $rider->id, 'amount' => 900,
            'particulars' => [['label' => 'Petrol', 'amount' => 900]],
            'verification_status' => 'verified', 'verified_by' => $this->verifier->id,
        ]);

        $manager = $this->member('Manager', 'hr_manager', ['view', 'approve']);
        $this->link($manager, 'U_MGR');
        $this->link($this->admin, 'U_AMIT');

        $forManager = $this->slash('U_MGR', 'review EV-0001')->getContent();
        $this->assertStringContainsString('Petrol Rs 900 against the usual Rs 500', $forManager);
        $this->assertStringNotContainsString('voucher_approve', $forManager);
        $this->assertStringContainsString('voucher_approve', $this->slash('U_AMIT', 'review EV-0001')->getContent());

        $this->press('U_MGR', 'voucher_approve', $v->id)->assertOk();
        $this->assertSame('pending', $v->fresh()->status);
    }

    public function test_a_button_for_another_companys_voucher_does_nothing(): void
    {
        $other = Company::create([
            'name' => 'Deda', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        $v = $this->voucher(['company_id' => $other->id, 'voucher_no' => 'EV-9']);
        $this->link($this->admin, 'U_AMIT');

        $this->press('U_AMIT', 'voucher_reject', $v->id);

        $this->assertSame('pending', $v->fresh()->status);
    }

    public function test_reject_closes_it_without_posting(): void
    {
        $v = $this->voucher();
        $this->link($this->admin, 'U_AMIT');

        $this->press('U_AMIT', 'voucher_reject', $v->id);

        $this->assertSame('rejected', $v->fresh()->status);
        $this->assertSame(0, Transaction::count());
    }

    // ── Out ─────────────────────────────────────────────────────────────────

    public function test_replies_only_ever_go_to_slack(): void
    {
        $this->assertTrue(SlackBridge::isSlackResponseUrl(self::RESPONSE_URL));
        $this->assertFalse(SlackBridge::isSlackResponseUrl('https://evil.example/hooks.slack.com'));
        $this->assertFalse(SlackBridge::isSlackResponseUrl('http://hooks.slack.com/x'));
    }

    public function test_an_admin_sees_the_slack_activity_log(): void
    {
        $this->link($this->clerk, 'U_CLERK');
        $this->slash('U_CLERK', 'voucher 450 Petrol');

        Sanctum::actingAs($this->admin);
        $rows = $this->getJson("/api/companies/{$this->company->id}/integrations/slack/actions")
            ->assertOk()->json('data');

        $this->assertContains('voucher', array_column($rows, 'name'));
    }
}

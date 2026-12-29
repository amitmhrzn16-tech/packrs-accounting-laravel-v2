<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyOnboardingSignature;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\HrOnboardingLink;
use App\Models\McpConnection;
use App\Models\Staff;
use App\Models\StaffForm;
use App\Models\User;
use App\Models\UserPin;
use App\Services\Hr\OnboardingSystem;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A joining form from the onboarding system, up to a person approving it here.
 *
 * Everybody in this file is made up.
 *
 * @see VerifyOnboardingSignature
 */
class HrOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Company $company;

    private User $admin;

    private User $viewer;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        Storage::fake('local');
        Http::preventStrayRequests();

        $this->admin = $this->person('Admin', 'super_admin');
        $this->company = $this->newCompany('Test Couriers');
        $this->base = "/api/companies/{$this->company->id}";
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role' => 'company_admin']);

        $this->viewer = $this->person('Viewer');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->viewer->id, 'role' => 'hr_manager']);
        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $this->viewer->id, 'module_key' => 'hr_onboarding', 'action' => 'view']);
    }

    private function person(string $name, string $role = 'viewer', string $pin = '4821'): User
    {
        $user = User::create([
            'name' => $name, 'email' => strtolower($name).'@onboarding.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
        UserPin::create(['user_id' => $user->id, 'pin_hash' => Hash::make($pin), 'is_set' => true]);

        return $user;
    }

    private function newCompany(string $name): Company
    {
        $company = Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        CompanyModule::create(['company_id' => $company->id, 'module_key' => 'payroll', 'enabled' => true, 'enabled_at' => now()]);

        return $company;
    }

    /** @return array{url: string, key: string} */
    private function connect(): array
    {
        $code = $this->actingAs($this->admin)
            ->postJson("{$this->base}/hr/onboarding/connect", ['site_url' => 'https://jobs.example.test/admin?x=1', 'pin' => '4821'])
            ->assertOk()->json('code');

        return json_decode(base64_decode($code), true);
    }

    private function signed(array $link, string $path, string $body, string $type = 'application/json', array $change = []): TestResponse
    {
        $path = parse_url($link['url'], PHP_URL_PATH).$path;
        $time = $change['time'] ?? (string) time();
        $signature = OnboardingSystem::signature($link['key'], $time, 'POST', $path, $body);

        return $this->call('POST', $change['path'] ?? $path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => $type,
            'HTTP_X_PACKRS_TIME' => $time, 'HTTP_X_PACKRS_SIGNATURE' => $signature,
        ], $change['body'] ?? $body);
    }

    private function formBody(array $form = [], array $rest = []): string
    {
        return json_encode($rest + [
            'role' => 'rider', 'designation' => null, 'join_date' => '2026-12-28', 'submitted_at' => '2026-12-23T10:00:00+05:45',
            'files' => ['citizenship_photo'],
            'form' => $form + [
                'full_name' => 'Sita Example', 'phone' => '9800000001', 'email' => 'SITA@example.test',
                'citizenship_no' => '00-00-00-00000', 'bank_name' => 'Example Bank', 'bank_account' => '000111222333',
                'father_name' => 'Father Example', 'guarantor_name' => 'Guarantor Example', 'guarantor_phone' => '9800000002',
            ],
        ]);
    }

    private function arrive(array $link, string $id = 'form-1', array $form = []): StaffForm
    {
        $this->signed($link, "/forms/{$id}/files/citizenship_photo", base64_decode(self::PNG), 'image/png')->assertOk();
        $this->signed($link, "/forms/{$id}", $this->formBody($form))->assertOk();

        return StaffForm::where('external_id', $id)->firstOrFail();
    }

    private function decide(StaffForm $form, string $what, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/{$what}", $data + ['pin' => '4821']);
    }

    // ── Connecting ──────────────────────────────────────────────────────────

    public function test_the_code_is_shown_once_and_the_key_is_kept_encrypted(): void
    {
        $link = $this->connect();

        $this->assertGreaterThanOrEqual(48, strlen($link['key']));
        $row = DB::table('hr_onboarding_links')->first();
        $this->assertSame('https://jobs.example.test', $row->site_url);
        $this->assertStringNotContainsString($link['key'], json_encode($row));

        $state = $this->getJson("{$this->base}/hr/onboarding")->assertOk();
        $state->assertJson(['connected' => true, 'can_connect' => true]);
        $this->assertStringNotContainsString($link['key'], $state->getContent());
        $this->assertStringNotContainsString($link['key'], EntryLog::all()->toJson());
    }

    /** @return array{0: string, 1: string} the file's key, and the pages' address in it */
    private function beside(array $with = []): array
    {
        $key = str_repeat('s', 64);
        $file = tempnam(sys_get_temp_dir(), 'set-up');
        file_put_contents($file, json_encode($with + ['server' => 'https://books.example.test/onboarding-server', 'pages' => 'https://jobs.example.test', 'key' => $key]));
        config(['services.onboarding.set_up_file' => $file]);
        $this->beforeApplicationDestroyed(fn () => @unlink($file));

        return [$key, 'https://jobs.example.test'];
    }

    public function test_setting_up_makes_the_sign_in_and_the_connection_together(): void
    {
        [$key, $pages] = $this->beside();
        Http::fake([
            'https://books.example.test/onboarding-server/api/set-up' => Http::response(['sign_in' => "$pages/login", 'email' => 'boss@example.test']),
            'https://books.example.test/onboarding-server/api/hr-link/summary' => Http::response(['applied' => 0]),
        ]);

        $this->actingAs($this->admin)->postJson("{$this->base}/hr/onboarding/set-up", ['email' => 'boss@example.test', 'password' => 'chosen-by-them', 'pin' => '4821'])
            ->assertOk()->assertJson(['sign_in' => "$pages/login", 'connected' => true, 'can_set_up' => true, 'last_error' => null])
            ->assertJsonMissing(['password' => 'chosen-by-them']);

        $link = HrOnboardingLink::sole();
        $this->assertSame($pages, $link->site_url);
        $this->assertNotNull($link->last_seen_at);

        // Straight to the server, signed with its own key, with the code the other side needs.
        Http::assertSent(function ($r) use ($key, $link, $pages) {
            if (! str_ends_with($r->url(), '/api/set-up')) {
                return false;
            }
            $code = json_decode(base64_decode($r->data()['code']), true);

            return $r->header('X-Packrs-Signature')[0] === OnboardingSystem::signature($key, $r->header('X-Packrs-Time')[0], 'POST', 'api/set-up', $r->body())
                && $code['key'] === $link->key && str_ends_with($code['url'], "/api/hr-onboarding/{$link->id}")
                && $r->data()['public_url'] === $pages && $r->data()['password'] === 'chosen-by-them';
        });
        $this->assertStringNotContainsString('chosen-by-them', EntryLog::all()->toJson());

        // Later questions stay on this server too, signed for the path the other side sees.
        Http::assertSent(fn ($r) => $r->url() === 'https://books.example.test/onboarding-server/api/hr-link/summary'
            && $r->header('X-Packrs-Signature')[0] === OnboardingSystem::signature($link->key, $r->header('X-Packrs-Time')[0], 'GET', 'api/hr-link/summary', ''));
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), $pages));
    }

    public function test_the_connection_follows_the_pages_to_a_new_address(): void
    {
        $this->connect();
        $this->beside(['pages' => 'https://own.example.test', 'was' => ['https://jobs.example.test']]);
        Http::fake(['https://books.example.test/onboarding-server/api/hr-link/links' => Http::response(['hiring' => [], 'joining' => []])]);

        $this->actingAs($this->admin)->getJson("{$this->base}/hr/onboarding/links")->assertOk();

        $this->assertSame('https://own.example.test', HrOnboardingLink::sole()->site_url);

        // Still one system for one company, under either name.
        HrOnboardingLink::sole()->forceFill(['company_id' => $this->newCompany('Other Couriers')->id, 'site_url' => 'https://jobs.example.test'])->save();
        $this->postJson("{$this->base}/hr/onboarding/set-up", ['email' => 'boss@example.test', 'password' => 'chosen-by-them', 'pin' => '4821'])->assertStatus(422);
    }

    public function test_a_refusal_on_the_way_is_not_taken_for_an_unknown_connection(): void
    {
        $this->connect();
        Http::fakeSequence('*/api/hr-link/links')
            ->push(['message' => 'Unauthorized.'], 401)
            ->push('<html>One moment, please</html>', 403);
        $ask = fn () => $this->actingAs($this->admin)->getJson("{$this->base}/hr/onboarding/links")->assertStatus(502)->json('message');

        $this->assertStringContainsString('does not know this connection', $ask());
        $this->assertStringContainsString('answer 403', $ask());
    }

    public function test_a_set_up_that_fails_leaves_the_connection_as_it_was(): void
    {
        $before = $this->connect();
        $this->beside();
        $ask = fn () => $this->actingAs($this->admin)->postJson("{$this->base}/hr/onboarding/set-up", ['email' => 'staff@example.test', 'password' => 'chosen-by-them', 'pin' => '4821']);

        Http::fakeSequence('*/api/set-up')
            ->push(['message' => 'That email belongs to somebody else.'], 422)
            ->push('oops', 500);

        $ask()->assertStatus(422)->assertJsonPath('message', 'That email belongs to somebody else.');
        $ask()->assertStatus(502);
        $this->assertSame($before['key'], HrOnboardingLink::sole()->key);
    }

    public function test_setting_up_takes_an_admin_their_pin_and_a_system_on_this_server(): void
    {
        $url = "{$this->base}/hr/onboarding/set-up";
        $give = ['email' => 'boss@example.test', 'password' => 'chosen-by-them', 'pin' => '4821'];
        Http::fake();
        config(['services.onboarding.set_up_file' => '/nowhere/at/all.json']);

        $this->actingAs($this->admin)->postJson($url, $give)->assertStatus(422);
        $this->getJson("{$this->base}/hr/onboarding")->assertJson(['can_set_up' => false]);

        [, $pages] = $this->beside();
        $this->postJson($url, ['pin' => '0000'] + $give)->assertStatus(422);
        $this->postJson($url, ['password' => 'short'] + $give)->assertStatus(422);
        $this->actingAs($this->viewer)->postJson($url, $give)->assertForbidden();

        // Another company has it already.
        $other = $this->newCompany('Other Couriers');
        (new HrOnboardingLink)->forceFill(['company_id' => $other->id, 'site_url' => $pages, 'key' => str_repeat('k', 64), 'created_by' => $this->admin->id])->save();
        $this->actingAs($this->admin)->postJson($url, $give)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(1, HrOnboardingLink::count());
    }

    public function test_connecting_takes_an_admin_their_pin_and_a_public_https_address(): void
    {
        $url = "{$this->base}/hr/onboarding/connect";
        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $this->viewer->id, 'module_key' => 'hr_onboarding', 'action' => 'add']);
        $this->actingAs($this->viewer)->postJson($url, ['site_url' => 'https://jobs.example.test', 'pin' => '4821'])->assertForbidden();

        $this->actingAs($this->admin);
        $this->postJson($url, ['site_url' => 'https://jobs.example.test'])->assertUnprocessable();
        foreach (['http://jobs.example.test', 'https://127.0.0.1', 'https://localhost', 'https://me:pw@jobs.example.test', 'jobs'] as $bad) {
            $this->postJson($url, ['site_url' => $bad, 'pin' => '4821'])->assertUnprocessable();
        }
        $this->assertSame(0, HrOnboardingLink::count());
    }

    // ── What arrives ────────────────────────────────────────────────────────

    public function test_only_a_signed_request_is_taken(): void
    {
        $link = $this->connect();
        $body = $this->formBody([], ['files' => []]);

        $this->postJson($link['url'].'/forms/form-1', json_decode($body, true))->assertUnauthorized();
        $this->signed(['key' => 'wrong'] + $link, '/forms/form-1', $body)->assertUnauthorized();
        $this->signed($link, '/forms/form-1', $body, change: ['time' => (string) (time() - 301)])->assertUnauthorized();
        $this->signed($link, '/forms/form-1', $body, change: ['body' => str_replace('Sita', 'Gita', $body)])->assertUnauthorized();
        $this->signed($link, '/forms/form-1', $body, change: ['path' => parse_url($link['url'], PHP_URL_PATH).'/forms/form-2'])->assertUnauthorized();
        $this->assertSame(0, StaffForm::count());

        // A new code ends the old key.
        $new = $this->connect();
        $this->signed($link, '/forms/form-1', $body)->assertUnauthorized();
        $this->signed($new, '/forms/form-1', $body)->assertOk();
    }

    public function test_a_form_waits_and_makes_nobody_staff(): void
    {
        $form = $this->arrive($this->connect());

        $this->assertSame(StaffForm::PENDING, $form->status);
        $this->assertSame('2026-12-23 04:15:00', $form->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, Staff::count());
        $this->getJson("{$this->base}/hr/onboarding")->assertJson(['waiting' => 1]);
    }

    public function test_sending_twice_changes_nothing(): void
    {
        $link = $this->connect();
        $this->arrive($link);
        $this->arrive($link, 'form-1', ['full_name' => 'Somebody Else']);

        $this->assertSame('Sita Example', StaffForm::sole()->name);
    }

    public function test_a_form_without_its_photos_or_with_a_script_is_refused(): void
    {
        $link = $this->connect();
        $this->signed($link, '/forms/form-1', $this->formBody())->assertUnprocessable();
        $this->signed($link, '/forms/form-1/files/citizenship_photo', '<?php echo 1;', 'image/png')->assertUnprocessable();
        $this->signed($link, '/forms/form-1/files/citizenship_photo', '<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/png')->assertUnprocessable();
        $this->signed($link, '/forms/form-1', $this->formBody(['full_name' => ['a']], ['files' => []]))->assertUnprocessable();

        $this->assertSame(0, StaffForm::where('status', StaffForm::PENDING)->count());
    }

    // ── Who may read it ─────────────────────────────────────────────────────

    public function test_details_are_encrypted_and_never_in_a_list(): void
    {
        $form = $this->arrive($this->connect());
        $secrets = ['000111222333', '00-00-00-00000', 'Father Example', '9800000001'];

        $list = $this->getJson("{$this->base}/hr/onboarding/forms")->assertOk();
        $this->assertSame('Sita Example', $list->json('data.0.name'));

        $stored = json_encode(DB::table('staff_forms')->get()).EntryLog::all()->toJson().$list->getContent();
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        foreach (Storage::disk('local')->allFiles() as $file) {
            $this->assertStringNotContainsString('PNG', Storage::disk('local')->get($file));
        }
        $this->assertSame('000111222333', $form->details['bank_account']);
    }

    public function test_opening_one_takes_the_grant_and_the_pin_and_is_logged(): void
    {
        $form = $this->arrive($this->connect());
        $open = "{$this->base}/hr/onboarding/forms/{$form->id}/open";

        $this->actingAs($this->viewer)->getJson("{$this->base}/hr/onboarding/forms")->assertOk();
        $this->postJson($open, ['pin' => '4821'])->assertForbidden();
        $this->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/files/citizenship_photo", ['pin' => '4821'])->assertForbidden();
        $this->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/approve", ['pin' => '4821'])->assertForbidden();

        $this->actingAs($this->admin);
        $this->assertStringNotContainsString('000111222333', $this->postJson($open)->assertUnprocessable()->getContent());
        $this->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/files/citizenship_photo")->assertUnprocessable();

        $seen = $this->postJson($open, ['pin' => '4821'])->assertOk();
        $seen->assertJsonPath('details.bank_account', '000111222333')->assertJsonPath('files.0.kind', 'citizenship_photo');
        $this->assertStringContainsString('no-store', $seen->headers->get('Cache-Control'));
        $this->assertSame(1, EntryLog::where('action', 'form_opened')->where('performed_by', $this->admin->id)->count());

        $photo = $this->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/files/citizenship_photo", ['pin' => '4821'])->assertOk();
        $this->assertSame(base64_decode(self::PNG), $photo->getContent());
        $this->postJson("{$this->base}/hr/onboarding/forms/{$form->id}/files/nid_photo", ['pin' => '4821'])->assertNotFound();
    }

    public function test_a_pin_cannot_be_guessed(): void
    {
        $form = $this->arrive($this->connect());
        foreach (range(1, 5) as $i) {
            $this->decide($form, 'open', ['pin' => '000'.$i])->assertUnprocessable();
        }
        $this->decide($form, 'open')->assertStatus(429);
        $this->travel(16)->minutes();
        $this->decide($form, 'open')->assertOk();
    }

    public function test_another_company_cannot_reach_it(): void
    {
        $form = $this->arrive($this->connect());
        $other = $this->newCompany('Other Couriers');

        $this->actingAs($this->admin)->postJson("/api/companies/{$other->id}/hr/onboarding/forms/{$form->id}/open", ['pin' => '4821'])->assertNotFound();
        $this->getJson("/api/companies/{$other->id}/hr/onboarding/forms")->assertJsonCount(0, 'data');
        $this->actingAs($this->person('Stranger'))->getJson("{$this->base}/hr/onboarding/forms")->assertForbidden();
    }

    // ── Deciding ────────────────────────────────────────────────────────────

    public function test_approving_makes_one_active_staff_member_with_no_login(): void
    {
        $form = $this->arrive($this->connect());
        Http::fake(['jobs.example.test/*' => Http::response(['ok' => true])]);
        $yes = ['name' => 'Sita Example', 'position' => 'Rider', 'join_date' => '2026-12-28', 'salary' => 20000];

        $this->decide($form, 'approve', ['pin' => '1111'] + $yes)->assertUnprocessable();
        $this->assertSame(0, Staff::count());

        $this->decide($form, 'approve', $yes)->assertOk()->assertJson(['status' => 'approved', 'reviewed_by' => 'Admin']);
        $staff = Staff::sole();
        $this->assertTrue($staff->is_active);
        $this->assertFalse($staff->can_login);
        $this->assertSame(['9800000001', 'sita@example.test', '000111222333', 'Guarantor Example, 9800000002', '2026-12-28'], [
            $staff->phone, $staff->email, $staff->bank_account, $staff->emergency_contact, $staff->join_date->toDateString(),
        ]);

        $this->decide($form, 'approve', $yes)->assertUnprocessable();
        $this->assertSame(1, Staff::count());

        Http::assertSent(function ($r) {
            $key = HrOnboardingLink::sole()->key;

            return $r->url() === 'https://jobs.example.test/api/hr-link/joining-links/form-1/decision'
                && $r->data() === ['decision' => 'approved']
                && $r->header('X-Packrs-Signature')[0] === OnboardingSystem::signature(
                    $key, $r->header('X-Packrs-Time')[0], 'POST', 'api/hr-link/joining-links/form-1/decision', $r->body());
        });
        $this->assertNotNull($form->fresh()->decision_sent_at);
    }

    public function test_somebody_already_on_the_list_is_not_added_twice(): void
    {
        $form = $this->arrive($this->connect());
        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita E', 'position' => 'Rider', 'phone' => '9800000001',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $answer = $this->decide($form, 'approve', ['name' => 'Sita Example', 'position' => 'Rider', 'join_date' => '2026-12-28']);
        $answer->assertUnprocessable();
        $this->assertStringContainsString('already exists', $answer->json('message'));
        $this->assertSame(StaffForm::PENDING, $form->fresh()->status);
    }

    public function test_rejecting_deletes_what_they_wrote(): void
    {
        $form = $this->arrive($this->connect());
        Http::fake(['jobs.example.test/*' => Http::response('', 500)]);

        // The other side being down changes nothing here.
        $this->decide($form, 'reject', ['note' => 'Not joining'])->assertOk()->assertJson(['status' => 'rejected']);
        $form->refresh();
        $this->assertNull($form->details);
        $this->assertNull($form->files);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Staff::count());
        $this->assertNull($form->decision_sent_at);
    }

    // ── Making links ────────────────────────────────────────────────────────

    public function test_links_are_made_over_there_and_its_own_words_come_back(): void
    {
        $this->actingAs($this->admin)->postJson("{$this->base}/hr/onboarding/hiring-links", ['role' => 'rider'])->assertUnprocessable();
        $this->connect();
        Http::fake([
            '*/hiring-links' => Http::response(['link' => 'https://jobs.example.test/?l=abc'], 201),
            '*/joining-links' => Http::response(['message' => 'There is already an unused joining link for this person.'], 422),
            '*/links' => Http::response('', 401),
        ]);

        $this->postJson("{$this->base}/hr/onboarding/hiring-links", ['role' => 'rider', 'source' => 'facebook'])
            ->assertCreated()->assertJson(['link' => 'https://jobs.example.test/?l=abc']);
        $this->postJson("{$this->base}/hr/onboarding/joining-links", ['name' => 'Sita Example', 'role' => 'rider'])
            ->assertUnprocessable()->assertJson(['message' => 'There is already an unused joining link for this person.']);
        $this->getJson("{$this->base}/hr/onboarding/links")->assertStatus(502);
        $this->assertStringContainsString('Connect it again', $this->getJson("{$this->base}/hr/onboarding")->json('last_error'));

        $this->actingAs($this->viewer)->postJson("{$this->base}/hr/onboarding/hiring-links", ['role' => 'rider'])->assertForbidden();
    }

    // ── The HR agent ────────────────────────────────────────────────────────

    private function agent(string $method, array $params, string $token): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk()->json();
    }

    public function test_the_hr_agent_makes_links_and_reads_totals_and_nothing_more(): void
    {
        $form = $this->arrive($this->connect());
        Http::fake([
            '*/links' => Http::response(['hiring' => [], 'joining' => [['id' => 'form-1', 'first_name' => 'Sita', 'state' => 'sent']]]),
            '*/hiring-links' => Http::response(['link' => 'https://jobs.example.test/?l=abc'], 201),
            '*/jobs' => Http::response(['data' => [['id' => 4, 'title' => 'Rider', 'ad' => ['state' => 'waiting']]]]),
            '*/jobs/4/ad' => Http::response(['id' => 4, 'ad' => ['state' => 'prepared']]),
            '*/summary' => Http::response(['months' => []]),
        ]);
        $token = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'HR agent', 'scope' => 'hr_agent'])->assertCreated()->json('token');
        $names = fn () => array_column($this->agent('tools/list', [], $token)['result']['tools'], 'name');
        $call = fn (string $tool, array $args = []) => $this->agent('tools/call', ['name' => $tool, 'arguments' => $args], $token);

        $this->assertSame(['hr_totals', 'onboarding_status', 'job_posts'], $names());
        $this->assertTrue($call('create_hiring_link', ['role' => 'rider'])['result']['isError']);

        McpConnection::sole()->update(['can_write' => true]);
        $this->assertSame(['hr_totals', 'onboarding_status', 'job_posts', 'post_job', 'save_job_ad', 'create_hiring_link', 'create_joining_link'], $names());
        $made = $call('create_hiring_link', ['role' => 'rider'])['result'];
        $this->assertFalse($made['isError'], $made['content'][0]['text']);

        $jobs = $call('job_posts')['result'];
        $this->assertSame('waiting', json_decode($jobs['content'][0]['text'], true)['data'][0]['ad']['state'] ?? $jobs['content'][0]['text']);
        $saved = $call('save_job_ad', ['job' => 4, 'state' => 'prepared', 'ad_id' => '120210000000001'])['result'];
        $this->assertFalse($saved['isError'], $saved['content'][0]['text']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/hr-link/jobs/4/ad') && $r->data() === ['state' => 'prepared', 'ad_id' => '120210000000001']);
        $this->assertTrue($call('save_job_ad', ['job' => 4, 'state' => 'waiting'])['result']['isError']);
        $posted = $call('post_job', ['title' => 'Rider', 'place' => 'Kathmandu'])['result'];
        $this->assertFalse($posted['isError'], $posted['content'][0]['text']);

        // Asking by name for what other connectors have.
        foreach (['staff_directory', 'expense_vouchers', 'people_and_pay', 'add_staff_advance', 'approve_form'] as $other) {
            $this->assertArrayHasKey('error', $call($other), $other);
        }

        $status = $call('onboarding_status')['result'];
        $totals = $call('hr_totals', ['months' => 3])['result'];
        $this->assertFalse($status['isError'], $status['content'][0]['text']);
        $this->assertFalse($totals['isError'], $totals['content'][0]['text']);
        $this->assertSame(1, json_decode($status['content'][0]['text'], true)['forms_waiting_for_approval']);
        $said = $status['content'][0]['text'].$totals['content'][0]['text'];
        foreach (['Sita Example', '000111222333', '9800000001', '"pay"', '"top"'] as $private) {
            $this->assertStringNotContainsString($private, $said);
        }
        $this->assertSame(StaffForm::PENDING, $form->fresh()->status);
    }

    public function test_a_scope_nobody_knows_has_no_tools(): void
    {
        ['token' => $token, 'connection' => $c] = McpConnection::issue($this->company->id, $this->admin->id, 'Odd');
        $c->forceFill(['scope' => 'something_else'])->save();

        $this->assertSame([], $this->agent('tools/list', [], $token)['result']['tools']);
        $this->assertArrayHasKey('error', $this->agent('tools/call', ['name' => 'staff_directory', 'arguments' => []], $token));
    }
}

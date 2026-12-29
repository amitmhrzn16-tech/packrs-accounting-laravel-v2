<?php

namespace Tests\Feature;

use App\Mcp\ToolRegistry;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\McpConnection;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The Claude connector: one JSON-RPC endpoint, read-only, and never a way past
 * the permission model.
 *
 * That last part is the whole reason this is tested at length. A token is not a
 * principal here — it names a person, and every tool re-asks the questions the
 * HTTP routes ask about that person: the company's module switch, their
 * CompanyUserModule grant, and the Spatie permission the matching controller
 * checks. A connector that answered more than its owner could open in the
 * browser would be a quiet hole in the middle of a system that is careful
 * everywhere else, and nobody would see it, because it would look like it was
 * working.
 */
class McpConnectorTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Amit', 'email' => 'mcp-owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff', 'expense_vouchers'], $this->owner,
        );

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'role' => 'company_admin',
        ]);

        foreach (['staff', 'expense_vouchers', 'general_ledger', 'dms_sync'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $this->grant($this->owner, ['staff', 'expense_vouchers', 'general_ledger', 'dms_sync', 'dms_cod_report']);
        $this->owner->givePermissionTo(['reports.financial.view', 'tax.return.view']);

        $this->token = McpConnection::issue(
            $this->company->id, $this->owner->id, "Amit's laptop",
        )['token'];
    }

    /** @param string[] $modules */
    private function grant(User $user, array $modules, string $action = 'view'): void
    {
        foreach ($modules as $module) {
            CompanyUserModule::firstOrCreate([
                'company_id' => $this->company->id,
                'user_id' => $user->id,
                'module_key' => $module,
                'action' => $action,
            ]);
        }
    }

    /** One JSON-RPC call, with whatever credential is given. */
    private function rpc(string $method, array $params = [], ?string $token = null, mixed $id = 1)
    {
        $payload = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ($params !== []) {
            $payload['params'] = $params;
        }

        return $this->withHeaders([
            'Authorization' => 'Bearer '.($token ?? $this->token),
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', $payload);
    }

    /** @return string[] the tool names offered */
    private function toolNames(?string $token = null): array
    {
        return array_column(
            $this->rpc('tools/list', [], $token)->assertOk()->json('result.tools'),
            'name',
        );
    }

    // ── The credential ──────────────────────────────────────────────────────

    public function test_a_request_with_no_token_is_refused(): void
    {
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', -32001);
    }

    public function test_a_wrong_token_is_refused(): void
    {
        $this->rpc('tools/list', [], 'packrs_mcp_not-a-real-token')->assertStatus(401);
    }

    /** Revoking has to bite on the next request, not on some later refresh. */
    public function test_a_revoked_connector_stops_working(): void
    {
        $this->rpc('tools/list')->assertOk();

        McpConnection::query()->update(['is_active' => false]);

        $this->rpc('tools/list')->assertStatus(401);
    }

    /**
     * The stored value is a hash, so the token cannot be read back out of the
     * database by anybody who gets a copy of it.
     */
    public function test_only_a_hash_of_the_token_is_stored(): void
    {
        $row = McpConnection::first();

        $this->assertNotSame($this->token, $row->token_hash);
        $this->assertSame(hash('sha256', $this->token), $row->token_hash);
        $this->assertArrayNotHasKey('token_hash', $row->toArray());
    }

    /** The other two header spellings Claude's connector UI offers. */
    public function test_the_api_key_headers_are_accepted(): void
    {
        foreach (['X-Api-Key', 'X-Auth-Token'] as $header) {
            $this->withHeaders([$header => $this->token])
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
                ->assertOk();
        }
    }

    /**
     * Never from the query string.
     *
     * A URL is written to every access log between Claude and here, and
     * Claude's own guidance says not to read credentials from one.
     */
    public function test_a_token_in_the_query_string_is_not_a_credential(): void
    {
        $this->postJson('/api/mcp?token='.$this->token, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ])->assertStatus(401);
    }

    public function test_using_a_connector_records_that_it_was_used(): void
    {
        $this->assertNull(McpConnection::first()->last_used_at);

        $this->rpc('ping')->assertOk();

        $this->assertNotNull(McpConnection::first()->last_used_at);
    }

    // ── The protocol ────────────────────────────────────────────────────────

    public function test_initialize_answers_with_tools_and_who_this_is(): void
    {
        $result = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'claude', 'version' => '1.0'],
        ])->assertOk()->json('result');

        $this->assertSame('2025-06-18', $result['protocolVersion']);
        $this->assertArrayHasKey('tools', $result['capabilities']);
        $this->assertSame('packrs-accounting', $result['serverInfo']['name']);
        // The things a model cannot know about this company's books.
        $this->assertStringContainsString('NPR', $result['instructions']);
    }

    /**
     * A client's own protocol version is agreed to rather than argued with.
     *
     * This server speaks three methods that have not changed across revisions,
     * so naming a version of its own would only create a disagreement it has no
     * reason to have — and the spec moves faster than this endpoint will.
     */
    public function test_a_newer_protocol_version_is_agreed_to(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2026-07-28'])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2026-07-28');
    }

    /** A notification wanted no answer, and 202 with no body is the answer. */
    public function test_a_notification_gets_no_response_body(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $response->assertStatus(202);
    }

    public function test_an_unknown_method_is_a_protocol_error(): void
    {
        $this->rpc('resources/list')->assertOk()->assertJsonPath('error.code', -32601);
    }

    public function test_a_body_that_is_not_a_request_is_refused(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->postJson('/api/mcp', ['hello' => 'there'])
            ->assertJsonPath('error.code', -32600);
    }

    // ── What is offered, and to whom ────────────────────────────────────────

    public function test_the_owner_is_offered_every_tool(): void
    {
        $names = $this->toolNames();

        foreach ([
            'trial_balance', 'income_statement', 'balance_sheet', 'cash_flow',
            'vat_return', 'cod_report', 'pending_expense_vouchers', 'staff_directory',
        ] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    /** Read-only: nothing on offer writes, and nothing is named as if it might. */
    public function test_no_tool_offers_to_change_anything(): void
    {
        foreach ($this->toolNames() as $name) {
            $this->assertDoesNotMatchRegularExpression(
                '/^(create|update|delete|approve|post|pay|verify|reject|issue)_/',
                $name,
                "{$name} reads like a write",
            );
        }
    }

    /** Every tool says it is in NPR, because a model cannot know that. */
    public function test_every_tool_describes_its_currency(): void
    {
        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');

        foreach ($tools as $tool) {
            if ($tool['name'] === 'staff_directory') {
                continue;   // a list of people, with no money in it unless pay is allowed
            }
            $this->assertStringContainsString('NPR', $tool['description'], $tool['name']);
        }
    }

    /**
     * A grant the person does not hold is a tool they are never shown.
     *
     * This is the test that matters: somebody who cannot open the books in the
     * browser must not be able to read them through Claude.
     */
    public function test_a_person_without_a_grant_is_not_offered_the_tool(): void
    {
        $clerk = $this->userWithGrants(['staff']);
        $token = McpConnection::issue($this->company->id, $clerk->id, 'clerk')['token'];

        $names = $this->toolNames($token);

        $this->assertContains('staff_directory', $names);
        $this->assertNotContains('trial_balance', $names);
        $this->assertNotContains('pending_expense_vouchers', $names);
    }

    /**
     * And calling it anyway is refused.
     *
     * tools/list is a convenience; a client may call whatever it likes, and a
     * grant withdrawn five minutes ago has to bite on the call.
     */
    public function test_a_tool_the_person_cannot_use_is_refused_when_called(): void
    {
        $clerk = $this->userWithGrants(['staff']);
        $token = McpConnection::issue($this->company->id, $clerk->id, 'clerk')['token'];

        $result = $this->rpc('tools/call', [
            'name' => 'trial_balance',
            'arguments' => ['from' => '2026-01-01', 'to' => '2026-01-31'],
        ], $token)->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('do not have access', $result['content'][0]['text']);
    }

    /**
     * The Spatie permission the controller checks is checked here too.
     *
     * The GL reports sit behind both a module grant and reports.financial.view.
     * Holding one without the other opens nothing through the API, and must
     * open nothing through this.
     */
    public function test_the_module_grant_alone_does_not_open_the_books(): void
    {
        $bookkeeper = $this->userWithGrants(['general_ledger']);
        $token = McpConnection::issue($this->company->id, $bookkeeper->id, 'bookkeeper')['token'];

        $this->assertNotContains('trial_balance', $this->toolNames($token));

        $bookkeeper->givePermissionTo('reports.financial.view');

        $this->assertContains('trial_balance', $this->toolNames($token));
    }

    /** A module the company has switched off does not exist for anyone. */
    public function test_a_module_switched_off_for_the_company_hides_its_tools(): void
    {
        $this->assertContains('pending_expense_vouchers', $this->toolNames());

        CompanyModule::where('company_id', $this->company->id)
            ->where('module_key', 'expense_vouchers')
            ->update(['enabled' => false]);

        $this->assertNotContains('pending_expense_vouchers', $this->toolNames());
    }

    private function userWithGrants(array $modules): User
    {
        $user = User::create([
            'name' => 'Clerk '.count($modules).'-'.uniqid(),
            'email' => uniqid('mcp-clerk-').'@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role' => 'accountant',
        ]);

        $this->grant($user, $modules);

        return $user;
    }

    // ── Calling a tool ──────────────────────────────────────────────────────

    public function test_a_tool_answers_with_json_text(): void
    {
        $result = $this->rpc('tools/call', [
            'name' => 'staff_directory',
            'arguments' => [],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError']);
        $this->assertSame('text', $result['content'][0]['type']);
        $this->assertIsArray(json_decode($result['content'][0]['text'], true));
    }

    /**
     * The balance sheet asks for one date, not a range.
     *
     * Its service takes a single `as_of` where the other reports take two
     * dates, and a tool that offered a range would be passing an argument the
     * report has no use for — which is how this went wrong the first time, with
     * three arguments handed to a method that takes two.
     */
    public function test_the_balance_sheet_takes_a_single_date(): void
    {
        $schema = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))
            ->firstWhere('name', 'balance_sheet')['inputSchema'];

        $this->assertSame(['as_of'], $schema['required']);
        $this->assertArrayNotHasKey('from', $schema['properties']);

        $result = $this->rpc('tools/call', [
            'name' => 'balance_sheet',
            'arguments' => ['as_of' => '2026-03-31'],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError'], json_encode($result));
    }

    /** And says so when it is given nothing to stand on. */
    public function test_the_balance_sheet_needs_its_date(): void
    {
        $result = $this->rpc('tools/call', [
            'name' => 'balance_sheet',
            'arguments' => [],
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('as_of', $result['content'][0]['text']);
    }

    public function test_an_unknown_tool_is_a_protocol_error(): void
    {
        $this->rpc('tools/call', ['name' => 'drop_everything', 'arguments' => []])
            ->assertOk()
            ->assertJsonPath('error.code', -32602);
    }

    /**
     * A missing date is the caller's mistake, said in words the caller can act
     * on — and as a tool error, so the model reads it and retries rather than
     * the client deciding the server is broken.
     */
    public function test_a_missing_date_range_says_what_is_missing(): void
    {
        $result = $this->rpc('tools/call', [
            'name' => 'pending_expense_vouchers',
            'arguments' => ['to' => '2026-01-31'],
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('from', $result['content'][0]['text']);
    }

    public function test_a_backwards_date_range_is_refused(): void
    {
        $result = $this->rpc('tools/call', [
            'name' => 'pending_expense_vouchers',
            'arguments' => ['from' => '2026-03-01', 'to' => '2026-01-01'],
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
    }

    public function test_the_staff_directory_lists_people(): void
    {
        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'salary' => 20000, 'is_active' => true,
            'created_by' => $this->owner->id,
        ]);

        $payload = $this->callJson('staff_directory', []);

        $this->assertSame(1, $payload['count']);
        $this->assertSame('Ram Bahadur', $payload['staff'][0]['name']);
    }

    /**
     * Somebody past their last working day is not current staff here either.
     *
     * The same rule the attendance sheet uses, so the two cannot disagree about
     * who works here.
     */
    public function test_the_staff_directory_leaves_out_people_who_have_left(): void
    {
        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'is_active' => true,
            'left_on' => now()->subMonth()->toDateString(),
            'created_by' => $this->owner->id,
        ]);

        $this->assertSame(0, $this->callJson('staff_directory', [])['count']);
        $this->assertSame(1, $this->callJson('staff_directory', ['include_departed' => true])['count']);
    }

    /**
     * "Today" is the company's day, not the server's.
     *
     * config('app.timezone') is UTC and a company defaults to Asia/Kathmandu,
     * so for the five and three quarter hours before midnight UTC the server's
     * date is already yesterday here. A directory that asked `now()` would drop
     * somebody on the morning of their last working day, or keep them a day
     * too long, depending on the hour it was asked — which is the worst kind of
     * wrong, because it is right most of the time.
     *
     * The clock is frozen rather than left to the hour this runs: a test that
     * only fails between 18:15 and midnight is a test that passes for weeks and
     * then blames whatever was pushed that evening. That is exactly how this
     * surfaced.
     */
    public function test_the_directory_reads_the_companys_clock_not_the_servers(): void
    {
        // 20:00 UTC is already 01:45 the next day in Kathmandu.
        Carbon::setTestNow('2026-06-15 20:00:00');
        $this->company->update(['timezone' => 'Asia/Kathmandu']);

        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'is_active' => true,
            // Yesterday on the company's clock; still today on the server's.
            'left_on' => '2026-06-15',
            'created_by' => $this->owner->id,
        ]);

        $this->assertSame(0, $this->callJson('staff_directory', [])['count']);
    }

    /** And somebody whose last day it still is stays listed. */
    public function test_somebody_on_their_last_day_is_still_in_the_directory(): void
    {
        Carbon::setTestNow('2026-06-15 20:00:00');
        $this->company->update(['timezone' => 'Asia/Kathmandu']);

        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai',
            'position' => 'rider', 'is_active' => true,
            'left_on' => '2026-06-16',   // today, in Kathmandu
            'created_by' => $this->owner->id,
        ]);

        $this->assertSame(1, $this->callJson('staff_directory', [])['count']);
    }

    /**
     * Pay rides on the grant that already means "may see what people are paid".
     *
     * A connector held by somebody who cannot open salary must not be the way
     * round it — the same rule the staff picker follows.
     */
    public function test_pay_is_only_shown_to_somebody_who_may_see_pay(): void
    {
        Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur',
            'position' => 'rider', 'salary' => 20000, 'is_active' => true,
            'created_by' => $this->owner->id,
        ]);

        $clerk = $this->userWithGrants(['staff']);
        $token = McpConnection::issue($this->company->id, $clerk->id, 'clerk')['token'];

        $withoutPay = $this->callJson('staff_directory', [], $token);
        $this->assertArrayNotHasKey('salary', $withoutPay['staff'][0]);

        $this->grant($clerk, ['salary']);

        $withPay = $this->callJson('staff_directory', [], $token);
        $this->assertEqualsWithDelta(20000.0, $withPay['staff'][0]['salary'], 0.01);
    }

    // ── Issuing one tells you what it will answer ───────────────────────────

    /**
     * "No tools appeared" is the least useful thing a connector can report.
     *
     * A connector carries its owner's access and nothing more, so one issued to
     * somebody without the grants is empty — and empty looks exactly like
     * broken from the other end. The issue command says which tools it will
     * offer and, for the rest, which of the three gates closed, at the one
     * moment somebody is in a position to act on it.
     */
    public function test_issuing_a_connector_lists_the_tools_it_will_offer(): void
    {
        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => $this->company->id,
            '--user' => $this->owner->email,
            '--name' => 'Reporting laptop',
        ])
            ->expectsOutputToContain('Tools this connector will offer')
            ->expectsOutputToContain('trial_balance')
            ->expectsOutputToContain('staff_directory')
            ->assertExitCode(0);
    }

    /**
     * And names the gate that closed, which decides whose job the fix is:
     * a module switch, a module grant, or a permission the screens never used.
     */
    public function test_a_refused_tool_says_which_gate_closed(): void
    {
        $clerk = $this->userWithGrants(['staff']);

        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => $this->company->id,
            '--user' => $clerk->email,
            '--name' => 'Clerk laptop',
        ])
            ->expectsOutputToContain('staff_directory')
            ->expectsOutputToContain('general_ledger')
            ->assertExitCode(0);
    }

    /** Somebody with no grants at all is told the connector is empty, not broken. */
    public function test_a_connector_that_can_answer_nothing_says_so(): void
    {
        $nobody = $this->userWithGrants([]);

        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => $this->company->id,
            '--user' => $nobody->email,
            '--name' => 'Empty',
        ])
            ->expectsOutputToContain('will answer nothing')
            ->assertExitCode(0);
    }

    /**
     * Nobody knows a UUID.
     *
     * Issuing a connector used to begin with a trip to the database to fetch
     * one, which is a strange thing to ask of a command whose job is to be
     * quicker than that. The person already decides the answer when they belong
     * to one company, which is the ordinary case.
     */
    public function test_the_company_can_be_left_out_when_there_is_only_one(): void
    {
        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--user' => $this->owner->email,
            '--name' => 'Only company',
        ])
            ->expectsOutputToContain('Packrs Courier')
            ->assertExitCode(0);

        $this->assertSame(
            $this->company->id,
            McpConnection::where('name', 'Only company')->first()->company_id,
        );
    }

    /** And part of the name does where a UUID did. */
    public function test_the_company_can_be_named_instead_of_identified(): void
    {
        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => 'packrs',      // lower case, and only part of it
            '--user' => $this->owner->email,
            '--name' => 'By name',
        ])->assertExitCode(0);

        $this->assertSame(
            $this->company->id,
            McpConnection::where('name', 'By name')->first()->company_id,
        );
    }

    /**
     * Where the person's companies do not decide it, the choice is printed
     * rather than left to them to go and look up.
     */
    public function test_an_ambiguous_company_is_refused_with_the_list(): void
    {
        $second = Company::create([
            'name' => 'Packrs Logistics',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
        CompanyUser::create([
            'company_id' => $second->id, 'user_id' => $this->owner->id, 'role' => 'company_admin',
        ]);

        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => 'packrs',      // now matches both
            '--user' => $this->owner->email,
            '--name' => 'Ambiguous',
        ])
            ->expectsOutputToContain('Packrs Courier')
            ->expectsOutputToContain('Packrs Logistics')
            ->assertExitCode(1);

        $this->assertSame(0, McpConnection::where('name', 'Ambiguous')->count());
    }

    /** A name that matches nothing of theirs is refused, not guessed at. */
    public function test_a_company_that_is_not_theirs_is_refused(): void
    {
        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => 'Some Other Firm',
            '--user' => $this->owner->email,
            '--name' => 'Wrong company',
        ])->assertExitCode(1);

        $this->assertSame(0, McpConnection::where('name', 'Wrong company')->count());
    }

    /** Issuing grants nothing, so somebody outside the company is refused. */
    public function test_a_connector_is_refused_for_somebody_outside_the_company(): void
    {
        $outsider = User::create([
            'name' => 'Outsider', 'email' => 'mcp-outsider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);

        $this->artisan('mcp:connection', [
            'action' => 'issue',
            '--company' => $this->company->id,
            '--user' => $outsider->email,
            '--name' => 'Nope',
        ])
            ->expectsOutputToContain('access to no company')
            ->assertExitCode(1);

        $this->assertSame(0, McpConnection::where('user_id', $outsider->id)->count());
    }

    // ── The reasons themselves ──────────────────────────────────────────────

    /**
     * Each gate gives its own reason, because each is a different person's job.
     */
    public function test_each_gate_gives_its_own_reason(): void
    {
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        $registry = new ToolRegistry;
        $clerk = $this->userWithGrants(['staff']);

        // No module grant.
        $this->assertStringContainsString(
            'grant',
            $registry->find('pending_expense_vouchers')->deniedReason($clerk, $this->company->id),
        );

        // Module grant held, Spatie permission missing.
        $this->grant($clerk, ['general_ledger']);
        $this->assertStringContainsString(
            'reports.financial.view',
            $registry->find('trial_balance')->deniedReason($clerk, $this->company->id),
        );

        // Module switched off for the whole company.
        CompanyModule::where('company_id', $this->company->id)
            ->where('module_key', 'staff')
            ->update(['enabled' => false]);
        $this->assertStringContainsString(
            'switched off',
            $registry->find('staff_directory')->deniedReason($clerk, $this->company->id),
        );
    }

    /** Nothing to complain about reads as nothing, not as an empty string. */
    public function test_an_allowed_tool_has_no_reason(): void
    {
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);

        $this->assertNull(
            (new ToolRegistry)->find('trial_balance')
                ->deniedReason($this->owner, $this->company->id),
        );
    }

    // ── The operational reads ───────────────────────────────────────────────

    /**
     * Each new tool is gated as its own screen is, which is the whole contract:
     * a connector shows what its owner could open in the browser.
     */
    public function test_each_operational_tool_is_gated_as_its_screen_is(): void
    {
        $gates = [
            'income_entries' => 'income',
            'expense_entries' => 'expenses',
            'cod_position' => 'dms_sync',
            'hr_overview' => 'hr',
            'attendance_summary' => 'attendance',
            'daily_cash' => 'daily_cash',
            'advances_outstanding' => 'advances',
        ];

        $registry = new ToolRegistry;

        foreach ($gates as $tool => $module) {
            $this->assertSame($module, $registry->find($tool)?->module, $tool);
            $this->assertSame('view', $registry->find($tool)?->action, $tool);
        }
    }

    /** Held grants show the tool; withheld ones do not, per module. */
    public function test_the_operational_tools_follow_their_grants(): void
    {
        $clerk = $this->userWithGrants(['daily_cash']);
        $token = McpConnection::issue($this->company->id, $clerk->id, 'clerk')['token'];

        foreach (['daily_cash', 'hr', 'income', 'expenses', 'advances', 'attendance'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $names = $this->toolNames($token);

        $this->assertContains('daily_cash', $names);
        $this->assertNotContains('hr_overview', $names);
        $this->assertNotContains('income_entries', $names);
        $this->assertNotContains('advances_outstanding', $names);
    }

    /**
     * Daily cash takes one date, not a range.
     *
     * Its screen has no date range, so a tool that offered one would look like
     * it worked and answer about the wrong days — the parameter would simply
     * not be read. The same mistake was in the first draft of the income and
     * expense tools, which were passing `from`/`to` at a controller that
     * validates `start_date`/`end_date`.
     */
    public function test_daily_cash_asks_for_the_date_its_screen_takes(): void
    {
        $schema = (new ToolRegistry)->find('daily_cash')->inputSchema;

        $this->assertArrayHasKey('date', $schema['properties']);
        $this->assertArrayNotHasKey('from', $schema['properties']);
        $this->assertArrayNotHasKey('to', $schema['properties']);
    }

    /** And says so rather than guessing when the date is unreadable. */
    public function test_an_unreadable_daily_cash_date_is_refused(): void
    {
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'daily_cash'],
            ['enabled' => true],
        );
        $this->grant($this->owner, ['daily_cash']);

        $result = $this->rpc('tools/call', [
            'name' => 'daily_cash',
            'arguments' => ['date' => 'last Tuesday'],
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('YYYY-MM-DD', $result['content'][0]['text']);
    }

    /**
     * A tool that reuses a screen reuses its refusals, and they are already
     * written to be read by the person they concern — more use than "it
     * failed", which sends somebody to the logs for a thing the app would
     * have told them.
     */
    public function test_a_screens_own_refusal_is_relayed(): void
    {
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'attendance'],
            ['enabled' => true],
        );
        $this->grant($this->owner, ['attendance']);

        // The summary insists on a window; asking for none is its own refusal.
        $result = $this->rpc('tools/call', [
            'name' => 'attendance_summary',
            'arguments' => ['from' => '2026-03-01', 'to' => '2026-02-01'],
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertNotEmpty($result['content'][0]['text']);
    }

    /**
     * A tool that reuses a screen has to pass what the screen accepts.
     *
     * This is the test that was missing. Every controller these tools reuse
     * validates `per_page` as between 1 and 100, and the registry was asking
     * for 200 — which does not return 200, it fails the request. Four of the
     * seven new tools answered nothing but a validation error on every call,
     * and nothing in the suite called one to find out.
     */
    public function test_a_reused_screen_actually_answers(): void
    {
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'daily_cash'],
            ['enabled' => true],
        );
        $this->grant($this->owner, ['daily_cash']);

        $result = $this->rpc('tools/call', [
            'name' => 'daily_cash',
            'arguments' => ['date' => '2026-06-15'],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError'], $result['content'][0]['text'] ?? '');
    }

    /**
     * Two caps, because they are two limits.
     *
     * What a reused screen accepts as `per_page` is the app's business and is
     * `between:1,100`; how many rows a tool returns from its own query is
     * this registry's, and the voucher tools page by it. Collapsing them into
     * one number turned a page size of 200 into a per_page of 200 and made
     * main red — green on each pull request, broken once both were in.
     */
    public function test_the_screen_cap_is_one_a_screen_would_accept(): void
    {
        $this->assertLessThanOrEqual(100, ToolRegistry::SCREEN_PAGE_CAP);
    }

    /** And no controller is handed the other one. */
    public function test_no_reused_screen_is_asked_for_more_than_it_allows(): void
    {
        $source = file_get_contents(base_path('app/Mcp/ToolRegistry.php'));

        $this->assertStringNotContainsString(
            "'per_page' => self::ROW_CAP",
            $source,
            'a reused screen is being asked for the registry page size, which it will refuse',
        );
    }

    /**
     * "YYYY-MM-DD" has to mean it.
     *
     * Carbon::parse reads "last Tuesday", "now" and "+1 week" quite happily,
     * so a tool that promised a format and parsed loosely would answer about a
     * date nobody asked for rather than saying it could not.
     */
    public function test_a_date_that_is_not_a_date_is_refused(): void
    {
        foreach (['last Tuesday', 'now', '+1 week', '2026-13-45', '15/06/2026'] as $notADate) {
            $result = $this->rpc('tools/call', [
                'name' => 'pending_expense_vouchers',
                'arguments' => ['from' => $notADate, 'to' => '2026-06-30'],
            ])->assertOk()->json('result');

            $this->assertTrue($result['isError'], "\"{$notADate}\" was accepted as a date");
            $this->assertStringContainsString('YYYY-MM-DD', $result['content'][0]['text']);
        }
    }

    /** And a real one still is one. */
    public function test_a_real_date_is_still_accepted(): void
    {
        $result = $this->rpc('tools/call', [
            'name' => 'pending_expense_vouchers',
            'arguments' => ['from' => '2026-06-01', 'to' => '2026-06-30'],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError'], $result['content'][0]['text'] ?? '');
    }

    /** Still read-only, now that there are fifteen of them. */
    public function test_the_whole_set_is_still_read_only(): void
    {
        $tools = (new ToolRegistry)->all();

        $this->assertGreaterThanOrEqual(15, count($tools));

        foreach ($tools as $tool) {
            $this->assertSame('view', $tool->action, "{$tool->name} asks for more than view");
        }
    }

    /** @return array<string,mixed> the decoded payload of a successful call */
    private function callJson(string $name, array $arguments, ?string $token = null): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $token)
            ->assertOk()
            ->json('result');

        $this->assertFalse($result['isError'] ?? true, json_encode($result));

        return json_decode($result['content'][0]['text'], true);
    }
}

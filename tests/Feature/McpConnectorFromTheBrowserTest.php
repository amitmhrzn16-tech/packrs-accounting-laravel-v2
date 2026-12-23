<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\McpConnection;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Issuing a Claude connector from the browser.
 *
 * The artisan command assumed a shell. Plenty of the people who run these
 * books have a browser and a deploy pipeline and nothing else, which made the
 * one feature they had asked for the one they could not reach.
 *
 * The rule that makes a screen safe is the same one that made the connector
 * safe: it carries the access of the person it names and not one permission
 * more. So anybody may issue one for themselves, and the user comes from the
 * session — never from the request, which would be a way to mint a credential
 * that acts as somebody else.
 */
class McpConnectorFromTheBrowserTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private User $clerk;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Amit', 'email' => 'browser-admin@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['staff'], $this->admin,
        );

        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        CompanyModule::updateOrCreate(
            ['company_id' => $this->company->id, 'module_key' => 'staff'],
            ['enabled' => true],
        );
        CompanyUserModule::firstOrCreate([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id,
            'module_key' => 'staff', 'action' => 'view',
        ]);

        $this->clerk = User::create([
            'name' => 'Clerk', 'email' => 'browser-clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $this->clerk->id,
            'role' => 'accountant',
        ]);
    }

    // ── Issuing ─────────────────────────────────────────────────────────────

    public function test_issuing_returns_the_token_once_with_the_url(): void
    {
        $body = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop'])
            ->assertCreated()
            ->json();

        $this->assertStringStartsWith(McpConnection::PREFIX, $body['token']);
        // The company's own address: Claude adds one address only once.
        $this->assertSame(url('/api/mcp/'.Str::slug($this->company->name)), $body['url']);
        $this->assertSame('My laptop', $body['name']);
    }

    /** The name in the address is a label. The token alone says whose books. */
    public function test_a_companys_own_address_answers_like_the_shared_one(): void
    {
        $issued = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop'])->json();
        $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
        $ask = fn (string $url) => $this->withHeaders(['Authorization' => 'Bearer '.$issued['token']])->postJson($url, $list);

        $shared = $ask('/api/mcp')->assertOk()->json('result');
        $this->assertNotEmpty($shared);
        $this->assertSame($shared, $ask($issued['url'])->assertOk()->json('result'));
        $this->withHeaders(['Authorization' => 'Bearer wrong'])->postJson($issued['url'], $list)->assertStatus(401);
    }

    /** Only the hash is kept, so the token can never be read back out. */
    public function test_only_a_hash_is_stored(): void
    {
        $token = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop'])
            ->json('token');

        $row = McpConnection::first();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertNotSame($token, $row->token_hash);
    }

    /** And it is never served again, by any route. */
    public function test_the_token_is_not_in_the_list(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop']);

        $row = $this->actingAs($this->admin)
            ->getJson("{$this->base}/mcp-connections")
            ->assertOk()
            ->json('data.0');

        $this->assertArrayNotHasKey('token', $row);
        $this->assertArrayNotHasKey('token_hash', $row);
    }

    /**
     * The one thing this must not be: a way to mint a credential that acts as
     * somebody else. The user comes from the session, so a field naming another
     * person is simply not read.
     */
    public function test_a_connector_cannot_be_issued_for_anybody_else(): void
    {
        $this->actingAs($this->clerk)
            ->postJson("{$this->base}/mcp-connections", [
                'name' => 'Sneaky',
                'user_id' => $this->admin->id,
                'user' => $this->admin->email,
            ])
            ->assertCreated();

        $this->assertSame($this->clerk->id, McpConnection::first()->user_id);
    }

    /** A connector carries only its holder's access, so an ordinary user may have one. */
    public function test_an_ordinary_user_may_issue_one_for_themselves(): void
    {
        $this->actingAs($this->clerk)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'Clerk laptop'])
            ->assertCreated();

        $this->assertSame($this->clerk->id, McpConnection::first()->user_id);
    }

    public function test_a_name_is_required(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    /** Somebody with no access to the company cannot reach it at all. */
    public function test_an_outsider_is_refused(): void
    {
        $outsider = User::create([
            'name' => 'Outsider', 'email' => 'browser-outsider@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);

        $this->actingAs($outsider)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'Nope'])
            ->assertForbidden();

        $this->assertSame(0, McpConnection::count());
    }

    /**
     * What it will actually answer, at the moment of issuing — because a
     * connector without the grants is empty, and from Claude's end empty is
     * indistinguishable from broken.
     */
    public function test_issuing_reports_which_tools_it_can_answer(): void
    {
        $body = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop'])
            ->assertCreated()
            ->json();

        $byName = collect($body['tools'])->keyBy('name');

        $this->assertTrue($byName['staff_directory']['allowed']);
        $this->assertNull($byName['staff_directory']['reason']);

        // No general_ledger grant, so the books are shut — and it says why.
        $this->assertFalse($byName['trial_balance']['allowed']);
        $this->assertNotEmpty($byName['trial_balance']['reason']);

        $this->assertSame(
            collect($body['tools'])->where('allowed', true)->count(),
            $body['allowed_count'],
        );
    }

    // ── Seeing and revoking ─────────────────────────────────────────────────

    public function test_you_see_your_own_and_not_other_peoples(): void
    {
        McpConnection::issue($this->company->id, $this->admin->id, 'Admin laptop');
        McpConnection::issue($this->company->id, $this->clerk->id, 'Clerk laptop');

        $body = $this->actingAs($this->clerk)
            ->getJson("{$this->base}/mcp-connections")
            ->assertOk()
            ->json();

        $this->assertFalse($body['sees_everyone']);
        $this->assertSame(['Clerk laptop'], array_column($body['data'], 'name'));
    }

    /**
     * A company admin sees everybody's. These are long-lived bearer tokens on
     * their books — unlike a session they do not expire and do not stop at
     * 2FA — so somebody has to be able to see the list.
     */
    public function test_a_company_admin_sees_everybodys(): void
    {
        McpConnection::issue($this->company->id, $this->admin->id, 'Admin laptop');
        McpConnection::issue($this->company->id, $this->clerk->id, 'Clerk laptop');

        $body = $this->actingAs($this->admin)
            ->getJson("{$this->base}/mcp-connections")
            ->assertOk()
            ->json();

        $this->assertTrue($body['sees_everyone']);
        $this->assertCount(2, $body['data']);
        $this->assertContains('Clerk', array_column($body['data'], 'owner'));
    }

    public function test_you_can_revoke_your_own(): void
    {
        $id = McpConnection::issue($this->company->id, $this->clerk->id, 'Clerk laptop')['connection']->id;

        $this->actingAs($this->clerk)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertOk();

        $this->assertFalse(McpConnection::find($id)->is_active);
    }

    /**
     * Somebody else's is not yours to end, and the refusal is a 404 rather
     * than a 403 so a stranger's connector is not something you can confirm
     * the existence of.
     */
    public function test_you_cannot_revoke_somebody_elses(): void
    {
        $id = McpConnection::issue($this->company->id, $this->admin->id, 'Admin laptop')['connection']->id;

        $this->actingAs($this->clerk)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertNotFound();

        $this->assertTrue(McpConnection::find($id)->is_active);
    }

    public function test_a_company_admin_can_revoke_anybodys(): void
    {
        $id = McpConnection::issue($this->company->id, $this->clerk->id, 'Clerk laptop')['connection']->id;

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertOk();

        $this->assertFalse(McpConnection::find($id)->is_active);
    }

    /**
     * A viewer may hold one too, and may end it.
     *
     * The role cap stops a lesser role writing the COMPANY's data, and it was
     * refusing this: an accountant could not revoke their own token because
     * DELETE reads as a delete. Backwards. A connector carries only the
     * caller's own access, so issuing one writes nothing of the company's —
     * and ending your own credential is not a thing to need an admin for,
     * least of all in a hurry.
     */
    public function test_a_viewer_may_issue_and_revoke_their_own(): void
    {
        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'browser-viewer@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $viewer->id, 'role' => 'viewer',
        ]);

        $id = $this->actingAs($viewer)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'Viewer laptop'])
            ->assertCreated()
            ->json('id');

        $this->actingAs($viewer)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertOk();

        $this->assertFalse(McpConnection::find($id)->is_active);
    }

    /** Revoking keeps the row, so the list still shows it and when it was used. */
    public function test_revoking_keeps_the_record(): void
    {
        $id = McpConnection::issue($this->company->id, $this->clerk->id, 'Clerk laptop')['connection']->id;

        $this->actingAs($this->clerk)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertOk();

        $row = $this->actingAs($this->clerk)
            ->getJson("{$this->base}/mcp-connections")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('Clerk laptop', $row['name']);
        $this->assertFalse($row['is_active']);
    }

    /** Another company's connector is not reachable through this one's URL. */
    public function test_another_companys_connector_is_not_reachable(): void
    {
        $other = Company::create([
            'name' => 'Kumari Express',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $id = McpConnection::issue($other->id, $this->admin->id, 'Elsewhere')['connection']->id;

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections/{$id}/revoke")
            ->assertNotFound();

        $this->assertTrue(McpConnection::find($id)->is_active);
    }

    /** A revoked connector really is refused by the endpoint it was for. */
    public function test_a_revoked_connector_no_longer_opens_the_endpoint(): void
    {
        $issued = $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections", ['name' => 'My laptop'])
            ->json();

        $call = fn () => $this->withHeaders(['Authorization' => 'Bearer '.$issued['token']])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);

        $call()->assertOk();

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/mcp-connections/{$issued['id']}/revoke")
            ->assertOk();

        $call()->assertStatus(401);
    }
}

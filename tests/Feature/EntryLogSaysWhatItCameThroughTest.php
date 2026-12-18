<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\McpConnection;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The entry log says who did a thing, and now through what.
 *
 * It has never needed to, because there has only ever been one way in: a
 * person at the screen. A Claude connector is a second, and it acts as the
 * person who issued it — correctly, because it carries their access and not
 * one permission more. The cost of that correctness is that an action taken
 * through it looks, in the log, exactly like one taken by hand.
 *
 * "Did I approve this, or did something approve it as me?" is the question to
 * be able to answer before a connector is ever allowed to write. So the
 * channel is recorded now, while the connector is still read-only and nothing
 * can yet depend on the answer being wrong.
 */
class EntryLogSaysWhatItCameThroughTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Amit', 'email' => 'entrylog-via@example.test',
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
        // `payroll` as well as `staff`: the staff routes live inside a
        // `module:payroll` group, so without it they answer 404 — a disabled
        // module is deliberately indistinguishable from one never built.
        foreach (['payroll', 'staff'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        foreach (['view', 'add', 'edit'] as $action) {
            CompanyUserModule::firstOrCreate([
                'company_id' => $this->company->id, 'user_id' => $this->admin->id,
                'module_key' => 'staff', 'action' => $action,
            ]);
        }
    }

    private function latestLog(): ?EntryLog
    {
        return EntryLog::where('company_id', $this->company->id)
            ->orderByDesc('created_at')
            ->first();
    }

    // ── A person at the screen ──────────────────────────────────────────────

    /**
     * Every row written before connectors existed has no channel, and an
     * ordinary request must keep writing them that way. A log that started
     * saying something new about history that did not change would be its own
     * kind of wrong.
     */
    public function test_a_person_at_the_screen_leaves_no_channel(): void
    {
        $this->actingAs($this->admin)
            ->postJson("{$this->base}/staff", ['name' => 'Ram Bahadur', 'position' => 'rider'])
            ->assertCreated();

        $log = $this->latestLog();

        $this->assertNotNull($log);
        $this->assertNull($log->via);
        $this->assertNull($log->via_name);
        $this->assertSame('Amit', $log->performed_by_name);
        $this->assertSame('user', $log->performed_by_type);
    }

    // ── Through a connector ─────────────────────────────────────────────────

    /**
     * The middleware puts the connector on the request; the log reads it from
     * there rather than having a channel threaded through every model save to
     * reach one field.
     */
    private function asConnector(McpConnection $connection, callable $work): void
    {
        $request = Request::create('/api/mcp', 'POST');
        $request->attributes->set('mcp_connection', $connection);
        $request->setUserResolver(fn () => $this->admin);

        app()->instance('request', $request);
        $this->actingAs($this->admin);

        try {
            $work();
        } finally {
            app()->forgetInstance('request');
        }
    }

    public function test_an_action_through_a_connector_names_it(): void
    {
        $connection = McpConnection::issue(
            $this->company->id, $this->admin->id, 'Amit laptop',
        )['connection'];

        $this->asConnector($connection, function () {
            Staff::create([
                'company_id' => $this->company->id, 'name' => 'Sita Rai',
                'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
            ]);
        });

        $log = $this->latestLog();

        $this->assertSame('mcp', $log->via);
        $this->assertSame('Amit laptop', $log->via_name);
        // Still theirs. The connector carries their access, so the action is
        // the person's — the channel says how, not instead of who.
        $this->assertSame('Amit', $log->performed_by_name);
        $this->assertSame($this->admin->id, $log->performed_by);
    }

    /** A revoked connector can still be traced to what it did. */
    public function test_the_connector_is_named_so_it_can_be_traced_later(): void
    {
        $connection = McpConnection::issue(
            $this->company->id, $this->admin->id, 'Laptop that went missing',
        )['connection'];

        $this->asConnector($connection, function () {
            Staff::create([
                'company_id' => $this->company->id, 'name' => 'Sita Rai',
                'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
            ]);
        });

        $connection->update(['is_active' => false]);

        $this->assertSame(
            'Laptop that went missing',
            EntryLog::where('via', 'mcp')->first()->via_name,
        );
    }

    /** Everything done through any connector is findable in one query. */
    public function test_everything_through_a_connector_can_be_listed(): void
    {
        $connection = McpConnection::issue(
            $this->company->id, $this->admin->id, 'Amit laptop',
        )['connection'];

        $this->actingAs($this->admin)
            ->postJson("{$this->base}/staff", ['name' => 'By hand', 'position' => 'rider'])
            ->assertCreated();

        $this->asConnector($connection, function () {
            Staff::create([
                'company_id' => $this->company->id, 'name' => 'Through Claude',
                'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
            ]);
        });

        $viaConnector = EntryLog::where('company_id', $this->company->id)
            ->whereNotNull('via')
            ->get();

        $this->assertCount(1, $viaConnector);
        $this->assertSame('mcp', $viaConnector->first()->via);
    }

    // ── Where there is no request at all ────────────────────────────────────

    /**
     * A console command, a queued job, a seeder: nothing to read, and the
     * honest answer is that nobody came through a connector. It must not throw
     * — the log is wrapped in a catch that would swallow it, and a channel
     * lookup silently killing every log line is the kind of fault that is
     * found months later.
     */
    public function test_outside_a_request_there_is_simply_no_channel(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Seeded',
            'position' => 'rider', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        $log = $this->latestLog();

        $this->assertNotNull($log, 'the log line was written at all');
        $this->assertSame((string) $staff->id, $log->entry_id);
        $this->assertNull($log->via);
    }
}

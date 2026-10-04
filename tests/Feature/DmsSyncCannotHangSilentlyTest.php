<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DmsSyncConfig;
use App\Models\DmsSyncLog;
use App\Models\User;
use App\Services\Dms\DmsSyncService;
use App\Services\Dms\ScrapingDmsClient;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * A sync that is killed from outside PHP still accounts for itself.
 *
 * Reported as simply unable to sync DMS. The previous round made a *failed*
 * sync say why, and that was only half of it, because the worst case never
 * reaches the failure path at all.
 *
 * DmsSyncLog's status is written twice — `running` before the fetch, then
 * `completed` or `failed` after it — and both writes, including the one in the
 * `catch`, are inside the same PHP request. Nothing bounded how long the scrape
 * could take: MAX_PAGES bounds the number of requests, not their duration, and
 * three searches of up to fifty pages each, every page allowed sixty seconds,
 * is a fetch that can run for hours (vendor discovery looks back thirty days
 * through the same loop). So the web server's own time limit arrived first,
 * killed the request from outside PHP, and neither write ran.
 *
 * What was left was a row saying `running`, with no counts and no reason, for
 * ever — and a page rendering it as a sync in progress. "Unable to sync, and
 * nothing says why" is exactly what that looks like from the outside.
 *
 * Two halves, both tested here:
 *   the scrape now stops itself before the server can, and fails with a reason;
 *   and a run abandoned anyway is closed out by the next sync rather than
 *   claiming to still be working.
 */
class DmsSyncCannotHangSilentlyTest extends TestCase
{
    use RefreshDatabase;

    private DmsSyncConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $admin = User::create([
            'name' => 'Admin', 'email' => 'dms-hang@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $admin->id,
        ]);

        $this->config = DmsSyncConfig::create([
            'company_id' => $company->id,
            'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'packrs',
            'dms_password' => 's3cret',
            'branch_id' => '1',
            'branch_name' => 'Head Office',
            'sync_enabled' => true,
        ]);
    }

    // ── The run that was cut off ────────────────────────────────────────────

    private function runningLog(\DateTimeInterface|string $startedAt): DmsSyncLog
    {
        return DmsSyncLog::create([
            'config_id' => $this->config->id,
            'sync_type' => 'manual',
            'status' => 'running',
            'sync_date' => '2026-09-10',
            'started_at' => $startedAt,
        ]);
    }

    /**
     * Drive a sync without touching the network: the client is irrelevant to
     * what closeAbandonedRuns does, and a fake that fails is enough to prove
     * the old row is closed on the way in rather than by the new row's result.
     */
    private function runSync(): DmsSyncLog
    {
        Http::fake(['*' => Http::response('<html>nope</html>', 500)]);

        return app(DmsSyncService::class)->sync($this->config, '2026-09-11', 'manual');
    }

    public function test_a_run_abandoned_hours_ago_is_closed_by_the_next_sync(): void
    {
        $stale = $this->runningLog(now()->subHours(3));

        $this->runSync();

        $stale->refresh();
        $this->assertSame('failed', $stale->status);
        $this->assertNotNull($stale->completed_at);
        $this->assertStringContainsString('never finished', (string) $stale->error_message);
    }

    /**
     * The reason has to be actionable, because the row cannot carry the real
     * one: whatever ended the request did so where nothing could write it down.
     */
    public function test_the_closing_message_says_what_to_do_about_it(): void
    {
        $stale = $this->runningLog(now()->subHours(3));

        $this->runSync();

        $why = (string) $stale->refresh()->error_message;
        $this->assertStringContainsString('cut off from outside PHP', $why);
        $this->assertStringContainsString('narrower date range', $why);
    }

    /**
     * A sync genuinely in flight is left alone.
     *
     * The scheduler runs hourly and a manual sync can be pressed while one is
     * working; marking a live run `failed` would invent a failure and, worse,
     * mean the page reported one.
     */
    public function test_a_sync_that_only_just_started_is_left_alone(): void
    {
        $fresh = $this->runningLog(now()->subMinute());

        $this->runSync();

        $this->assertSame('running', $fresh->refresh()->status);
        $this->assertNull($fresh->completed_at);
    }

    /** Right up to the cutoff it is still a run, not a corpse. */
    public function test_a_run_inside_the_cutoff_is_left_alone(): void
    {
        $fresh = $this->runningLog(now()->subMinutes(29));

        $this->runSync();

        $this->assertSame('running', $fresh->refresh()->status);
    }

    /** Another connection's abandoned run is not this sync's to close. */
    public function test_only_this_connections_runs_are_closed(): void
    {
        // dms_sync_configs is one per company, so a second connection means a
        // second company.
        $otherCompany = Company::create([
            'name' => 'Kumari Express',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => User::value('id'),
        ]);

        $other = DmsSyncConfig::create([
            'company_id' => $otherCompany->id,
            'dms_base_url' => 'https://other.example.test',
            'dms_username' => 'other',
            'dms_password' => 's3cret',
            'sync_enabled' => true,
        ]);

        $theirs = DmsSyncLog::create([
            'config_id' => $other->id,
            'sync_type' => 'manual',
            'status' => 'running',
            'sync_date' => '2026-09-10',
            'started_at' => now()->subHours(3),
        ]);

        $this->runSync();

        $this->assertSame('running', $theirs->refresh()->status);
    }

    /** A finished run keeps its own verdict and its own counts. */
    public function test_finished_runs_are_not_rewritten(): void
    {
        $done = DmsSyncLog::create([
            'config_id' => $this->config->id,
            'sync_type' => 'scheduled',
            'status' => 'completed',
            'sync_date' => '2026-09-01',
            'package_count' => 42,
            'started_at' => now()->subDays(3),
            'completed_at' => now()->subDays(3)->addMinute(),
        ]);

        $this->runSync();

        $done->refresh();
        $this->assertSame('completed', $done->status);
        $this->assertSame(42, (int) $done->package_count);
        $this->assertNull($done->error_message);
    }

    /** The sync being closed out does not stop the new one being recorded. */
    public function test_the_new_run_is_still_logged(): void
    {
        $this->runningLog(now()->subHours(3));

        $log = $this->runSync();

        $this->assertSame('failed', $log->status);
        $this->assertSame('2026-09-11', $log->sync_date->toDateString());
        $this->assertSame(2, DmsSyncLog::where('config_id', $this->config->id)->count());
    }

    // ── The scrape that stops itself ────────────────────────────────────────

    private function loginPage(): string
    {
        return '<html><body><form action="/dmsadmin/account/userLogin" method="post">'
            .'<input name="username" type="text"><input type="password" name="password">'
            .'<input type="hidden" name="csrf_test_name" value="abc123token">'
            .'</form></body></html>';
    }

    /**
     * A full page, so the paging loop has no reason to stop on its own.
     *
     * The loop breaks when a page comes back with fewer rows than it asked for,
     * so a short page would end the search before the clock ever mattered. This
     * is the shape that used to run until the web server killed it.
     */
    private function fullPackagesPage(): string
    {
        $body = '';
        for ($i = 0; $i < 100; $i++) {
            $body .= '<tr><td></td><td>1</td><td>HO</td><td>PKG'.$i.'</td><td>Shop</td>'
                .'<td>Cust</td><td>98000</td><td>Addr</td><td>2026/09/10</td><td>1,000</td>'
                .'<td>Inside Valley</td><td>2026/09/10</td><td>Ram</td><td>Delivered</td>'
                .'<td></td></tr>';
        }

        return '<html><body><table><thead><tr>'
            .'<th></th><th>S.N.</th><th>Branch</th><th>Package Number</th><th>Vendor Name</th>'
            .'<th>Customer Name</th><th>Mobile No.</th><th>Street Address</th><th>Created Date</th>'
            .'<th>Package Amount</th><th>Package Type</th><th>Delivery Date</th>'
            .'<th>Rider/Courier</th><th>Status</th><th>Actions</th></tr></thead>'
            .'<tbody>'.$body.'</tbody></table></body></html>';
    }

    public function test_a_scrape_that_outlasts_its_budget_stops_and_says_so(): void
    {
        // One second, and a panel that takes longer than that per page. The
        // live fault is the same shape with bigger numbers.
        config(['services.dms.scrape_budget_seconds' => 1]);

        $login = $this->loginPage();
        $page = $this->fullPackagesPage();

        Http::fake(function ($request) use ($login, $page) {
            if (str_contains($request->url(), '/dmsadmin/login')) {
                return Http::response($login, 200);
            }
            if (str_contains($request->url(), 'userLogin')) {
                return Http::response('<html><body>Dashboard</body></html>', 200);
            }

            usleep(600_000);

            return Http::response($page, 200);
        });

        try {
            app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-09-10', '2026-09-10');
            $this->fail('The scrape ran past its budget without stopping.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ran out of time', $e->getMessage());
            // Actionable, and it names where it got to rather than only that it
            // gave up: a budget blown on page 4 of the pending search says the
            // range is too wide, which "it timed out" does not.
            $this->assertStringContainsString('page', $e->getMessage());
            $this->assertStringContainsString('DMS_SCRAPE_BUDGET_SECONDS', $e->getMessage());
            $this->assertStringContainsString('narrower date range', $e->getMessage());
        }
    }

    /**
     * And the sync records it, which is the whole point of stopping early: the
     * failure lands on the log where the page can read it, instead of the
     * request dying with the row still saying `running`.
     */
    public function test_the_sync_records_the_timeout_instead_of_being_killed(): void
    {
        config(['services.dms.scrape_budget_seconds' => 1]);

        $login = $this->loginPage();
        $page = $this->fullPackagesPage();

        Http::fake(function ($request) use ($login, $page) {
            if (str_contains($request->url(), '/dmsadmin/login')) {
                return Http::response($login, 200);
            }
            if (str_contains($request->url(), 'userLogin')) {
                return Http::response('<html><body>Dashboard</body></html>', 200);
            }

            usleep(600_000);

            return Http::response($page, 200);
        });

        $log = app(DmsSyncService::class)->sync($this->config, '2026-09-10', 'manual');

        $this->assertSame('failed', $log->status);
        $this->assertNotNull($log->completed_at);
        $this->assertStringContainsString('ran out of time', (string) $log->error_message);
    }

    /**
     * A generous budget is not a budget that fires.
     *
     * A limit that tripped on an ordinary sync would be a worse bug than the
     * one it fixes — every run failing on a clock nobody asked for.
     */
    public function test_an_ordinary_sync_is_not_cut_short(): void
    {
        config(['services.dms.scrape_budget_seconds' => 120]);

        $login = $this->loginPage();

        Http::fake(function ($request) use ($login) {
            if (str_contains($request->url(), '/dmsadmin/login')) {
                return Http::response($login, 200);
            }
            if (str_contains($request->url(), 'userLogin')) {
                return Http::response('<html><body>Dashboard</body></html>', 200);
            }

            return Http::response($this->shortPackagesPage(), 200);
        });

        $log = app(DmsSyncService::class)->sync($this->config, '2026-09-10', 'manual');

        $this->assertSame('completed', $log->status, (string) $log->error_message);
    }

    /** One delivered row — a short page, so the paging loop ends normally. */
    private function shortPackagesPage(): string
    {
        return '<html><body><table><thead><tr>'
            .'<th></th><th>S.N.</th><th>Branch</th><th>Package Number</th><th>Vendor Name</th>'
            .'<th>Customer Name</th><th>Mobile No.</th><th>Street Address</th><th>Created Date</th>'
            .'<th>Package Amount</th><th>Package Type</th><th>Delivery Date</th>'
            .'<th>Rider/Courier</th><th>Status</th><th>Actions</th></tr></thead><tbody>'
            .'<tr><td></td><td>1</td><td>HO</td><td>PKG1</td><td>Shop</td><td>Cust</td>'
            .'<td>98000</td><td>Addr</td><td>2026/09/10</td><td>1,000</td><td>Inside Valley</td>'
            .'<td>2026/09/10</td><td>Ram</td><td>Delivered</td><td></td></tr>'
            .'</tbody></table></body></html>';
    }

    /**
     * A budget already gone before any page is a recorded failure, not a hang.
     *
     * No page is exempt from the clock, deliberately: three searches each
     * allowed one free page would be three read timeouts past the deadline. So
     * the interesting property is not that something was fetched — it is that
     * the run ends inside PHP, with a reason on its log, rather than being
     * killed from outside it and leaving the row saying `running` for ever.
     * That silent row is the bug this whole file is about.
     */
    public function test_a_budget_spent_before_the_first_page_still_ends_on_the_log(): void
    {
        config(['services.dms.scrape_budget_seconds' => 1]);

        $login = $this->loginPage();

        Http::fake(function ($request) use ($login) {
            if (str_contains($request->url(), '/dmsadmin/login')) {
                usleep(1_200_000);   // the budget is gone before any page is asked for

                return Http::response($login, 200);
            }
            if (str_contains($request->url(), 'userLogin')) {
                return Http::response('<html><body>Dashboard</body></html>', 200);
            }

            return Http::response($this->shortPackagesPage(), 200);
        });

        $log = app(DmsSyncService::class)->sync($this->config, '2026-09-10', 'manual');

        $this->assertSame('failed', $log->status);
        $this->assertNotNull($log->completed_at);
        $this->assertStringContainsString('ran out of time', (string) $log->error_message);
    }

    /**
     * And it never returns half an answer.
     *
     * The delivered search runs first. A fetch that kept its delivered rows and
     * gave up before the pending ones would book the parcels still carrying
     * uncollected COD as nothing at all — a vendor's position understated by
     * exactly the money still in flight. Failing is the only safe outcome.
     */
    public function test_a_scrape_cut_short_returns_nothing_rather_than_the_first_bucket(): void
    {
        config(['services.dms.scrape_budget_seconds' => 1]);

        $login = $this->loginPage();

        Http::fake(function ($request) use ($login) {
            if (str_contains($request->url(), '/dmsadmin/login')) {
                usleep(1_200_000);

                return Http::response($login, 200);
            }
            if (str_contains($request->url(), 'userLogin')) {
                return Http::response('<html><body>Dashboard</body></html>', 200);
            }

            return Http::response($this->shortPackagesPage(), 200);
        });

        $this->expectException(RuntimeException::class);
        app(ScrapingDmsClient::class)->fetchPackages($this->config, '2026-09-10', '2026-09-10');
    }
}

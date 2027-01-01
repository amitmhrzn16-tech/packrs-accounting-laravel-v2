<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DeliveryArea;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\CompanyFeature;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Pages that borrowed another module's grant and now have one of their own. */
class PageGrantsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->user('owner', 'super_admin');
        $this->company = Company::create([
            'name' => 'Packrs Courier', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'timezone' => 'Asia/Kathmandu', 'created_by_id' => $this->owner->id,
        ]);
        $this->url = "/api/companies/{$this->company->id}";
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', ['banking', 'payroll'], $this->owner);
    }

    private function user(string $name, string $role = 'user'): User
    {
        return User::create([
            'name' => $name, 'email' => "{$name}@example.test", 'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    /** @param array<string, list<string>> $grants */
    private function member(string $name, array $grants, string $role = 'company_admin'): User
    {
        $user = $this->user($name);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role' => $role]);
        foreach ($grants as $module => $actions) {
            foreach ($actions as $action) {
                CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'module_key' => $module, 'action' => $action]);
            }
        }

        return $user;
    }

    /** What each page reads when it opens, and one thing it changes, with the action that takes. */
    public static function pages(): array
    {
        return [
            'online_orders' => ['online_orders', ['/online-orders'], ['PUT', '/online-orders/settings', 'edit']],
            'money_check' => ['money_check', ['/money-check'], ['PUT', '/money-check/settings', 'edit']],
            'hr_analytics' => ['hr_analytics', ['/hr/analytics'], null],
            'hr_onboarding' => ['hr_onboarding', ['/hr/onboarding', '/hr/onboarding/forms'], ['POST', '/hr/onboarding/hiring-links', 'add']],
            'live_locations' => ['live_locations', ['/live-locations'], null],
            'fingerprint_punches' => ['fingerprint_punches', ['/biometric/devices', '/biometric/users', '/biometric/punches', '/staff/options'], ['POST', '/biometric/devices', 'approve']],
            'delivery_areas' => ['delivery_areas', ['/delivery-areas', '/delivery-areas/year', '/delivery-areas/riders'], ['POST', '/delivery-areas', 'edit']],
            'busy_days' => ['busy_days', ['/parcel-forecast', '/parcel-forecast/hours'], ['PUT', '/parcel-forecast', 'edit']],
            'parcel_sorting' => ['parcel_sorting', ['/parcel-sorting'], ['PUT', '/parcel-sorting/settings', 'edit']],
            'pickups' => ['pickups', ['/pickups', '/pickups/setup'], ['PUT', '/pickups/settings', 'edit']],
            'whatsapp_labels' => ['whatsapp_labels', ['/label-entry'], ['PUT', '/label-entry/settings', 'edit']],
            'new_vendors' => ['new_vendors', ['/new-vendors'], ['PUT', '/new-vendors/settings', 'edit']],
            'dms_cod_report' => ['dms_cod_report', ['/dms-sync/cod-report', '/dms-sync/vendors'], ['POST', '/dms-sync/cod-report/refresh', 'edit']],
            'rider_cod_check' => ['rider_cod_check', ['/dms-sync/rider-settlements', '/dms-sync/rider-assignments'], ['PUT', '/dms-sync/collection-match', 'edit']],
            'vendor_rebates' => ['vendor_rebates', ['/vendor-rebates'], ['PUT', '/vendor-rebates/amounts', 'edit']],
        ];
    }

    public function test_every_page_is_tried_here(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(CompanyFeature::PAGES), array_keys(self::pages()));
        $this->assertSame([], array_diff(array_keys(CompanyFeature::PAGES), CompanyFeature::GRANTABLE));
    }

    #[DataProvider('pages')]
    public function test_the_page_opens_with_its_own_grant_and_with_nothing_else(string $page, array $reads, ?array $change): void
    {
        $query = '?from=2026-12-01&to=2026-12-02&date=2026-12-01';
        $others = array_diff(CompanyFeature::GRANTABLE, [$page]);

        Sanctum::actingAs($this->member('given', [$page => ['view']]));
        foreach ($reads as $path) {
            $this->getJson($this->url.$path.$query)->assertOk();
        }
        $this->assertSame([$page, 'dashboard', 'settings'], $this->shown());
        if ($change) {
            $this->json($change[0], $this->url.$change[1], [])->assertForbidden();
        }

        // Every other grant there is, the old borrowed one included.
        Sanctum::actingAs($this->member('without', array_fill_keys($others, CompanyFeature::ACTIONS)));
        $this->getJson($this->url.$reads[0].$query)->assertStatus($page === 'delivery_areas' ? 200 : 403);
        if ($page === 'delivery_areas') {
            // The staff form lists the areas too. The page itself stays shut.
            $this->getJson("{$this->url}/delivery-areas/year")->assertForbidden();
            $this->getJson("{$this->url}/delivery-areas/riders")->assertForbidden();
        }
        $this->assertNotContains($page, $this->shown());

        if ($change) {
            // Past the gate: whatever it answers to an empty form, it is not a refusal.
            Sanctum::actingAs($this->member('changes', [$page => ['view', $change[2]]]));
            $this->assertNotSame('You do not have permission to '.$change[2]." in the {$page} module.",
                $this->json($change[0], $this->url.$change[1], [])->json('message'));
        }
    }

    /** The modules /my-features gives, which is what the menu is drawn from. */
    private function shown(): array
    {
        return array_values(array_diff(array_keys($this->getJson("{$this->url}/my-features")->assertOk()->json('modules')), CompanyModule::ADMIN_MODULES));
    }

    #[DataProvider('pages')]
    public function test_switching_the_module_off_still_takes_its_pages_away(string $page, array $reads): void
    {
        $under = CompanyFeature::PAGES[$page]['under'];
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $under], ['enabled' => false]);
        if ($page === 'delivery_areas') {
            $reads = ['/delivery-areas/year'];
        }

        foreach ([$this->owner, $this->member('given', [$page => ['view']])] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($this->url.$reads[0])->assertNotFound();
            $this->assertNotContains($page, $this->shown());
        }
    }

    public function test_the_permissions_screen_offers_and_saves_them(): void
    {
        $clerk = $this->member('clerk', []);
        Sanctum::actingAs($this->owner);

        $this->getJson("{$this->url}/company-users")->assertOk()
            ->assertJsonPath('module_pages.pickups', ['under' => 'dms_sync', 'actions' => ['view', 'edit']])
            ->assertJsonPath('module_labels.whatsapp_labels', 'WhatsApp Labels');

        // Delete means nothing on Pickups, so it is not kept.
        $this->putJson("{$this->url}/company-users/{$clerk->id}", [
            'role' => 'company_admin', 'modules' => ['pickups' => ['view', 'edit', 'delete'], 'live_locations' => ['view']],
        ])->assertOk();
        $this->assertSame(['live_locations.view', 'pickups.edit', 'pickups.view'], $this->grantsOf($clerk));

        // A viewer is given view, whatever was ticked.
        $this->putJson("{$this->url}/company-users/{$clerk->id}", ['role' => 'viewer', 'modules' => ['pickups' => ['view', 'edit']]])->assertOk();
        $this->assertSame(['pickups.view'], $this->grantsOf($clerk));
    }

    private function grantsOf(User $user): array
    {
        return CompanyUserModule::where('user_id', $user->id)->get()
            ->map(fn ($g) => "{$g->module_key}.{$g->action}")->sort()->values()->all();
    }

    /** Going live: whoever could open a page still can, and nobody else. */
    public function test_people_keep_exactly_the_pages_they_had(): void
    {
        $dispatcher = $this->member('dispatcher', ['dms_sync' => ['view', 'edit', 'delete']], 'accountant');
        $looker = $this->member('looker', ['dms_sync' => ['view'], 'attendance' => ['view']], 'viewer');
        $hr = $this->member('hr', ['staff' => ['view', 'add'], 'hr' => ['view']], 'hr_manager');
        $cashier = $this->member('cashier', ['daily_cash' => ['view', 'add']], 'accountant');

        $migration = require database_path('migrations/2026_12_29_000100_give_new_pages_their_own_grants.php');
        $migration->up();
        $migration->up(); // twice changes nothing more

        $dms = ['busy_days', 'dms_cod_report', 'new_vendors', 'parcel_sorting', 'pickups', 'rider_cod_check', 'whatsapp_labels'];
        $new = fn (User $u) => array_values(array_filter($this->grantsOf($u), fn ($g) => isset(CompanyFeature::PAGES[explode('.', $g)[0]])));
        $each = fn (array $pages, array $actions) => collect($pages)->crossJoin($actions)->map(fn ($x) => implode('.', $x))->sort()->values()->all();

        $this->assertSame($each($dms, ['view', 'edit']), $new($dispatcher));
        $this->assertSame($each([...$dms, 'live_locations', 'fingerprint_punches'], ['view']), $new($looker));
        $this->assertSame(['delivery_areas.view', 'hr_analytics.view', 'hr_onboarding.add', 'hr_onboarding.view'], $new($hr));
        $this->assertSame([], $new($cashier));
        $this->assertContains('dms_sync.delete', $this->grantsOf($dispatcher), 'What they had is left as it was.');

        $migration->down();
        $this->assertSame([], $new($dispatcher));
        $this->assertCount(3, $this->grantsOf($dispatcher));
    }

    /** The migration writes its list out. It has to be the one the app goes by. */
    public function test_the_migration_and_the_app_agree(): void
    {
        $migration = require database_path('migrations/2026_12_29_000100_give_new_pages_their_own_grants.php');
        $pages = (new \ReflectionClass($migration))->getConstant('PAGES');

        // Made later, so nobody held an older grant for it.
        $since = ['vendor_rebates' => true];
        $this->assertSame(array_map(fn ($p) => [$p['under'], $p['actions']], array_diff_key(CompanyFeature::PAGES, $since)), $pages);
    }

    public function test_delivery_areas_gives_names_and_areas_and_nothing_else_about_staff(): void
    {
        $asha = Staff::create(['company_id' => $this->company->id, 'name' => 'Asha', 'position' => 'Rider', 'is_active' => true,
            'is_relief_rider' => true, 'phone' => '9800000000', 'salary' => 25000, 'created_by' => $this->owner->id]);
        $office = Staff::create(['company_id' => $this->company->id, 'name' => 'Office', 'position' => 'Accountant', 'is_active' => true, 'created_by' => $this->owner->id]);
        $area = DeliveryArea::create(['company_id' => $this->company->id, 'name' => 'Tokha', 'places' => []]);

        Sanctum::actingAs($this->member('areas', ['delivery_areas' => ['view', 'edit']]));
        $this->assertSame([['id' => $asha->id, 'name' => 'Asha', 'is_relief_rider' => true, 'areas' => []]],
            $this->getJson("{$this->url}/delivery-areas/riders")->assertOk()->json('data'));

        $this->putJson("{$this->url}/delivery-areas/riders/{$asha->id}", ['area_ids' => [$area->id], 'salary' => 1, 'name' => 'Changed'])->assertOk()
            ->assertJsonPath('areas.0.name', 'Tokha')->assertJsonPath('is_relief_rider', false);
        $asha->refresh();
        $this->assertSame('Asha', $asha->name);
        $this->assertEquals(25000, $asha->salary);

        $this->putJson("{$this->url}/delivery-areas/riders/{$office->id}", ['area_ids' => [$area->id]])->assertNotFound();
        $this->putJson("{$this->url}/staff/{$asha->id}", ['salary' => 1])->assertForbidden();
    }
}

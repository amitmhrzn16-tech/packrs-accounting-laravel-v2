<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\User;
use App\Services\SlackNotifier;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Who may change a company's settings.
 *
 * `PUT /companies/{id}` sits outside the `companies/{companyId}` route group,
 * so the `role.cap` middleware that stops a viewer writing anywhere else never
 * runs on it. Membership alone used to be the whole check, which meant a
 * read-only viewer could archive the company or repoint its Slack webhook at a
 * receiver of their own — the one field that turns a settings form into a
 * standing copy of every approval the company raises.
 */
class CompanySettingsAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'company_admin', 'password_changed_at' => now(),
        ]);

        $this->company = Company::create([
            'name' => 'Kumari Express',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
            'slack_webhook_url' => 'https://hooks.slack.com/services/T0/B0/secret',
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'role' => 'company_admin',
        ]);
    }

    private function member(string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role), 'email' => "{$role}@example.test",
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'viewer', 'password_changed_at' => now(),
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role' => $role,
        ]);

        return $user;
    }

    public function test_a_viewer_cannot_change_company_settings(): void
    {
        Sanctum::actingAs($this->member('viewer'));

        $this->putJson("/api/companies/{$this->company->id}", ['name' => 'Renamed'])
            ->assertForbidden();

        $this->assertSame('Kumari Express', $this->company->fresh()->name);
    }

    public function test_a_viewer_cannot_archive_the_company(): void
    {
        Sanctum::actingAs($this->member('viewer'));

        $this->putJson("/api/companies/{$this->company->id}", ['is_archived' => true])
            ->assertForbidden();

        $this->assertFalse((bool) $this->company->fresh()->is_archived);
    }

    public function test_an_accountant_may_still_edit_ordinary_settings(): void
    {
        Sanctum::actingAs($this->member('accountant'));

        $this->putJson("/api/companies/{$this->company->id}", ['address' => 'Lalitpur'])
            ->assertOk();

        $this->assertSame('Lalitpur', $this->company->fresh()->address);
    }

    public function test_only_an_admin_may_repoint_the_slack_webhook(): void
    {
        Sanctum::actingAs($this->member('accountant'));

        $this->putJson("/api/companies/{$this->company->id}", [
            'slack_webhook_url' => 'https://hooks.slack.com/services/ATTACKER/X/Y',
        ])->assertStatus(422);

        $this->assertSame(
            'https://hooks.slack.com/services/T0/B0/secret',
            $this->company->fresh()->slack_webhook_url,
        );
    }

    public function test_an_admin_may_repoint_the_slack_webhook(): void
    {
        Sanctum::actingAs($this->owner);

        $this->putJson("/api/companies/{$this->company->id}", [
            'slack_webhook_url' => 'https://hooks.slack.com/services/NEW/B0/secret',
        ])->assertOk();

        $this->assertSame(
            'https://hooks.slack.com/services/NEW/B0/secret',
            $this->company->fresh()->slack_webhook_url,
        );
    }

    public function test_the_slack_webhook_may_not_point_inside_our_own_network(): void
    {
        Sanctum::actingAs($this->owner);

        foreach ([
            'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
            'http://127.0.0.1:8000/api/companies',
            'http://localhost/internal',
            'http://10.0.0.5/hook',
            // The same loopback, in the forms filter_var doesn't see as an IP.
            'http://127.1/',
            'http://2130706433/',
            'file:///etc/passwd',
        ] as $url) {
            $this->putJson("/api/companies/{$this->company->id}", ['slack_webhook_url' => $url])
                ->assertStatus(422);
        }

        $this->assertSame(
            'https://hooks.slack.com/services/T0/B0/secret',
            $this->company->fresh()->slack_webhook_url,
        );
    }

    public function test_the_webhook_url_is_not_shown_to_members_who_cannot_change_it(): void
    {
        Sanctum::actingAs($this->member('accountant'));

        $body = $this->getJson("/api/companies/{$this->company->id}")->assertOk()->json();

        $this->assertArrayNotHasKey('slack_webhook_url', $body);
    }

    public function test_the_listing_does_not_leak_the_webhook_url_either(): void
    {
        Sanctum::actingAs($this->member('accountant'));

        $body = $this->getJson('/api/companies')->assertOk()->getContent();

        $this->assertStringNotContainsString('hooks.slack.com', $body);
    }

    public function test_an_admin_still_sees_the_webhook_url(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/companies/{$this->company->id}")
            ->assertOk()
            ->assertJsonPath('slack_webhook_url', 'https://hooks.slack.com/services/T0/B0/secret');
    }

    public function test_a_non_admin_cannot_fire_the_slack_test_ping(): void
    {
        Http::fake();
        Sanctum::actingAs($this->member('accountant'));

        $this->postJson("/api/companies/{$this->company->id}/integrations/slack/test")
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_the_notifier_refuses_a_stored_url_that_points_inward(): void
    {
        Http::fake();

        // A row written before the URL was validated — the guard at send time
        // is what makes that row harmless.
        $this->company->forceFill([
            'slack_webhook_url' => 'http://169.254.169.254/latest/meta-data/',
        ])->save();

        app(SlackNotifier::class)->notifyCompany(
            $this->company->fresh(),
            SlackNotifier::MODULE_TRANSACTIONS,
            'Should never leave the building',
            [],
        );

        Http::assertNothingSent();
    }
}

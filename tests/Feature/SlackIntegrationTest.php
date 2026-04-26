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
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SlackIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->superAdmin = User::create([
            'name' => 'Super',
            'email' => 'super@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin',
            'password_changed_at' => now(),
        ]);
    }

    private function makeCompany(array $overrides = []): Company
    {
        $npr = Currency::where('code', 'NPR')->firstOrFail();
        return Company::create(array_merge([
            'name' => 'Test Co',
            'base_currency_id' => $npr->id,
            'currency' => 'NPR',
            'fiscal_year_start_month' => 4,
            'created_by_id' => $this->superAdmin->id,
            'slack_webhook_url' => 'https://hooks.slack.com/services/T0/B0/secret',
            'slack_modules' => null, // null => default ON for all
        ], $overrides));
    }

    public function test_notifier_posts_when_module_enabled(): void
    {
        Http::fake();
        $company = $this->makeCompany();

        app(SlackNotifier::class)->notifyCompany(
            $company,
            SlackNotifier::MODULE_TRANSACTIONS,
            'X',
            ['k' => 'v'],
        );

        Http::assertSent(fn (ClientRequest $r) => $r->url() === $company->slack_webhook_url);
    }

    public function test_notifier_skips_when_module_disabled(): void
    {
        Http::fake();
        $company = $this->makeCompany([
            'slack_modules' => [SlackNotifier::MODULE_TRANSACTIONS => false],
        ]);

        app(SlackNotifier::class)->notifyCompany(
            $company,
            SlackNotifier::MODULE_TRANSACTIONS,
            'X',
            ['k' => 'v'],
        );

        Http::assertNothingSent();
    }

    public function test_notifier_skips_when_no_webhook(): void
    {
        Http::fake();
        $company = $this->makeCompany(['slack_webhook_url' => null]);

        app(SlackNotifier::class)->notifyCompany(
            $company,
            SlackNotifier::MODULE_TRANSACTIONS,
            'X',
        );

        Http::assertNothingSent();
    }

    public function test_test_endpoint_sends_message(): void
    {
        Http::fake();
        $company = $this->makeCompany();

        $this->actingAs($this->superAdmin)
            ->postJson("/api/companies/{$company->id}/integrations/slack/test")
            ->assertOk()
            ->assertJsonFragment(['message' => 'Test message sent.']);

        Http::assertSentCount(1);
    }

    public function test_test_endpoint_rejects_when_no_webhook(): void
    {
        Http::fake();
        $company = $this->makeCompany(['slack_webhook_url' => null]);

        $this->actingAs($this->superAdmin)
            ->postJson("/api/companies/{$company->id}/integrations/slack/test")
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_settings_update_persists_slack_modules(): void
    {
        $company = $this->makeCompany();

        $this->actingAs($this->superAdmin)
            ->putJson("/api/companies/{$company->id}", [
                'slack_modules' => [
                    SlackNotifier::MODULE_TRANSACTIONS => true,
                    SlackNotifier::MODULE_ADVANCES => false,
                ],
            ])
            ->assertOk();

        $company->refresh();
        $this->assertSame(true, $company->slack_modules[SlackNotifier::MODULE_TRANSACTIONS]);
        $this->assertSame(false, $company->slack_modules[SlackNotifier::MODULE_ADVANCES]);
    }
}

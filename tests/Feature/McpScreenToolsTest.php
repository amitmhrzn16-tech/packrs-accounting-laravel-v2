<?php

namespace Tests\Feature;

use App\Mcp\ToolRegistry;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\McpConnection;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The tools that read a screen answer as a person would want them to, and no
 * more than a question needs.
 *
 * Four faults, found by calling them on live data: income too large to send
 * or quietly cut at a hundred rows; whole user and staff rows — emails, login
 * IPs, phones, bank accounts — sent to the model; a courier's COD position tens
 * of millions below zero; and one day of attendance paid as a whole month.
 */
class McpScreenToolsTest extends TestCase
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
            'name' => 'Amit', 'email' => 'mcp-screens@example.test',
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

        $modules = ['income', 'expenses', 'daily_cash', 'dms_sync', 'attendance', 'advances', 'staff'];
        foreach ($modules as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
            CompanyUserModule::firstOrCreate([
                'company_id' => $this->company->id,
                'user_id' => $this->owner->id,
                'module_key' => $module,
                'action' => 'view',
            ]);
        }
        $this->owner->givePermissionTo(['reports.financial.view']);

        $this->token = McpConnection::issue(
            $this->company->id, $this->owner->id, "Amit's laptop",
        )['token'];
    }

    private function callTool(string $name, array $arguments): array
    {
        $result = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->token,
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ])->assertOk()->json('result');

        $this->assertFalse($result['isError'] ?? true, json_encode($result));

        return json_decode($result['content'][0]['text'], true);
    }

    private function staff(string $name): Staff
    {
        return Staff::create([
            'company_id' => $this->company->id, 'name' => $name,
            'position' => 'Rider', 'salary' => 31000, 'is_active' => true,
            'phone' => '9800000001', 'bank_account' => '01234567890',
            'citizenship_no' => '27-01-77-12345', 'address' => 'Somewhere 5',
            'created_by' => $this->owner->id,
        ]);
    }

    private function income(float $amount, string $status = 'approved', string $source = 'cod_cashout', string $date = '2026-12-10'): Transaction
    {
        return Transaction::create([
            'company_id' => $this->company->id,
            'type' => 'income',
            'amount' => $amount,
            'date' => $date,
            'particulars' => 'COD service charges',
            'payment_method' => 'cash',
            'status' => $status,
            'source' => $source,
            'created_by_id' => $this->owner->id,
        ]);
    }

    private function assertNothingPrivate(array $payload): void
    {
        $json = json_encode($payload);
        foreach (['mcp-screens@example.test', 'last_login_ip', '9800000001', '01234567890', '27-01-77-12345', 'Somewhere 5'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, "{$secret} was sent");
        }
    }

    private const DECEMBER = ['from' => '2026-12-01', 'to' => '2026-12-31'];

    // ── Income and expense entries ──────────────────────────────────────────

    public function test_income_totals_cover_every_entry_and_the_list_pages(): void
    {
        $cap = ToolRegistry::ROW_CAP;
        for ($i = 0; $i < $cap + 5; $i++) {
            $this->income(100);
        }
        $this->income(400, 'pending', 'manual');

        $first = $this->callTool('income_entries', self::DECEMBER);

        $this->assertSame($cap + 6, $first['summary']['all']['count']);
        $this->assertEqualsWithDelta(($cap + 5) * 100 + 400, $first['summary']['all']['amount'], 0.01);
        $this->assertSame($cap + 5, $first['summary']['by_status']['approved']['count']);
        $this->assertEqualsWithDelta(400, $first['summary']['by_status']['pending']['amount'], 0.01);
        $this->assertSame($cap + 5, $first['summary']['by_source']['cod_cashout']['count']);
        $this->assertSame($cap, $first['showing']);
        $this->assertSame($cap, $first['next_offset']);

        $second = $this->callTool('income_entries', self::DECEMBER + ['offset' => $cap]);
        $this->assertSame(6, $second['showing']);
        $this->assertNull($second['next_offset']);

        $pending = $this->callTool('income_entries', self::DECEMBER + ['status' => 'pending']);
        $this->assertSame(1, $pending['matching']);
        $this->assertSame($cap + 6, $pending['summary']['all']['count']);
    }

    public function test_an_entry_names_people_and_nothing_else_about_them(): void
    {
        $category = Category::create(['company_id' => $this->company->id, 'name' => 'NCM Delivery Charge', 'type' => 'expense']);
        $rider = $this->staff('Ram Bahadur');
        Transaction::create([
            'company_id' => $this->company->id, 'type' => 'expense', 'amount' => 2500,
            'category_id' => $category->id, 'date' => '2026-12-06', 'particulars' => 'ncm charges',
            'payment_method' => 'bank', 'status' => 'pending', 'staff_id' => $rider->id,
            'created_by_id' => $this->owner->id,
        ]);

        $out = $this->callTool('expense_entries', self::DECEMBER);

        $this->assertSame('NCM Delivery Charge', $out['summary']['by_category'][0]['category']);
        $this->assertSame('Ram Bahadur', $out['entries'][0]['staff']);
        $this->assertSame('Amit', $out['entries'][0]['entered_by']);
        $this->assertNothingPrivate($out);
    }

    // ── Daily cash ──────────────────────────────────────────────────────────

    public function test_daily_cash_with_no_date_is_the_latest_day_and_names_people_only(): void
    {
        $rider = $this->staff('Hari');
        foreach (['2026-12-18' => 1000, '2026-12-20' => 700] as $date => $amount) {
            DailyCashPayment::create([
                'company_id' => $this->company->id, 'staff_id' => $rider->id, 'date' => $date,
                'amount' => $amount, 'category' => 'fuel', 'description' => 'petrol',
                'payment_method' => 'cash', 'status' => 'pending', 'created_by' => $this->owner->id,
            ]);
        }

        $out = $this->callTool('daily_cash', []);

        $this->assertSame('2026-12-20', $out['date']);
        $this->assertSame(1, $out['summary']['all']['count']);
        $this->assertEqualsWithDelta(700, $out['summary']['by_status']['pending']['amount'], 0.01);
        $this->assertSame('Hari', $out['entries'][0]['person']);
        $this->assertNothingPrivate($out);

        $this->assertSame('2026-12-18', $this->callTool('daily_cash', ['date' => '2026-12-18'])['date']);
    }

    /** Whatever a reused screen nests, the private parts do not leave. */
    public function test_a_reused_screens_people_lose_their_private_details(): void
    {
        $strip = new \ReflectionMethod(ToolRegistry::class, 'withoutPrivateDetails');
        $strip->setAccessible(true);

        $clean = $strip->invoke(new ToolRegistry, [
            'data' => [[
                'amount' => 5000,
                'staff' => ['name' => 'Hari', 'phone' => '9800000001', 'bank_account' => '1', 'salary' => 31000],
                'created_by_user' => ['name' => 'Amit', 'email' => 'a@b.c', 'last_login_ip' => '1.2.3.4'],
            ]],
            'rows' => [['staff_name' => 'Hari', 'base_salary' => 31000]],
        ]);

        $this->assertSame(['name' => 'Hari'], $clean['data'][0]['staff']);
        $this->assertSame(['name' => 'Amit'], $clean['data'][0]['created_by_user']);
        $this->assertSame(5000, $clean['data'][0]['amount']);
        // A screen's own pay column stays where the screen's grant shows it.
        $this->assertSame(31000, $clean['rows'][0]['base_salary']);
    }

    // ── COD position ────────────────────────────────────────────────────────

    private function cashout(string $vendor, string $status, string $date, float $collected, float $commission): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'date' => $date,
            'collection_amount' => $collected, 'cashout_amount' => 0, 'commission' => $commission,
            'payment_method' => 'bank', 'status' => $status, 'created_by' => $this->owner->id,
        ]);
    }

    public function test_a_couriers_cod_position_is_what_its_unsettled_cashouts_owe(): void
    {
        $this->cashout('Girliyapa', 'pending', '2026-12-10', 10_000, 500);
        $this->cashout('Girliyapa', 'pending', '2026-12-20', 4_000, 200);
        $this->cashout('Deda', 'pending', '2026-11-02', 2_000, 100);
        $this->cashout('Deda', 'completed', '2026-12-12', 50_000, 1_000);

        $all = $this->callTool('cod_position', []);

        $this->assertSame('courier', $all['perspective']);
        $this->assertSame(3, $all['owed_to_vendors']['cashouts']);
        $this->assertEqualsWithDelta(16_000, $all['owed_to_vendors']['collected'], 0.01);
        $this->assertEqualsWithDelta(15_200, $all['owed_to_vendors']['net_payable'], 0.01);
        $this->assertSame('2026-11-02', $all['owed_to_vendors']['oldest']);
        $this->assertSame('Girliyapa', $all['by_vendor'][0]['vendor']);

        $recent = $this->callTool('cod_position', ['since' => '2026-12-01']);
        $this->assertSame(2, $recent['owed_to_vendors']['cashouts']);
        $this->assertEqualsWithDelta(13_300, $recent['owed_to_vendors']['net_payable'], 0.01);
    }

    // ── Attendance ──────────────────────────────────────────────────────────

    public function test_one_day_of_attendance_is_not_paid_as_a_month(): void
    {
        $this->staff('Sita');

        $day = $this->callTool('attendance_summary', ['from' => '2026-12-18', 'to' => '2026-12-18']);
        $this->assertArrayNotHasKey('per_day_rate', $day['rows'][0]);
        $this->assertArrayNotHasKey('attendance_payable', $day['rows'][0]);
        $this->assertArrayHasKey('counts', $day['rows'][0]);
        $this->assertArrayHasKey('pay_note', $day);

        $month = $this->callTool('attendance_summary', ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $this->assertArrayHasKey('per_day_rate', $month['rows'][0]);
        $this->assertEqualsWithDelta(1000, $month['rows'][0]['per_day_rate'], 0.01);
        $this->assertArrayNotHasKey('pay_note', $month);
    }
}

<?php

namespace Tests\Feature;

use App\Mcp\AppRoute;
use App\Mcp\PrivateDetails;
use App\Mcp\ScreenReads;
use App\Mcp\ScreenTool;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\EntryLog;
use App\Models\ExpenseVoucher;
use App\Models\ImportBatch;
use App\Models\McpConnection;
use App\Models\Staff;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\ExpenseVoucherNumber;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Every screen the connector reads, asked for real.
 *
 * Each view is a line in a table: a route, and which of our arguments mean
 * which of its own. A line that is wrong — a route renamed, a filter the
 * controller refuses — fails only when somebody calls it, so here every one of
 * them is called.
 */
class McpEveryScreenTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->user('Amit', 'super_admin');
        $this->company = $this->newCompany('Packrs Courier');

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', CompanyModule::ACCOUNTING_MODULES, $this->owner,
        );
        $this->owner->assignRole('Owner');
        CompanyUser::firstOrCreate(
            ['company_id' => $this->company->id, 'user_id' => $this->owner->id],
            ['role' => 'company_admin'],
        );

        foreach (CompanyModule::OPTIONAL_MODULES as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }

        $this->token = McpConnection::issue($this->company->id, $this->owner->id, 'Amit laptop')['token'];
    }

    private function user(string $name, string $role = 'user'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@screens.example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function newCompany(string $name): Company
    {
        return Company::create([
            'name' => $name,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->owner->id,
        ]);
    }

    private function rpc(string $method, array $params = [], ?string $token = null): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->assertOk()->json('result');
    }

    /** @return array{0: bool, 1: string} whether it was refused, and what came back */
    private function ask(string $tool, array $arguments, ?string $token = null): array
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token);

        return [$result['isError'], $result['content'][0]['text']];
    }

    private function answer(string $tool, array $arguments, ?string $token = null): array
    {
        [$refused, $text] = $this->ask($tool, $arguments, $token);
        $this->assertFalse($refused, "{$tool}: {$text}");

        return json_decode($text, true);
    }

    // ── The table ───────────────────────────────────────────────────────────

    public function test_every_view_names_a_route_that_exists(): void
    {
        foreach (ScreenReads::all() as $tool) {
            $names = array_map(fn ($v) => $v->name, $tool->views());
            $this->assertSame($names, array_unique($names), $tool->name);

            foreach ($tool->views() as $view) {
                $this->assertNotNull(AppRoute::find('GET', $view->uri), "{$tool->name}/{$view->name}: {$view->uri}");
                $this->assertSame([], array_diff($view->required, array_keys($view->filters)), $view->name);

                preg_match_all('/\{\w+\}/', $view->uri, $placeholders);
                $filled = array_filter($view->filters, fn ($to) => str_starts_with($to, '{'));
                $this->assertEqualsCanonicalizing($placeholders[0], array_values($filled), $view->name);
            }
        }
    }

    /** A route nobody gated is one anybody could read through a connector. */
    public function test_every_view_costs_something_to_open(): void
    {
        foreach (ScreenReads::all() as $tool) {
            foreach ($tool->views() as $view) {
                $gates = AppRoute::gates('GET', $view->uri);

                $this->assertTrue(
                    $gates['features'] !== [] || $view->needs !== [] || $view->permission !== null || $view->adminModule !== null,
                    "{$tool->name}/{$view->name} opens to anybody in the company",
                );
            }
        }
    }

    public function test_every_view_answers(): void
    {
        $staff = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur', 'position' => 'rider',
            'salary' => 20000, 'is_active' => true, 'created_by' => $this->owner->id,
        ]);
        $vendor = Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Deda', 'created_by' => $this->owner->id,
        ]);
        $voucher = ExpenseVoucher::create([
            'company_id' => $this->company->id, 'staff_id' => $staff->id, 'date' => '2026-12-10',
            'particulars' => [['label' => 'Petrol', 'amount' => 300]], 'amount' => 300, 'status' => 'pending',
        ]);
        ExpenseVoucherNumber::assign($voucher);

        $given = [
            'from' => '2026-12-01', 'to' => '2026-12-31', 'date' => '2026-12-10', 'as_of' => '2026-12-31',
            'month' => '2026-12', 'staff_id' => $staff->id, 'vendor_id' => $vendor->id, 'vendor_name' => 'Deda',
            'search' => 'a', 'rider' => 'Ram Bahadur', 'matched' => false, 'active' => true, 'period' => 'monthly',
            'dataset' => 'orders', 'module' => 'expense_vouchers', 'action' => 'created', 'page' => 1, 'rows' => 10,
        ];
        $ids = [
            'vendor_statement' => $vendor->id,
            'account_ledger' => (string) Account::where('company_id', $this->company->id)->value('id'),
            'voucher_history' => $voucher->id,
        ];

        foreach (ScreenReads::all() as $tool) {
            foreach ($tool->views() as $view) {
                $arguments = array_intersect_key($given, $view->filters + ['page' => '', 'rows' => '']);
                if (isset($view->filters['id'])) {
                    $arguments['id'] = $ids[$view->name] ?? '019db646-4d55-73bb-bb6c-d4804bbacb20';
                }

                [$refused, $text] = $this->ask($tool->name, ['view' => $view->name] + $arguments);

                if (isset($view->filters['id']) && ! isset($ids[$view->name])) {
                    $this->assertTrue($refused, $view->name);
                    $this->assertStringContainsString('no such record', $text, $view->name);

                    continue;
                }

                $this->assertFalse($refused, "{$tool->name}/{$view->name}: {$text}");
                $this->assertSame($view->name, json_decode($text, true)['view'], $view->name);
            }
        }
    }

    // ── What each person is offered ─────────────────────────────────────────

    public function test_a_person_is_told_only_of_the_views_they_can_open(): void
    {
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'accountant']);
        CompanyUserModule::create([
            'company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'contra', 'action' => 'view',
        ]);
        $token = McpConnection::issue($this->company->id, $clerk->id, 'clerk')['token'];

        $tools = collect($this->rpc('tools/list', [], $token)['tools']);

        $this->assertSame(['cash_and_bank'], $tools->pluck('name')->all());
        $this->assertSame(['balances', 'contra_entries'],
            $tools->first()['inputSchema']['properties']['view']['enum']);
        $this->assertStringNotContainsString('bank_transactions', $tools->first()['description']);

        [$refused, $text] = $this->ask('cash_and_bank', ['view' => 'bank_accounts'], $token);
        $this->assertTrue($refused);
        $this->assertStringContainsString('do not have access', $text);
    }

    public function test_the_audit_log_is_an_admins_and_only_this_companys(): void
    {
        $other = $this->newCompany('Kumari Express');
        foreach ([$this->company, $other] as $company) {
            EntryLog::create([
                'company_id' => $company->id, 'module' => 'staff', 'entry_id' => $this->owner->id,
                'action' => 'updated', 'performed_by' => $this->owner->id, 'performed_by_name' => 'Amit',
                'notes' => "from {$company->name}", 'created_at' => now(),
                'field_changes' => ['password' => 'x-hash', 'phone' => '9800000001', 'salary' => 31000, 'position' => 'Rider'],
            ]);
        }

        $log = $this->answer('records_and_history', ['view' => 'audit_log', 'module' => 'staff', 'action' => 'updated']);

        $this->assertSame(1, $log['total']);
        $this->assertSame('from Packrs Courier', $log['rows'][0]['notes']);
        $this->assertSame(['position' => 'Rider'], $log['rows'][0]['field_changes']);
    }

    // ── What never goes out ─────────────────────────────────────────────────

    public function test_account_numbers_and_contacts_stay_in_the_app(): void
    {
        Vendor::create([
            'company_id' => $this->company->id, 'name' => 'Deda', 'phone' => '9811111111',
            'email' => 'deda@example.test', 'address' => 'Thimi 5', 'pan_vat' => '601234567',
            'created_by' => $this->owner->id,
        ]);
        $account = BankAccount::create([
            'company_id' => $this->company->id, 'account_name' => 'Main', 'bank_name' => 'Nabil',
            'account_number' => '00112233445566', 'opening_balance' => 0,
        ]);
        $import = ImportBatch::create([
            'company_id' => $this->company->id, 'file_name' => 'dec.csv', 'file_type' => 'csv',
            'imported_by' => $this->owner->id,
        ]);
        BankTransaction::create([
            'import_batch_id' => $import->id,
            'company_id' => $this->company->id, 'bank_account_id' => $account->id, 'date' => '2026-12-10',
            'description' => 'IPS from 99887766554433 Deda', 'credit' => 500, 'debit' => 0,
        ]);

        $vendors = json_encode($this->answer('vendors_and_payables', ['view' => 'vendors']));
        $accounts = json_encode($this->answer('cash_and_bank', ['view' => 'bank_accounts']));
        $lines = json_encode($this->answer('cash_and_bank', ['view' => 'bank_transactions']), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Deda', $vendors);
        $this->assertStringContainsString('Nabil', $accounts);
        $this->assertStringContainsString('…4433 Deda', $lines);
        foreach (['9811111111', 'deda@example.test', 'Thimi 5', '601234567', '00112233445566', '99887766554433'] as $private) {
            $this->assertStringNotContainsString($private, $vendors.$accounts.$lines);
        }
    }

    public function test_a_column_is_private_by_what_it_is_called(): void
    {
        $clean = PrivateDetails::without([
            'customer_phone' => '98', 'webhook_url' => 'https://x', 'shop_token' => 't', 'dms_username' => 'u',
            'last_lat' => 27.7, 'check_in_lng' => 85.3, 'citizenship_no' => '1', 'inbound_secret_hint' => 's',
            'late_minutes' => 5, 'description' => 'kept', 'payment_method' => 'cash', 'net_amount' => 100,
        ], maySeePay: false);

        $this->assertSame(['late_minutes' => 5, 'description' => 'kept', 'payment_method' => 'cash'], $clean);
    }

    public function test_a_filter_the_view_has_no_use_for_is_said(): void
    {
        $answer = $this->answer('people_and_pay', ['view' => 'leave_requests', 'from' => '2026-12-01']);

        $this->assertStringContainsString('from', $answer['not_used']);
    }

    public function test_every_read_says_it_only_reads(): void
    {
        foreach ($this->rpc('tools/list')['tools'] as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
        }
        $this->assertCount(9, array_filter(ScreenReads::all(), fn ($t) => $t instanceof ScreenTool));
    }
}

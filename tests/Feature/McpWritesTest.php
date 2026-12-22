<?php

namespace Tests\Feature;

use App\Mcp\ToolRegistry;
use App\Mcp\WriteTools;
use App\Models\AdvancePayment;
use App\Models\Attendance;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\EntryLog;
use App\Models\ExpenseVoucher;
use App\Models\LeaveRequest;
use App\Models\McpConnection;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Support\ExpenseVoucherNumber;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A connector that may write, and everything it still may not.
 *
 * It presses the app's own buttons as the person who owns it. So most of these
 * are about a rule of the app's holding when the button is pressed from Claude,
 * and the rest about what a model gets wrong that a person at a screen does
 * not: the same request twice, a name that nearly matches, a record that
 * changed while it was being discussed.
 */
class McpWritesTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-10';

    private Company $company;

    private User $admin;

    private User $verifier;

    private Staff $ram;

    /** @var array<string, string> tokens by user name */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 06:00:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = $this->person('Amit', 'company_admin');
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'payroll', 'staff'], $this->admin,
        );
        foreach (['payroll', 'expense_vouchers', 'income', 'expenses', 'daily_cash', 'advances', 'attendance', 'exchange_orders'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module], ['enabled' => true],
            );
        }

        $this->join($this->admin, 'company_admin', ['view', 'add', 'approve', 'verify']);
        $this->verifier = $this->person('Verifier');
        $this->join($this->verifier, 'accountant', ['view', 'add', 'verify']);

        PaymentMethod::updateOrCreate(
            ['company_id' => $this->company->id, 'key' => 'cash'],
            ['label' => 'Cash', 'opening_balance' => 5_000, 'is_active' => true],
        );
        Category::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Fuel & Petrol', 'type' => 'expense']);
        Category::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Other charges', 'type' => 'income']);

        $this->ram = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Ram Bahadur', 'position' => 'rider',
            'salary' => 20000, 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
    }

    private function person(string $name, string $role = 'user'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@writes.example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    /** Into the company, with these actions everywhere, and a connector that may write. */
    private function join(User $user, string $role, array $actions, bool $mayWrite = true): void
    {
        CompanyUser::updateOrCreate(['company_id' => $this->company->id, 'user_id' => $user->id], ['role' => $role]);

        foreach (['expense_vouchers', 'income', 'expenses', 'daily_cash', 'advances', 'attendance', 'exchange_orders'] as $module) {
            foreach ($actions as $action) {
                CompanyUserModule::firstOrCreate([
                    'company_id' => $this->company->id, 'user_id' => $user->id,
                    'module_key' => $module, 'action' => $action,
                ]);
            }
        }

        ['connection' => $connection, 'token' => $token] = McpConnection::issue(
            $this->company->id, $user->id, "{$user->name} laptop",
        );
        $connection->update(['can_write' => $mayWrite]);
        $this->tokens[$user->name] = $token;
    }

    private function rpc(User $as, string $method, array $params = []): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->tokens[$as->name]])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->assertOk()->json('result');
    }

    private function does(string $tool, array $arguments, ?User $as = null): array
    {
        $result = $this->rpc($as ?? $this->admin, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $this->assertFalse($result['isError'], "{$tool}: ".$result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    private function refused(string $tool, array $arguments, string $because, ?User $as = null): string
    {
        $result = $this->rpc($as ?? $this->admin, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $this->assertTrue($result['isError'], "{$tool} was not refused");
        $this->assertStringContainsString($because, $result['content'][0]['text']);

        return $result['content'][0]['text'];
    }

    private function names(User $as): array
    {
        return array_column($this->rpc($as, 'tools/list')['tools'], 'name');
    }

    private function petrol(array $change = []): array
    {
        return $change + [
            'date' => self::DAY, 'staff' => 'Ram Bahadur',
            'lines' => [['label' => 'Petrol', 'amount' => 350]],
            'category' => 'Fuel & Petrol', 'payment_method' => 'Cash',
        ];
    }

    private function raised(): string
    {
        return $this->does('add_expense_voucher', $this->petrol())['voucher']['voucher_no'];
    }

    // ── Off until somebody says so ──────────────────────────────────────────

    public function test_a_connector_only_reads_until_it_is_allowed_to_write(): void
    {
        McpConnection::query()->update(['can_write' => false]);

        $this->assertSame([], array_intersect(
            array_map(fn ($t) => $t->name, (new WriteTools)->all()), $this->names($this->admin),
        ));
        $this->refused('add_expense_voucher', $this->petrol(), 'read-only');
        $this->assertSame(0, ExpenseVoucher::count());
        $this->assertStringContainsString('Read-only', $this->rpc($this->admin, 'initialize')['instructions']);
    }

    /** Not by a migration, not by issuing one: a new row says no. */
    public function test_a_newly_issued_connector_only_reads(): void
    {
        $id = McpConnection::issue($this->company->id, $this->admin->id, 'New')['connection']->id;

        $this->assertFalse(McpConnection::find($id)->can_write);
    }

    public function test_only_an_admin_lets_a_connector_write_and_it_is_logged(): void
    {
        McpConnection::query()->update(['can_write' => false]);
        $theirs = McpConnection::where('user_id', $this->verifier->id)->first();
        $url = "/api/companies/{$this->company->id}/mcp-connections/{$theirs->id}/writing";

        $this->actingAs($this->verifier)->postJson($url, ['enabled' => true])->assertForbidden();
        $this->assertFalse($theirs->fresh()->can_write);

        $this->actingAs($this->admin)->postJson($url, ['enabled' => true])->assertOk()->assertJsonPath('can_write', true);
        $this->assertTrue($theirs->fresh()->can_write);
        $this->assertSame('Amit', EntryLog::where('action', 'writing_allowed')->sole()->performed_by_name);

        // Taking it back is theirs to do as well.
        $this->actingAs($this->verifier)->postJson($url, ['enabled' => false])->assertOk();
        $this->assertFalse($theirs->fresh()->can_write);

        $admins = McpConnection::where('user_id', $this->admin->id)->first();
        $this->actingAs($this->verifier)
            ->postJson("/api/companies/{$this->company->id}/mcp-connections/{$admins->id}/writing", ['enabled' => false])
            ->assertNotFound();
    }

    public function test_a_locked_login_does_not_write(): void
    {
        $this->admin->forceFill(['locked_until' => now()->addHour()])->save();

        $this->refused('add_expense_voucher', $this->petrol(), 'locked');
    }

    public function test_claude_is_told_which_tools_change_something(): void
    {
        $tools = collect($this->rpc($this->admin, 'tools/list')['tools'])->keyBy('name');

        $this->assertFalse($tools['add_expense_voucher']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['add_expense_voucher']['annotations']['destructiveHint']);
        $this->assertTrue($tools['decide_expense_voucher']['annotations']['destructiveHint']);
        $this->assertTrue($tools['expense_vouchers']['annotations']['readOnlyHint']);

        foreach ((new WriteTools)->all() as $tool) {
            $this->assertTrue($tool->writes, $tool->name);
            $this->assertArrayHasKey($tool->name, $tools->all());
        }
    }

    /** Slack runs whatever ToolRegistry has, with nobody asked first. */
    public function test_the_reads_do_not_know_the_writes(): void
    {
        foreach ((new WriteTools)->all() as $tool) {
            $this->assertNull((new ToolRegistry)->find($tool->name), $tool->name);
        }
        foreach ((new ToolRegistry)->all() as $tool) {
            $this->assertFalse($tool->writes, $tool->name);
        }
    }

    public function test_nothing_deletes_edits_posts_or_pays(): void
    {
        foreach ((new WriteTools)->all() as $tool) {
            $this->assertMatchesRegularExpression('/^(add|check|decide)_/', $tool->name);
            $this->assertContains($tool->action, ['add', 'approve', 'verify'], $tool->name);
            $this->assertNotContains($tool->module, ['salary', 'cod_cashout', 'contra', 'general_ledger', 'bank_recon', 'payables'], $tool->name);
        }
    }

    // ── Whose permission ────────────────────────────────────────────────────

    public function test_it_offers_only_what_its_owner_may_do(): void
    {
        $names = $this->names($this->verifier);

        $this->assertContains('add_expense_voucher', $names);
        $this->assertContains('check_expense_voucher', $names);
        $this->assertNotContains('decide_expense_voucher', $names);

        $no = $this->raised();
        $this->refused('decide_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'decision' => 'reject'],
            'do not have access', $this->verifier);
        $this->assertSame('pending', ExpenseVoucher::sole()->status);
    }

    /** A stale grant does not outrank the role: a viewer writes nothing. */
    public function test_a_viewer_writes_nothing_whatever_was_granted(): void
    {
        $viewer = $this->person('Viewer');
        $this->join($viewer, 'viewer', ['view', 'add', 'approve']);

        $this->assertNotContains('add_expense_entry', $this->names($viewer));
        $this->refused('add_expense_voucher', $this->petrol(), 'do not have access', $viewer);
    }

    // ── Vouchers ────────────────────────────────────────────────────────────

    public function test_a_voucher_is_raised_pending_and_logged_as_through_the_connector(): void
    {
        $answer = $this->does('add_expense_voucher', $this->petrol());

        $voucher = ExpenseVoucher::sole();
        $this->assertSame('pending', $voucher->status);
        $this->assertSame($this->ram->id, $voucher->staff_id);
        $this->assertSame($this->admin->id, $voucher->created_by_id);
        $this->assertSame($voucher->voucher_no, $answer['voucher']['voucher_no']);
        $this->assertStringNotContainsString('example.test', json_encode($answer));

        $log = EntryLog::where('entry_id', $voucher->id)->where('action', 'created')->sole();
        $this->assertSame('mcp', $log->via);
        $this->assertSame('Amit laptop', $log->via_name);
        $this->assertSame($this->admin->id, $log->performed_by);
    }

    public function test_two_people_are_still_needed(): void
    {
        $no = $this->raised();
        $approve = ['voucher_no' => $no, 'amount' => 350, 'decision' => 'approve'];

        $this->refused('decide_expense_voucher', $approve, 'verified before');

        $this->does('check_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'result' => 'verified']);
        $this->refused('decide_expense_voucher', $approve, 'somebody else has to approve');
        $this->assertSame(0, Transaction::count());
    }

    public function test_an_approval_writes_a_pending_expense(): void
    {
        $no = $this->raised();
        $this->does('check_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'result' => 'verified'], $this->verifier);
        $answer = $this->does('decide_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'decision' => 'approve']);

        $expense = Transaction::sole();
        $this->assertSame('approved', ExpenseVoucher::sole()->status);
        $this->assertSame('pending', $expense->status);
        $this->assertSame($expense->id, $answer['expense_id']);

        $log = EntryLog::where('entry_id', ExpenseVoucher::sole()->id)->where('action', 'approved')->sole();
        $this->assertSame(['mcp', $this->admin->id], [$log->via, $log->performed_by]);

        $this->refused('decide_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'decision' => 'approve'], 'already approved');
        $this->assertSame(1, Transaction::count());
    }

    public function test_a_failed_check_needs_its_reason_and_blocks_approval(): void
    {
        $no = $this->raised();

        $this->refused('check_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'result' => 'failed'], 'reason', $this->verifier);
        $this->does('check_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'result' => 'failed', 'reason' => 'No bill'], $this->verifier);
        $this->refused('decide_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'decision' => 'approve'], 'failed verification');
    }

    public function test_the_amount_has_to_be_the_one_on_the_record(): void
    {
        $no = $this->raised();

        $this->refused('decide_expense_voucher', ['voucher_no' => $no, 'amount' => 300, 'decision' => 'reject'], 'Rs 350.00');
        $this->refused('decide_expense_voucher', ['voucher_no' => $no, 'decision' => 'reject'], 'amount');
        $this->assertSame('pending', ExpenseVoucher::sole()->status);
    }

    public function test_the_same_voucher_is_not_raised_twice(): void
    {
        $first = $this->raised();
        $this->refused('add_expense_voucher', $this->petrol(), $first);

        // A real second fill-up, said to be one…
        $second = $this->does('add_expense_voucher', $this->petrol(['separate_from' => $first]))['voucher']['voucher_no'];
        $this->assertNotSame($first, $second);

        // …and that very request sent again by a client that timed out.
        $this->refused('add_expense_voucher', $this->petrol(['separate_from' => $first]), $second);
        $this->assertSame(2, ExpenseVoucher::count());
    }

    public function test_funds_are_still_checked_and_the_method_has_to_be_known(): void
    {
        $big = $this->petrol(['lines' => [['label' => 'Engine', 'amount' => 9_000]], 'payment_method' => null]);
        $no = $this->does('add_expense_voucher', $big)['voucher']['voucher_no'];
        $this->does('check_expense_voucher', ['voucher_no' => $no, 'amount' => 9000, 'result' => 'verified'], $this->verifier);
        $approve = ['voucher_no' => $no, 'amount' => 9000, 'decision' => 'approve'];

        $this->refused('decide_expense_voucher', $approve, 'no payment method');
        // The app skips the funds check for a method it does not know.
        $this->refused('decide_expense_voucher', $approve + ['payment_method' => 'Nabil'], 'no payment method called exactly');
        $this->refused('decide_expense_voucher', $approve + ['payment_method' => 'Cash'], 'Insufficient balance');
        $this->assertSame(0, Transaction::count());
    }

    /**
     * The app's rule for a claim above the rider's usual, held through here:
     * an approver who is not an admin is refused, whatever they say, and an
     * admin is told before approving rather than after.
     */
    public function test_a_claim_above_the_riders_usual_needs_an_admin_who_was_told(): void
    {
        foreach (range(1, 6) as $day) {
            $past = ExpenseVoucher::create([
                'company_id' => $this->company->id, 'staff_id' => $this->ram->id, 'date' => "2026-12-0{$day}",
                'particulars' => [['label' => 'Petrol', 'amount' => 200]], 'amount' => 200, 'status' => 'approved',
            ]);
            ExpenseVoucherNumber::assign($past);
        }
        $manager = $this->person('Manager');
        $this->join($manager, 'hr_manager', ['view', 'approve']);

        $no = $this->raised();
        $this->does('check_expense_voucher', ['voucher_no' => $no, 'amount' => 350, 'result' => 'verified'], $this->verifier);
        $approve = ['voucher_no' => $no, 'amount' => 350, 'decision' => 'approve'];

        $this->refused('decide_expense_voucher', $approve + ['above_usual' => true], 'an admin has to approve', $manager);
        $this->refused('decide_expense_voucher', $approve, 'Petrol Rs 350.00 against the usual Rs 200.00');
        $this->assertSame(0, Transaction::count());

        $this->does('decide_expense_voucher', $approve + ['above_usual' => true]);
        $this->assertSame(1, Transaction::count());
    }

    // ── No way round the voucher ────────────────────────────────────────────

    public function test_a_riders_expense_has_to_be_a_voucher(): void
    {
        $entry = ['date' => self::DAY, 'amount' => 350, 'category' => 'Fuel & Petrol', 'payment_method' => 'Cash'];

        $this->refused('add_expense_entry', $entry + ['particulars' => 'Petrol for ram bahadur, bike'], 'add_expense_voucher');
        $this->refused('add_expense_entry', $entry + ['particulars' => 'Petrol', 'staff' => 'Ram Bahadur'], 'nothing was changed');
        $this->refused('add_expense_voucher', array_diff_key($this->petrol(), ['staff' => 1]) + ['notes' => 'Ram Bahadur'], 'staff');
        $this->assertSame([0, 0], [Transaction::count(), ExpenseVoucher::count()]);

        $this->raised();
        $this->refused('add_expense_entry', $entry + ['particulars' => 'Petrol'], 'already a voucher');
    }

    public function test_cash_is_only_ever_cash_coming_in(): void
    {
        $this->does('add_rider_cash', ['staff' => 'Ram Bahadur', 'date' => self::DAY, 'amount' => 1200, 'payment_method' => 'Cash']);

        $cash = DailyCashPayment::sole();
        $this->assertSame(['rider_collection', 'pending'], [$cash->category, $cash->status]);
        $this->refused('add_rider_cash', ['staff' => 'Ram Bahadur', 'date' => self::DAY, 'amount' => 1200, 'payment_method' => 'Cash'], $cash->id);
    }

    // ── Entries ─────────────────────────────────────────────────────────────

    public function test_an_entry_is_added_pending_then_decided_once(): void
    {
        $added = $this->does('add_income_entry', [
            'date' => self::DAY, 'amount' => 500, 'category' => 'Other charges', 'payment_method' => 'cash', 'particulars' => 'Packaging',
        ]);
        $id = $added['entry']['id'];
        $this->assertSame('pending', Transaction::sole()->status);

        $this->refused('decide_expense_entry', ['id' => $id, 'amount' => 500, 'decision' => 'approve'], 'nothing with the id');
        $this->does('decide_income_entry', ['id' => $id, 'amount' => 500, 'decision' => 'approve']);
        $this->assertSame('approved', Transaction::sole()->status);
        $this->assertSame('mcp', EntryLog::where('entry_id', $id)->where('action', 'approved')->sole()->via);

        // The screen's own button would approve it a second time.
        $this->refused('decide_income_entry', ['id' => $id, 'amount' => 500, 'decision' => 'reject'], 'already approved');
    }

    public function test_names_are_matched_whole_and_dates_have_happened(): void
    {
        $this->refused('add_expense_voucher', $this->petrol(['staff' => 'Ram']), 'Ram Bahadur');
        $this->refused('add_expense_voucher', $this->petrol(['category' => 'Fuel']), 'Fuel & Petrol');
        $this->refused('add_expense_voucher', $this->petrol(['date' => '2026-12-23']), 'has not happened');
        $this->refused('add_expense_voucher', $this->petrol(['date' => 'yesterday']), 'YYYY-MM-DD');
        $this->refused('add_expense_voucher', $this->petrol(['lines' => [['label' => 'Petrol', 'amount' => -5]]]), 'more than zero');
        $this->assertSame(0, ExpenseVoucher::count());
    }

    /** Another company's record is not there, rather than not theirs. */
    public function test_another_companys_entry_cannot_be_decided(): void
    {
        $other = Company::create([
            'name' => 'Kumari Express', 'base_currency_id' => $this->company->base_currency_id,
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
        $entry = Transaction::create([
            'company_id' => $other->id, 'type' => 'income', 'amount' => 10, 'date' => self::DAY,
            'status' => 'pending', 'created_by_id' => $this->admin->id,
        ]);

        $this->refused('decide_income_entry', ['id' => $entry->id, 'amount' => 10, 'decision' => 'approve'], 'nothing with the id');
        $this->assertSame('pending', $entry->fresh()->status);
    }

    // ── Rider collections and advances ──────────────────────────────────────

    public function test_approving_a_collection_writes_its_cash_entry(): void
    {
        $collection = DailyCollection::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ram->id, 'date' => self::DAY,
            'cash_in' => 900, 'fonepay_in' => 100, 'status' => 'pending',
        ]);

        $this->refused('add_rider_cash', ['staff' => 'Ram Bahadur', 'date' => self::DAY, 'amount' => 1000, 'payment_method' => 'Cash'], $collection->id);
        $this->does('decide_rider_collection', ['id' => $collection->id, 'amount' => 1000, 'decision' => 'approve']);

        $this->assertEqualsWithDelta(1000, (float) DailyCashPayment::sole()->amount, 0.01);
        $this->refused('decide_rider_collection', ['id' => $collection->id, 'amount' => 1000, 'decision' => 'approve'], 'already approved');
    }

    public function test_the_advance_limit_holds_and_only_an_admin_approves(): void
    {
        $this->company->forceFill(['advance_limit_enabled' => true, 'advance_limit_amount' => 2000])->save();
        $advance = ['staff' => 'Ram Bahadur', 'date' => self::DAY, 'payment_method' => 'Cash'];

        $this->refused('add_staff_advance', $advance + ['amount' => 2500], 'limit');
        $id = $this->does('add_staff_advance', $advance + ['amount' => 1500], $this->verifier)['advance']['id'];
        $this->assertNull(AdvancePayment::sole()->approved_at);

        $this->does('decide_staff_advance', ['id' => $id, 'amount' => 1500, 'decision' => 'approve']);
        $this->assertSame($this->admin->id, AdvancePayment::sole()->approved_by);
        $this->refused('decide_staff_advance', ['id' => $id, 'amount' => 1500, 'decision' => 'reject'], 'already approved');
    }

    // ── Leave and overtime ──────────────────────────────────────────────────

    public function test_leave_is_entered_once_and_decided_for_the_right_person(): void
    {
        $sita = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Sita Rai', 'position' => 'rider',
            'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        $leave = ['staff' => 'Ram Bahadur', 'from' => '2026-12-24', 'to' => '2026-12-25'];
        $id = $this->does('add_leave_request', $leave)['leave']['id'];

        $this->refused('add_leave_request', ['staff' => 'Ram Bahadur', 'from' => '2026-12-25', 'to' => '2026-12-26'], 'already has');
        $this->refused('decide_leave_request', ['id' => $id, 'staff' => $sita->name, 'decision' => 'approve'], 'not Sita Rai');
        $this->does('decide_leave_request', ['id' => $id, 'staff' => 'Ram Bahadur', 'decision' => 'approve']);

        $this->assertSame('approved', LeaveRequest::sole()->status);
        $this->assertSame(2, Attendance::where('staff_id', $this->ram->id)->where('status', 'leave')->count());
    }

    public function test_overtime_is_decided_once(): void
    {
        $day = Attendance::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ram->id, 'date' => self::DAY, 'status' => 'present',
        ]);
        $day->forceFill(['overtime_minutes' => 90, 'overtime_status' => 'pending'])->saveQuietly();
        $decide = ['id' => $day->id, 'staff' => 'Ram Bahadur', 'overtime_minutes' => 90, 'decision' => 'approve'];

        $this->refused('decide_overtime', ['overtime_minutes' => 60] + $decide, '90 overtime minutes');
        $this->does('decide_overtime', $decide + ['approve_minutes' => 60]);

        $this->assertSame(60, $day->fresh()->overtime_approved_minutes);
        $this->refused('decide_overtime', $decide, 'already approved');
    }
}

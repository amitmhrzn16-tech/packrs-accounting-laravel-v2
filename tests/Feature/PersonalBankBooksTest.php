<?php

namespace Tests\Feature;

use App\Mcp\WriteTools;
use App\Models\BankAccount;
use App\Models\BankSort;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\ContraEntry;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\McpConnection;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\PaymentBalanceService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A person's own books, kept from their bank lines through a connector.
 *
 * Everybody and every amount here is made up.
 */
class PersonalBankBooksTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 06:00:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = User::create([
            'name' => 'Asha', 'email' => 'asha@own-books.example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = $this->company('Own books', 'personal');
        $this->token = $this->connect($this->company);

        $this->account('First Bank', 'first_bank', '1111', 1_000);
        $this->account('Second Bank', 'second_bank', '2222', 0);
    }

    private function company(string $name, string $kind): Company
    {
        $company = Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id,
        ]);
        app()->instance('currentCompany', $company);
        setPermissionsTeamId($company->id);
        app(CompanyProvisioningService::class)->provision($company, $kind, CompanyModule::ACCOUNTING_MODULES, $this->owner);
        CompanyUser::firstOrCreate(['company_id' => $company->id, 'user_id' => $this->owner->id], ['role' => 'company_admin']);

        return $company->refresh();
    }

    private function connect(Company $company): string
    {
        ['connection' => $connection, 'token' => $token] = McpConnection::issue($company->id, $this->owner->id, 'Test');
        $connection->update(['can_write' => true]);

        return $token;
    }

    private function account(string $name, string $key, string $number, float $opening, ?Company $company = null): BankAccount
    {
        $company ??= $this->company;
        $account = BankAccount::create([
            'company_id' => $company->id, 'account_name' => $name, 'bank_name' => $name,
            'account_number' => $number, 'opening_balance' => 0,
        ]);
        PaymentMethod::create([
            'company_id' => $company->id, 'key' => $key, 'label' => $name,
            'bank_account_id' => $account->id, 'opening_balance' => $opening, 'is_active' => true,
        ]);

        return $account;
    }

    private function rpc(string $method, array $params = [], ?string $token = null): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])
            ->assertOk()->json('result');
    }

    private function does(string $tool, array $arguments): array
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $this->assertFalse($result['isError'], "{$tool}: ".$result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    private function refused(string $tool, array $arguments, string $because, ?string $token = null): void
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token);
        $this->assertTrue($result['isError'], "{$tool} was not refused");
        $this->assertStringContainsString($because, $result['content'][0]['text']);
    }

    private function lines(): array
    {
        return $this->does('add_bank_lines', ['bank_account' => 'First Bank', 'lines' => [
            ['date' => '2026-12-01', 'description' => 'QR-Pay,1/CORNER GROCER', 'out' => 300, 'balance' => 700],
            ['date' => '2026-12-02', 'description' => 'QR-Pay,2/CORNER GROCER', 'out' => 200, 'balance' => 500],
            ['date' => '2026-12-03', 'description' => 'SALARY NOVEMBER', 'in' => 5000, 'balance' => 5500],
            ['date' => '2026-12-04', 'description' => 'Own transfer to second', 'out' => 1000, 'balance' => 4500],
        ]]);
    }

    private function balance(string $key): float
    {
        return app(PaymentBalanceService::class)->balanceFor($this->company->id, $key);
    }

    // ── Who is offered this ─────────────────────────────────────────────────

    public function test_only_personal_finances_are_offered_the_bank_tools(): void
    {
        $names = array_map(fn ($t) => $t->name, (new WriteTools)->personal());
        $this->assertSame($names, array_values(array_intersect(array_column($this->rpc('tools/list')['tools'], 'name'), $names)));

        $courier = $this->company('Courier', 'logistics');
        $token = $this->connect($courier);
        $this->account('Courier Bank', 'courier_bank', '3333', 0, $courier);

        $this->assertSame([], array_intersect(array_column($this->rpc('tools/list', [], $token)['tools'], 'name'), $names));
        $this->refused('add_bank_lines', ['bank_account' => 'Courier Bank', 'lines' => [
            ['date' => '2026-12-01', 'description' => 'x', 'out' => 1],
        ]], 'do not have access', $token);
        $this->assertSame(0, BankTransaction::count());
    }

    /** The route is there for the app as well, and holds the same line. */
    public function test_a_business_cannot_sort_through_the_route_either(): void
    {
        $courier = $this->company('Courier', 'logistics');
        $bank = $this->account('Courier Bank', 'courier_bank', '3333', 0, $courier);
        $this->actingAs($this->owner);
        $base = "/api/companies/{$courier->id}/bank-reconciliation";

        $this->postJson("{$base}/lines", ['bank_account_id' => $bank->id, 'lines' => [
            ['date' => '2026-12-01', 'description' => 'Settlement', 'debit' => 100],
        ]])->assertCreated();
        $category = Category::create(['company_id' => $courier->id, 'name' => 'Office', 'type' => 'expense']);

        $this->postJson("{$base}/sort", [
            'bank_account_id' => $bank->id, 'direction' => 'out', 'category_id' => $category->id, 'lines' => 1, 'total' => 100,
        ])->assertStatus(422)->assertJsonFragment(['message' => 'Only personal finances are sorted from the bank. A business matches its bank'
            .' lines to what is already in its books, on the Bank Reconciliation page. Nothing was changed.']);
        $this->assertSame(0, Transaction::count());
    }

    // ── Adding ──────────────────────────────────────────────────────────────

    public function test_the_same_lines_sent_twice_are_there_once(): void
    {
        $this->assertStringContainsString('4 added', $this->lines()['done']);
        $again = $this->lines();

        $this->assertStringContainsString('0 added, 4 were already there', $again['done']);
        $this->assertNull($again['import']);
        $this->assertSame(4, BankTransaction::count());
        $this->assertSame(0, Transaction::count());
    }

    /** The bank said it twice because it happened twice. */
    public function test_two_equal_payments_on_one_day_are_two_lines(): void
    {
        $twice = ['bank_account' => 'First Bank', 'lines' => array_fill(0, 2, [
            'date' => '2026-12-05', 'description' => 'ATM', 'out' => 500,
        ])];

        $this->does('add_bank_lines', $twice);
        $this->does('add_bank_lines', $twice);

        $this->assertSame(2, BankTransaction::count());
    }

    public function test_a_line_is_either_in_or_out(): void
    {
        $line = fn (array $money) => ['bank_account' => 'First Bank', 'lines' => [['date' => '2026-12-05', 'description' => 'x'] + $money]];

        $this->refused('add_bank_lines', $line([]), 'not both');
        $this->refused('add_bank_lines', $line(['in' => 5, 'out' => 5]), 'not both');
        $this->refused('add_bank_lines', ['bank_account' => 'First Bank', 'lines' => [
            ['date' => '2027-01-05', 'description' => 'x', 'out' => 5],
        ]], 'not happened yet');
        $this->assertSame(0, BankTransaction::count());
    }

    // ── Sorting ─────────────────────────────────────────────────────────────

    public function test_looking_changes_nothing_and_the_figures_have_to_agree(): void
    {
        $this->lines();
        $grocer = ['bank_account' => 'First Bank', 'direction' => 'out', 'contains' => 'corner grocer', 'category' => 'Groceries'];

        $seen = $this->does('sort_bank_lines', $grocer);
        $this->assertSame([2, 500], [$seen['lines'], (int) $seen['total']]);
        $this->assertSame(0, Transaction::count());

        $this->refused('sort_bank_lines', $grocer + ['lines' => 3, 'total' => 500], 'fits 2 lines');
        $this->refused('sort_bank_lines', $grocer + ['lines' => 2, 'total' => 400], 'Rs 500.00');
        $this->assertSame(0, Transaction::count());

        $this->does('sort_bank_lines', $grocer + ['lines' => 2, 'total' => 500]);
        $this->assertSame(['pending'], Transaction::where('type', 'expense')->pluck('status')->unique()->all());
        $this->assertEqualsWithDelta(500, $this->balance('first_bank'), .01);
        $this->assertSame(2, BankTransaction::where('is_matched', true)->count());

        // Sent again, it finds nothing left to do.
        $this->refused('sort_bank_lines', $grocer + ['lines' => 2, 'total' => 500], 'No open line fits');
    }

    public function test_a_percent_sign_is_a_percent_sign(): void
    {
        $this->lines();

        $this->assertSame(0, $this->does('sort_bank_lines', [
            'bank_account' => 'First Bank', 'direction' => 'out', 'contains' => '%',
        ])['lines']);
    }

    public function test_income_goes_in_approved_when_asked(): void
    {
        $this->lines();
        $this->does('sort_bank_lines', [
            'bank_account' => 'First Bank', 'direction' => 'in', 'category' => 'Salary & Wages',
            'lines' => 1, 'total' => 5000, 'approve' => true,
        ]);

        $income = Transaction::sole();
        $this->assertSame(['income', 'approved', $this->owner->id], [$income->type, $income->status, $income->approved_by]);
    }

    /** What was typed in before the bank lines came must not count twice. */
    public function test_a_line_already_typed_in_is_left_open(): void
    {
        $this->lines();
        Transaction::create([
            'company_id' => $this->company->id, 'type' => 'expense', 'amount' => 300, 'date' => '2026-12-02',
            'category_id' => Category::where('company_id', $this->company->id)->where('name', 'Groceries')->value('id'),
            'particulars' => 'vegetables', 'payment_method' => 'cash', 'created_by_id' => $this->owner->id,
        ]);

        $seen = $this->does('sort_bank_lines', ['bank_account' => 'First Bank', 'direction' => 'out', 'contains' => 'grocer']);

        $this->assertSame([1, 200], [$seen['lines'], (int) $seen['total']]);
        $this->assertSame(1, $seen['typed_in_already']['lines']);
        $this->assertSame(300, (int) $seen['typed_in_already']['examples'][0]['amount']);
    }

    public function test_a_transfer_is_counted_once_whichever_side_is_sorted_first(): void
    {
        $this->lines();
        $this->does('add_bank_lines', ['bank_account' => 'Second Bank', 'lines' => [
            ['date' => '2026-12-05', 'description' => 'From first', 'in' => 1000, 'balance' => 1000],
        ]]);

        $out = $this->does('sort_bank_lines', [
            'bank_account' => 'First Bank', 'direction' => 'out', 'contains' => 'own transfer', 'transfer_with' => 'Second Bank',
            'lines' => 1, 'total' => 1000,
        ]);
        $this->does('sort_bank_lines', [
            'bank_account' => 'Second Bank', 'direction' => 'in', 'transfer_with' => 'First Bank', 'lines' => 1, 'total' => 1000,
        ]);

        $transfer = ContraEntry::sole();
        $this->assertSame(['first_bank', 'second_bank'], [$transfer->from_method, $transfer->to_method]);
        $this->assertSame(0, Transaction::count());
        $this->assertEqualsWithDelta(1000, $this->balance('second_bank'), .01);

        // The second account's line rests on the first one's transfer.
        $this->refused('undo_bank_lines', ['sort' => $out['sort'], 'lines' => 1], "other account's side");
        $this->assertSame(1, ContraEntry::count());
    }

    // ── Taking it back ──────────────────────────────────────────────────────

    public function test_a_sort_is_taken_back_whole_even_after_the_ledger_has_it(): void
    {
        $this->lines();
        $sort = $this->does('sort_bank_lines', [
            'bank_account' => 'First Bank', 'direction' => 'out', 'contains' => 'grocer', 'category' => 'Groceries', 'lines' => 2, 'total' => 500,
        ]);
        app(BackfillService::class)->backfillTransactions($this->company, $this->owner);
        $this->assertSame(2, JournalEntry::where('source_type', 'Transaction')->count());

        $this->refused('undo_bank_lines', ['sort' => $sort['sort'], 'lines' => 5], 'covers 2 lines');
        $this->does('undo_bank_lines', ['sort' => $sort['sort'], 'lines' => 2]);

        $this->assertSame([0, 0], [Transaction::count(), BankSort::count()]);
        $this->assertSame(0, BankTransaction::where('is_matched', true)->count());
        $this->assertSame(2, JournalEntry::where('is_reversed', true)->count());
        $this->assertEqualsWithDelta(1000, $this->balance('first_bank'), .01);
    }

    public function test_an_import_is_taken_back_only_while_nothing_rests_on_it(): void
    {
        $import = $this->lines()['import'];
        $sort = $this->does('sort_bank_lines', [
            'bank_account' => 'First Bank', 'direction' => 'in', 'category' => 'Salary & Wages', 'lines' => 1, 'total' => 5000,
        ]);

        $this->refused('undo_bank_lines', ['import' => $import, 'lines' => 4], 'already sorted');
        $this->does('undo_bank_lines', ['sort' => $sort['sort'], 'lines' => 1]);
        $this->does('undo_bank_lines', ['import' => $import, 'lines' => 4]);

        $this->assertSame(0, BankTransaction::count());
    }
}

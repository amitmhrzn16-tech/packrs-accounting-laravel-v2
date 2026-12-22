<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankMatch;
use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\ContraEntry;
use App\Models\Currency;
use App\Models\ImportBatch;
use App\Models\NcmCodTransfer;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\StatementPdf;
use Tests\TestCase;

/**
 * A statement goes in, each line is offered the entry it belongs to, and only a
 * person's yes makes it a match. Whatever they answer, the entries stay as they
 * were.
 */
class BankMatchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private BankAccount $bank;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = $this->user('Owner', 'super_admin');
        $this->company = $this->company('Kumari Express');
        $this->base = "/api/companies/{$this->company->id}/bank-reconciliation";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', CompanyModule::ACCOUNTING_MODULES, $this->admin,
        );
        CompanyUser::firstOrCreate(
            ['company_id' => $this->company->id, 'user_id' => $this->admin->id], ['role' => 'company_admin'],
        );

        $this->bank = $this->account('Laxmi Sunrise', '00112233441234');
        Sanctum::actingAs($this->admin);
    }

    private function user(string $name, string $role = 'user'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@bank-match.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function company(string $name): Company
    {
        return Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4, 'created_by_id' => $this->admin->id,
        ]);
    }

    private function account(string $name, string $number, ?Company $company = null): BankAccount
    {
        return BankAccount::create([
            'company_id' => ($company ?? $this->company)->id, 'account_name' => $name, 'bank_name' => $name,
            'account_number' => $number, 'opening_balance' => 0,
        ]);
    }

    private function line(string $date, string $text, float $debit, float $credit = 0, ?BankAccount $on = null): BankTransaction
    {
        $on ??= $this->bank;
        $batch = ImportBatch::firstOrCreate(
            ['company_id' => $on->company_id, 'file_name' => 'test.csv'],
            ['file_type' => 'csv', 'imported_by' => $this->admin->id],
        );

        return BankTransaction::create([
            'company_id' => $on->company_id, 'import_batch_id' => $batch->id, 'bank_account_id' => $on->id,
            'date' => $date, 'description' => $text, 'debit' => $debit, 'credit' => $credit, 'balance' => 0,
        ]);
    }

    private function cashout(string $vendor, string $number, float $amount, string $date = '2026-11-02', array $other = []): CodCashout
    {
        return CodCashout::create($other + [
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'reference_no' => $number,
            'date' => $date, 'total_cod_payment' => $amount, 'cashout_amount' => $amount,
            'payment_method' => 'laxmi_sunrise_bank', 'status' => 'completed', 'created_by' => $this->admin->id,
        ]);
    }

    private function review(array $query = []): array
    {
        return $this->getJson("{$this->base}/review?".http_build_query($query + [
            'bank_account_id' => $this->bank->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30',
        ]))->assertOk()->json();
    }

    private function confirm(array $matches, ?BankAccount $on = null)
    {
        return $this->postJson("{$this->base}/confirm", ['bank_account_id' => ($on ?? $this->bank)->id, 'matches' => $matches]);
    }

    private function for(CodCashout $cashout): array
    {
        return ['type' => 'cod_cashout', 'id' => $cashout->id];
    }

    // ── Suggesting ──────────────────────────────────────────────────────────

    public function test_a_statement_is_offered_its_matches_and_nothing_is_written(): void
    {
        $paid = $this->cashout('Glamglitz', '25480', 10000);
        $unpaid = $this->cashout('Poon', '25481', 700);
        $this->cashout('Cash Shop', '25482', 300, other: ['payment_method' => 'cash']);
        $first = $this->line('2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz (25480)', 10008);
        $again = $this->line('2026-11-04', 'CIPS/Glamglitz (25480)/Glamglitz (25480)', 10008);
        $other = $this->line('2026-11-05', 'CIPS/internet bill/internet', 2500);
        $before = DB::table('cod_cashouts')->orderBy('id')->get()->toArray();

        $review = $this->review();

        $states = collect($review['groups'])->keyBy('state');
        $this->assertSame([$first->id], array_column($states['certain']['lines'], 'id'));
        $this->assertSame('Glamglitz', $states['certain']['entries'][0]['title']);
        $this->assertEquals(10000, $states['certain']['entries'][0]['amount']);
        $this->assertSame([$again->id], array_column($states['repeat']['lines'], 'id'));
        $this->assertSame([$first->id], array_column($states['repeat']['earlier'], 'id'));
        $this->assertSame($paid->id, $states['repeat']['entries'][0]['id']);
        $this->assertSame([$other->id], array_column($review['unmatched'], 'id'));
        $this->assertSame([$unpaid->id], array_column($review['cashouts_without_payment'], 'id'));
        $this->assertSame(1, $review['summary']['certain']['lines']);

        $this->assertEquals($before, DB::table('cod_cashouts')->orderBy('id')->get()->toArray());
        $this->assertSame(0, BankTransaction::where('is_matched', true)->count());
        $this->assertSame(0, BankMatch::count());
    }

    public function test_a_settlement_on_a_day_no_statement_covers_is_not_called_unpaid(): void
    {
        $this->line('2026-11-01', 'a', 1);
        $this->line('2026-11-04', 'b', 1);
        $this->line('2026-11-20', 'c', 1);
        $this->line('2026-11-22', 'd', 1);
        $seen = $this->cashout('Tra', '1', 500, '2026-11-02');
        $this->cashout('Tra', '2', 500, '2026-11-10');
        $this->cashout('Tra', '3', 500, '2026-11-22');

        $review = $this->review();

        $this->assertSame([$seen->id], array_column($review['cashouts_without_payment'], 'id'));
        $this->assertSame([
            ['from' => '2026-11-01', 'to' => '2026-11-04'], ['from' => '2026-11-20', 'to' => '2026-11-22'],
        ], $review['statement_covers']);
    }

    public function test_only_what_the_bank_paid_of_a_mixed_settlement_counts(): void
    {
        $this->cashout('Lito', '25490', 1000, other: ['payment_method' => 'mixed', 'payment_lines' => [
            ['payment_method' => 'cash', 'amount' => 400], ['payment_method' => 'laxmi_sunrise_bank', 'amount' => 600],
        ]]);
        $this->line('2026-11-02', 'CIPS/Lito (25490)/Lito', 608);

        $group = $this->review()['groups'][0];

        $this->assertSame('certain', $group['state']);
        $this->assertEquals(600, $group['entries'][0]['amount']);
    }

    public function test_the_first_payment_is_found_even_before_the_dates_asked_for(): void
    {
        $this->cashout('Glamglitz', '25480', 10000, '2026-10-20');
        $first = $this->line('2026-10-20', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $this->line('2026-11-04', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);

        $groups = $this->review()['groups'];

        $this->assertCount(1, $groups);
        $this->assertSame('repeat', $groups[0]['state']);
        $this->assertSame([$first->id], array_column($groups[0]['earlier'], 'id'));
    }

    public function test_the_last_month_of_the_statement_opens_when_no_dates_are_given(): void
    {
        $this->line('2026-08-01', 'old', 5);
        $this->line('2026-11-20', 'new', 5);

        $review = $this->getJson("{$this->base}/review")->assertOk()->json();

        $this->assertSame('2026-11-20', $review['to']);
        $this->assertSame(['new'], array_column($review['unmatched'], 'description'));
        $this->getJson("{$this->base}/review?start_date=2026-01-01&end_date=2026-12-31")->assertStatus(422);
    }

    // ── Deciding ────────────────────────────────────────────────────────────

    public function test_confirming_marks_the_line_and_leaves_the_entry_alone(): void
    {
        $cashout = $this->cashout('Glamglitz', '25480', 10000, other: ['status' => 'pending']);
        $line = $this->line('2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $before = $cashout->fresh()->getAttributes();

        $this->confirm([['lines' => [$line->id], 'entries' => [$this->for($cashout)]]])
            ->assertOk()->assertJsonPath('confirmed', 1)->assertJsonPath('refused', []);

        $match = BankMatch::firstOrFail();
        $this->assertTrue($line->fresh()->is_matched);
        $this->assertSame($match->id, $line->fresh()->bank_match_id);
        $this->assertSame('Glamglitz 25480', $match->label);
        $this->assertEquals(8, $match->difference);
        $this->assertSame($this->admin->id, $match->confirmed_by);
        $this->assertSame($before, $cashout->fresh()->getAttributes());
        $this->assertSame([], $this->review()['groups']);

        // The list the page already shows says what it was matched to.
        $this->getJson("{$this->base}?is_matched=1")->assertOk()->assertJsonPath('data.0.bank_match.label', 'Glamglitz 25480');
    }

    public function test_a_match_can_be_taken_back(): void
    {
        $cashout = $this->cashout('Glamglitz', '25480', 10000);
        $line = $this->line('2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $this->confirm([['lines' => [$line->id], 'entries' => [$this->for($cashout)]]])->assertOk();
        $before = $cashout->fresh()->getAttributes();

        $this->deleteJson("{$this->base}/confirmed/".BankMatch::value('id'))->assertOk();

        $this->assertFalse($line->fresh()->is_matched);
        $this->assertNull($line->fresh()->bank_match_id);
        $this->assertSame(0, DB::table('bank_match_entries')->count());
        $this->assertSame($before, $cashout->fresh()->getAttributes());
        $this->assertSame('certain', $this->review()['groups'][0]['state']);
    }

    public function test_paying_twice_or_another_amount_wants_a_reason(): void
    {
        $cashout = $this->cashout('Glamglitz', '25480', 10000);
        $first = $this->line('2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $again = $this->line('2026-11-03', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $short = $this->line('2026-11-04', 'CIPS/Glamglitz/Glamglitz', 4000);
        $this->confirm([['lines' => [$first->id], 'entries' => [$this->for($cashout)]]])->assertOk();

        $this->assertSame('repeat', $this->review()['groups'][0]['state']);
        $refused = $this->confirm([['lines' => [$again->id], 'entries' => [$this->for($cashout)]]])->assertStatus(422);
        $this->assertStringContainsString('paid twice', $refused->json('message'));
        $refused = $this->confirm([['lines' => [$short->id], 'entries' => [$this->for($cashout)]]])->assertStatus(422);
        $this->assertStringContainsString('4,000.00', $refused->json('message'));
        $this->assertFalse($again->fresh()->is_matched);

        $this->confirm([['lines' => [$again->id], 'entries' => [$this->for($cashout)], 'note' => 'kept against the next one']])->assertOk();
        $this->assertSame('kept against the next one', BankMatch::where('note', '!=', null)->value('note'));
    }

    public function test_one_refusal_does_not_stop_the_rest(): void
    {
        $one = $this->cashout('Glamglitz', '25480', 10000);
        $two = $this->cashout('Poon', '25481', 700);
        $gone = $this->cashout('Tra', '25482', 900, other: ['status' => 'cancelled']);
        $lines = [
            $this->line('2026-11-02', 'a', 10008), $this->line('2026-11-02', 'b', 900), $this->line('2026-11-02', 'c', 708),
        ];

        $result = $this->confirm([
            ['lines' => [$lines[0]->id], 'entries' => [$this->for($one)]],
            ['lines' => [$lines[1]->id], 'entries' => [$this->for($gone)]],
            ['lines' => [$lines[2]->id], 'entries' => [$this->for($two)]],
            ['lines' => [$lines[0]->id], 'entries' => [$this->for($one)]],
        ])->assertOk();

        $this->assertSame(2, $result->json('confirmed'));
        $this->assertSame([1, 3], array_column($result->json('refused'), 'index'));
    }

    public function test_the_other_kinds_of_line(): void
    {
        $n = fn (string $id, float $amount) => NcmCodTransfer::create([
            'company_id' => $this->company->id, 'cod_id' => $id, 'transfer_date' => '2026-11-05', 'amount' => $amount,
        ]);
        [$n1, $n2] = [$n('COD1', 1000), $n('COD2', 500)];
        $deposit = ContraEntry::create([
            'company_id' => $this->company->id, 'date' => '2026-11-05', 'from_method' => 'cash',
            'to_method' => 'laxmi_sunrise_bank', 'amount' => 50000, 'created_by' => $this->admin->id,
        ]);
        $this->line('2026-11-05', 'CIPS/NCM COD/NEPAL CAN MOVE', 0, 1492);
        $this->line('2026-11-05', 'CASH DEPOSITED BY RAM', 0, 50000);
        $sent = $this->line('2026-11-05', 'CIPS/Tra (9)/Tra', 208);
        $back = $this->line('2026-11-06', 'Rev-CIPS/Tra (9)/Tra', 0, 208);

        $groups = $this->review()['groups'];
        $this->assertSame(['certain', 'certain', 'returned'], collect($groups)->pluck('state')->sort()->values()->all());

        $this->confirm(array_map(fn ($g) => [
            'lines' => array_column($g['lines'], 'id'),
            'entries' => array_map(fn ($e) => ['type' => $e['type'], 'id' => $e['id']], $g['entries']),
        ], $groups))->assertOk()->assertJsonPath('confirmed', 3);

        $this->assertSame(0, BankTransaction::where('is_matched', false)->count());
        $this->assertEqualsCanonicalizing([$n1->id, $n2->id, $deposit->id], DB::table('bank_match_entries')->pluck('entry_id')->all());
        $this->assertSame($sent->fresh()->bank_match_id, $back->fresh()->bank_match_id);
        $this->assertSame('unmatched', $n1->fresh()->match_status);
    }

    public function test_money_in_is_not_matched_to_money_out(): void
    {
        $cashout = $this->cashout('Glamglitz', '25480', 500);
        $in = $this->line('2026-11-02', 'x', 0, 500);

        $answer = $this->confirm([['lines' => [$in->id], 'entries' => [$this->for($cashout)], 'note' => 'sure']])->assertStatus(422);

        $this->assertStringContainsString('coming in', $answer->json('message'));
        $this->confirm([['lines' => [$in->id], 'entries' => []]])->assertStatus(422);
    }

    // ── Who may ─────────────────────────────────────────────────────────────

    public function test_another_companys_entries_and_lines_are_out_of_reach(): void
    {
        $other = $this->company('Girliyapa');
        $theirs = $this->account('Nabil', '9988776655', $other);
        $theirLine = $this->line('2026-11-02', 'x', 500, on: $theirs);
        $theirCashout = CodCashout::create([
            'company_id' => $other->id, 'vendor_name' => 'X', 'date' => '2026-11-02', 'cashout_amount' => 500,
            'payment_method' => 'bank', 'status' => 'completed', 'created_by' => $this->admin->id,
        ]);
        $mine = $this->line('2026-11-02', 'y', 500);

        $this->confirm([['lines' => [$mine->id], 'entries' => [$this->for($theirCashout)]]])->assertStatus(422);
        $this->confirm([['lines' => [$theirLine->id], 'entries' => [$this->for($this->cashout('Y', '7', 500))]]])->assertStatus(422);
        $this->confirm([['lines' => [$theirLine->id], 'entries' => []]], $theirs)->assertNotFound();
        $this->getJson("{$this->base}/review?bank_account_id={$theirs->id}")->assertNotFound();
        $this->assertSame(0, BankMatch::count());
    }

    public function test_seeing_is_not_confirming(): void
    {
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'accountant']);
        CompanyUserModule::create([
            'company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'bank_recon', 'action' => 'view',
        ]);
        $line = $this->line('2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz', 10008);
        $cashout = $this->cashout('Glamglitz', '25480', 10000);
        Sanctum::actingAs($clerk);

        $this->assertCount(1, $this->review()['groups']);
        $this->confirm([['lines' => [$line->id], 'entries' => [$this->for($cashout)]]])->assertForbidden();
    }

    // ── Uploading ───────────────────────────────────────────────────────────

    private function upload(string $name, string $content, ?BankAccount $to = null)
    {
        return $this->post("{$this->base}/import", [
            'file' => UploadedFile::fake()->createWithContent($name, $content),
            'bank_account_id' => ($to ?? $this->bank)->id,
        ], ['Accept' => 'application/json']);
    }

    public function test_the_banks_pdf_goes_in_and_comes_back_matched(): void
    {
        $this->cashout('Glamglitz', '25480', 10000);
        $rows = [
            ['2026-11-01', 'salin maharjan:IS-14198396-FPQR', 0.0, 12000.0, 13000.0],
            ['2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz (25480)/261102', 10008.0, 0.0, 2992.0],
        ];

        $this->upload('statement.pdf', StatementPdf::make($rows))->assertCreated()->assertJsonPath('transaction_count', 2);

        $certain = collect($this->review()['groups'])->firstWhere('state', 'certain');
        $this->assertSame('Glamglitz', $certain['entries'][0]['title']);
        $this->assertEquals(10008, $certain['lines'][0]['debit']);
    }

    public function test_a_statement_of_another_account_is_refused(): void
    {
        $pdf = StatementPdf::make([['2026-11-01', 'x', 0.0, 5.0, 5.0]]);

        $answer = $this->upload('statement.pdf', $pdf, $this->account('Nabil', '5555666677778888'))->assertStatus(422);

        $this->assertStringContainsString('1234', $answer->json('message'));
        $this->assertSame(0, BankTransaction::count());
        $this->assertSame(0, ImportBatch::count());
    }

    public function test_overlapping_statements_add_each_line_once(): void
    {
        $head = "date,description,debit,credit,balance\n";
        $a = "2026-11-01,Tea,50,0,950\n2026-11-01,Tea,50,0,900\n";
        $b = "2026-11-02,Paper,100,0,800\n";

        $this->upload('a.csv', $head.$a)->assertCreated()->assertJsonPath('transaction_count', 2);
        $this->upload('b.csv', $head.$a.$b)->assertCreated()
            ->assertJsonPath('transaction_count', 1)->assertJsonPath('already_there', 2);

        $this->assertSame(3, BankTransaction::count());
    }

    /** Some exports leave the balance out, and then two equal lines are two lines. */
    public function test_equal_lines_without_a_balance_are_counted_not_dropped(): void
    {
        $csv = "date,description,debit,credit\n2026-11-01,Tea,50,0\n2026-11-01,Tea,50,0\n";

        $this->upload('a.csv', $csv)->assertCreated()->assertJsonPath('transaction_count', 2);
        $this->upload('a.csv', $csv."2026-11-01,Tea,50,0\n")->assertCreated()
            ->assertJsonPath('transaction_count', 1)->assertJsonPath('already_there', 2);
    }
}

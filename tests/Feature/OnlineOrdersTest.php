<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\ImportBatch;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderSetting;
use App\Models\OnlinePayment;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\OnlineOrders\SheetRows;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Online orders: off until switched on, practice enters nothing, and live
 * enters each payment once, pending, however often it is read. All names and
 * numbers are made up.
 */
class OnlineOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['d', 'Customer Name', 'customer address', 'customer number', 'online', 'cod', 'product name', '', 'Delivery status', 'Invoice no.'];

    private Company $company;

    private User $owner;

    private Category $sales;

    private string $base;

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-10 09:00:00'); // 2:45 PM in Kathmandu.
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->owner = $this->user('Owner', 'super_admin');
        $this->company = Company::create([
            'name' => 'Shop Test', 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id, 'timezone' => 'Asia/Kathmandu',
        ]);
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', CompanyModule::ACCOUNTING_MODULES, $this->owner);
        CompanyUser::firstOrCreate(['company_id' => $this->company->id, 'user_id' => $this->owner->id], ['role' => 'company_admin']);
        $this->sales = Category::create(['company_id' => $this->company->id, 'name' => 'Sales of Goods Test', 'type' => 'income']);
        PaymentMethod::firstOrCreate(['company_id' => $this->company->id, 'key' => 'fonepay'], ['label' => 'Fonepay', 'is_active' => true]);
        $this->base = "/api/companies/{$this->company->id}";
        Sanctum::actingAs($this->owner);
    }

    private function at(string $utc): void
    {
        CarbonImmutable::setTestNow($utc);
        Carbon::setTestNow($utc);
    }

    private function user(string $name, string $role = 'viewer'): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name).'@online-orders.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function connect(): void
    {
        $script = $this->postJson("{$this->base}/online-orders/script", ['sheet' => 'https://docs.google.com/spreadsheets/d/1234567890abcdefghijklmnop/edit'])
            ->assertCreated()->json('script');
        preg_match("/KEY = '(oo_\w+)'/", $script, $m);
        $this->token = $m[1];
        $this->assertStringContainsString("SHEET = '1234567890abcdefghijklmnop'", $script);
        $this->assertStringNotContainsString('__', $script);
    }

    private function mode(string $mode, array $other = []): TestResponse
    {
        return $this->putJson("{$this->base}/online-orders/settings", $other + [
            'mode' => $mode, 'start_from' => '2026-12-01', 'category_id' => $this->sales->id, 'payment_method' => 'fonepay',
        ]);
    }

    private function live(): void
    {
        $this->connect();
        $this->mode('practice')->assertOk();
        $this->hand([], []);
        $this->mode('live')->assertOk();
    }

    /** @param list<array> $rows @param list<array> $mails */
    private function hand(array $rows, array $mails, string $tab = 'dec 2026'): array
    {
        return $this->withToken($this->token)->postJson('/api/online-orders/intake', [
            'everything' => true, 'tabs' => [['name' => $tab, 'values' => [self::HEAD, ...$rows]]], 'mails' => $mails,
        ])->assertOk()->json();
    }

    private function row(string $day, string $name, string $phone, float $online, float $cod = 0, string $status = '', string $invoice = ''): array
    {
        return [$day, $name, '', $phone, (string) $online, (string) $cod, 'Blue jacket', 'M', $status, $invoice];
    }

    /** @param string $at Kathmandu's clock */
    private function mail(string $at, float $amount, string $ref, string $payer = '980****000', string $remark = 'paid'): array
    {
        return [
            'from' => 'Fonepay <noreply@fonepay.com>', 'sent_at' => CarbonImmutable::parse($at, 'Asia/Kathmandu')->utc()->toIso8601String(),
            'text' => "PAYMENT Received Rs.{$amount} from {$payer} for RRN {$ref}, {$remark}. Download: x Watch: y Thank you.",
        ];
    }

    private function line(string $date, string $text, float $credit): BankTransaction
    {
        $bank = BankAccount::firstOrCreate(['company_id' => $this->company->id, 'account_name' => 'Bank'], ['bank_name' => 'Bank', 'account_number' => '00112233441234', 'opening_balance' => 0]);
        $batch = ImportBatch::firstOrCreate(['company_id' => $this->company->id, 'file_name' => 'test.csv'], ['file_type' => 'csv', 'imported_by' => $this->owner->id]);

        return BankTransaction::create(['company_id' => $this->company->id, 'import_batch_id' => $batch->id, 'bank_account_id' => $bank->id,
            'date' => $date, 'description' => $text, 'debit' => 0, 'credit' => $credit, 'balance' => 0]);
    }

    private function entries()
    {
        return Transaction::where('company_id', $this->company->id)->where('source', 'online_order')->orderBy('date')->orderBy('amount')->get();
    }

    // ── The switch ──────────────────────────────────────────────────────────

    public function test_off_reads_nothing_practice_enters_nothing_and_live_comes_after_practice(): void
    {
        $this->postJson('/api/online-orders/intake', ['ask' => true])->assertUnauthorized();
        $this->connect();
        $ask = fn () => $this->withToken($this->token)->postJson('/api/online-orders/intake', ['ask' => true])->assertOk()->json();
        $this->assertSame(['read' => false], $ask());
        $this->hand([$this->row('9 Dec', 'Asha', '9801234567', 500)], [$this->mail('2026-12-09 11:00', 500, 'A1')]);
        $this->assertSame(0, OnlineOrder::count() + OnlinePayment::count());

        $this->mode('live')->assertStatus(422);
        $this->mode('practice')->assertOk()->assertJsonPath('mode', 'practice');
        $this->assertSame('2026-12-01', $ask()['from']);
        $this->hand([$this->row('9 Dec', 'Asha', '9801234567', 500)], [$this->mail('2026-12-09 11:00', 500, 'A1')]);
        $this->assertSame([1, 1, 0], [OnlineOrder::count(), OnlinePayment::count(), Transaction::count()]);
        $this->getJson("{$this->base}/online-orders")->assertOk()->assertJsonPath('payments.to_enter.count', 1)->assertJsonPath('payments.entered.count', 0);
        // Everything has been read once, so from now on only the last days.
        $this->assertSame('2026-12-06', $ask()['from']);

        $this->mode('live', ['category_id' => null])->assertStatus(422);
        $this->mode('live')->assertOk();
        $this->assertSame(0, Transaction::count());
        $this->hand([$this->row('9 Dec', 'Asha', '9801234567', 500)], []);
        $this->assertCount(1, $this->entries());

        $this->mode('off')->assertOk();
        $this->hand([], [$this->mail('2026-12-10 11:00', 900, 'A2')]);
        $this->assertSame(1, OnlinePayment::count());
        // A new script stops the old one.
        $old = $this->token;
        $this->connect();
        $this->withToken($old)->postJson('/api/online-orders/intake', ['ask' => true])->assertUnauthorized();
    }

    public function test_who_may_see_it_and_who_may_switch_it(): void
    {
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'viewer']);
        Sanctum::actingAs($clerk);
        $this->getJson("{$this->base}/online-orders")->assertForbidden();
        foreach (['view', 'edit'] as $action) {
            CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'online_orders', 'action' => $action]);
        }
        Sanctum::actingAs($clerk->fresh());
        $this->getJson("{$this->base}/online-orders")->assertOk()->assertJsonMissingPath('settings.token_hash');
        $this->mode('practice')->assertForbidden();
        $this->postJson("{$this->base}/online-orders/script", ['sheet' => 'https://docs.google.com/spreadsheets/d/1234567890abcdefghijklmnop'])->assertForbidden();
    }

    // ── Entering ────────────────────────────────────────────────────────────

    public function test_each_payment_is_one_pending_entry_however_often_it_is_read(): void
    {
        $this->live();
        $rows = [
            $this->row('8 Dec', 'Asha Rai', '9801234567', 500, 1200),
            $this->row('', 'Bina', '9841111222', 700),
            $this->row('9 Dec', 'Chandra', '9860000111', 700),
        ];
        $mails = [$this->mail('2026-12-08 11:00', 500, 'A1', '980****567'), $this->mail('2026-12-08 12:00', 700, 'A2', '984****222'), $this->mail('2026-12-09 09:00', 700, 'A3', '911****999')];
        $this->assertSame(3, $this->hand($rows, [...$mails, ...$mails])['entered']);
        $this->assertSame(0, $this->hand($rows, $mails)['entered']);
        // Rows moved, one put in between.
        $this->hand([$rows[2], $this->row('8 Dec', 'Dipa', '9811111111', 0, 900), $rows[0], $this->row('8 Dec', 'Bina', '9841111222', 700)], $mails);

        $entries = $this->entries();
        $this->assertCount(3, $entries);
        $this->assertSame(['pending'], $entries->pluck('status')->unique()->all());
        $this->assertSame([$this->sales->id], $entries->pluck('category_id')->unique()->all());
        $this->assertSame('Online sale: Asha Rai, Blue jacket M. COD on the same order: 1,200', $entries->firstWhere('reference_no', 'A1')->particulars);
        $this->assertSame('Online sale: Bina, Blue jacket M', $entries->firstWhere('reference_no', 'A2')->particulars);
        $this->assertSame('Online sale: Chandra (likely, please check), Blue jacket M', $entries->firstWhere('reference_no', 'A3')->particulars);
        $this->assertSame('2026-12-09', $entries->firstWhere('reference_no', 'A3')->date->toDateString());

        // COD is not in the books.
        $this->assertSame(1900.0, (float) Transaction::sum('amount'));

        $likely = OnlinePayment::where('reference', 'A3')->sole();
        $this->postJson("{$this->base}/online-orders/payments/{$likely->id}/right")->assertOk();
        $this->assertSame('Online sale: Chandra, Blue jacket M', $this->entries()->firstWhere('reference_no', 'A3')->particulars);
    }

    public function test_a_payment_waits_an_hour_for_its_customer_and_the_name_is_filled_in_later(): void
    {
        $this->live();
        $mail = $this->mail('2026-12-10 14:30', 500, 'A1', '980****567');
        $this->hand([], [$mail]);
        $this->assertCount(0, $this->entries());

        $this->at('2026-12-10 10:00:00');
        $this->hand([], []);
        $this->assertSame('Online sale: customer not found. Customer wrote: paid', $this->entries()->sole()->particulars);

        $this->hand([$this->row('10 Dec', 'Asha', '9801234567', 500)], []);
        $this->assertSame('Online sale: Asha, Blue jacket M', $this->entries()->sole()->particulars);
    }

    public function test_what_a_person_did_to_an_entry_stays(): void
    {
        $this->live();
        $mails = [$this->mail('2026-12-08 11:00', 100, 'A1'), $this->mail('2026-12-08 11:05', 200, 'A2'), $this->mail('2026-12-08 11:10', 300, 'A3')];
        $this->hand([], $mails);
        [$deleted, $approved, $worded] = $this->entries()->all();
        $deleted->delete();
        $approved->update(['status' => 'approved']);
        $worded->update(['particulars' => 'Gift voucher']);
        $was = $approved->fresh()->particulars;

        $this->hand([$this->row('8 Dec', 'Asha', '9801234567', 100), $this->row('8 Dec', 'Bina', '9801234568', 200), $this->row('8 Dec', 'Chandra', '9801234569', 300)], $mails);
        $this->assertCount(2, $this->entries());
        $this->assertSame($was, $approved->fresh()->particulars);
        $this->assertSame('Gift voucher', $worded->fresh()->particulars);
    }

    public function test_a_payment_somebody_typed_in_is_not_entered_again(): void
    {
        $this->live();
        Transaction::create(['company_id' => $this->company->id, 'type' => 'income', 'amount' => 500, 'category_id' => $this->sales->id, 'date' => '2026-12-08',
            'payment_method' => 'fonepay', 'reference_no' => 'A1', 'created_by_id' => $this->owner->id]);
        $this->hand([], [$this->mail('2026-12-08 11:00', 500, 'A1')]);
        $this->assertSame(1, Transaction::count());
    }

    public function test_only_fonepays_own_mail_counts(): void
    {
        $this->live();
        $fake = $this->mail('2026-12-08 11:00', 9000, 'F1');
        $this->hand([], [['from' => 'noreply@fonepay.com.evil.test'] + $fake, ['from' => '"noreply@fonepay.com" <x@evil.test>'] + $fake]);
        $this->assertSame(0, OnlinePayment::count());
        $answer = $this->hand([], [['text' => 'Your statement is ready'] + $fake]);
        $this->assertSame(1, $answer['unread_mails']);
        $this->assertStringContainsString('could not be read', $answer['note']);
    }

    // ── The bank's lump ─────────────────────────────────────────────────────

    public function test_the_statement_lump_is_matched_to_the_payments_and_never_an_entry_too(): void
    {
        $this->live();
        // 4 PM and 8 PM on the 7th come with the 8th's first lump.
        $this->hand([], [$this->mail('2026-12-07 16:00', 500, 'A1'), $this->mail('2026-12-07 20:00', 700, 'A2'), $this->mail('2026-12-08 11:00', 900, 'A3')]);
        $line = $this->line('2026-12-08', 'Online Payment Via Fonepay', 1200);
        $other = $this->line('2026-12-08', 'Online Payment Via Fonepay', 950);
        $third = $this->line('2026-12-08', 'Online Payment Via Fonepay', 900);

        $this->hand([], []);
        $this->assertTrue($line->fresh()->is_matched);
        $this->assertTrue($third->fresh()->is_matched);
        $this->assertFalse($other->fresh()->is_matched);
        $this->assertSame(3, Transaction::count());
        $this->hand([], []);
        $this->assertFalse($other->fresh()->is_matched);
    }

    public function test_adding_the_lump_as_income_is_refused_when_its_payments_are_entries(): void
    {
        $this->live();
        $this->hand([], [$this->mail('2026-12-07 16:00', 500, 'A1'), $this->mail('2026-12-07 20:00', 700, 'A2')]);
        $line = $this->line('2026-12-08', 'Online Payment Via Fonepay', 1200);
        $convert = fn (BankTransaction $l) => $this->postJson("{$this->base}/bank-reconciliation/{$l->id}/convert", ['type' => 'income', 'category_id' => $this->sales->id]);
        $convert($line)->assertStatus(422);
        $this->assertTrue($line->fresh()->is_matched);
        $this->assertSame(1200.0, (float) Transaction::sum('amount'));

        $convert($this->line('2026-12-08', 'Online Payment Via Fonepay', 640))->assertCreated();
        $convert($this->line('2026-12-08', 'COD from the courier', 1200))->assertCreated();
    }

    public function test_a_lump_entered_from_the_statement_before_is_not_entered_again(): void
    {
        $this->live();
        Transaction::create(['company_id' => $this->company->id, 'type' => 'income', 'amount' => 1200, 'category_id' => $this->sales->id, 'date' => '2026-12-08',
            'particulars' => 'Online Payment Via Fonepay', 'payment_method' => 'fonepay', 'created_by_id' => $this->owner->id, 'source' => 'bank_reconciliation']);
        $this->hand([], [$this->mail('2026-12-07 16:00', 500, 'A1'), $this->mail('2026-12-07 20:00', 700, 'A2'), $this->mail('2026-12-08 11:00', 900, 'A3')]);
        $this->assertSame(['A3'], $this->entries()->pluck('reference_no')->all());
        $this->getJson("{$this->base}/online-orders")->assertJsonPath('payments.from_statement.count', 2);
    }

    // ── The sheet ───────────────────────────────────────────────────────────

    public function test_cod_waits_beside_the_books_until_the_courier_pays(): void
    {
        $this->live();
        $rows = [
            $this->row('2 Dec', 'Asha', '9801234567', 0, 1000, 'Invoiced', '27157'), $this->row('2 Dec', 'Bina', '9801234568', 0, 500, 'Invoiced', '27157'),
            $this->row('3 Dec', 'Chandra', '9801234569', 0, 800, 'Invoiced', '27308'), $this->row('4 Dec', 'Dipa', '9801234560', 0, 700, 'Delivered // call first'),
            $this->row('5 Dec', 'Esha', '9801234561', 0, 600, 'In Transit'), $this->row('5 Dec', 'Fina', '9801234562', 0, 400, 'Return Delivered'),
            $this->row('5 Dec', 'Gita', '9801234563', 0, 300, 'Indrive'),
        ];
        $this->hand($rows, []);
        $page = fn () => $this->getJson("{$this->base}/online-orders")->assertOk()->json();
        $cod = $page()['cod'];
        $this->assertEquals([3000, 600, 400, 300], [$cod['owed']['amount'], $cod['on_the_way']['amount'], $cod['returned']['amount'], $cod['not_courier']['amount']]);
        $this->assertSame(0, Transaction::count());

        CodCashout::create(['company_id' => $this->company->id, 'reference_no' => '27157', 'vendor_name' => 'Courier', 'date' => '2026-12-09', 'status' => 'completed',
            'collection_amount' => 1500, 'cashout_amount' => 1400, 'created_by' => $this->owner->id]);
        $this->hand($rows, []);
        $this->assertEquals([1500, 1500], [$page()['cod']['owed']['amount'], $page()['cod']['paid']['amount']]);

        $this->putJson("{$this->base}/online-orders/invoices/27308", ['paid' => true])->assertOk();
        $this->assertEquals(700, $page()['cod']['owed']['amount']);
        $this->putJson("{$this->base}/online-orders/invoices/27308", ['paid' => false])->assertOk();
        $this->putJson("{$this->base}/online-orders/invoices/27157", ['paid' => false])->assertOk();
        $this->assertEquals(1500, $page()['cod']['owed']['amount']);
        $this->putJson("{$this->base}/online-orders/invoices/99999", ['paid' => true])->assertNotFound();
    }

    public function test_a_corrected_row_never_counts_twice_and_a_sheet_cut_short_changes_nothing(): void
    {
        $this->live();
        $rows = array_map(fn ($i) => $this->row('8 Dec', "Customer {$i}", '98000000'.(10 + $i), 0, 100), range(1, 20));
        $this->hand($rows, []);
        $rows[0][3] = '9811111111';
        $rows[1][5] = '150';
        $this->hand($rows, []);
        $this->assertSame([20, 2050.0], [OnlineOrder::count(), (float) OnlineOrder::sum('cod')]);

        $answer = $this->hand(array_slice($rows, 0, 5), []);
        $this->assertStringContainsString('far fewer', $answer['note']);
        $this->assertSame(20, OnlineOrder::count());
        $this->getJson("{$this->base}/online-orders")->assertJsonPath('settings.can_accept_short', true);
        $this->postJson("{$this->base}/online-orders/accept-short")->assertOk();
        $this->hand(array_slice($rows, 0, 5), []);
        $this->assertSame(5, OnlineOrder::count());
        $this->assertFalse(OnlineOrderSetting::sole()->accept_short);
    }

    public function test_the_list_to_check_and_dates_that_run_ahead(): void
    {
        $this->live();
        $this->hand([
            $this->row('8 Dec', 'No mail', '9801234567', 1500), $this->row('29 Dec', 'Ahead', '9801234568', 250),
        ], [$this->mail('2026-12-10 12:00', 250, 'A1', '980****568'), $this->mail('2026-12-09 12:00', 333, 'A2', remark: 'red')]);
        $page = $this->getJson("{$this->base}/online-orders")->json();
        $this->assertSame(['No mail'], array_column($page['check']['no_mail'], 'customer'));
        $this->assertSame(['red'], array_column($page['check']['nobody'], 'remark'));
        $this->assertSame('2026-12-10', OnlineOrder::where('customer', 'Ahead')->sole()->ordered_on->toDateString());
        $this->assertTrue(OnlinePayment::where('reference', 'A1')->sole()->sure);
    }

    public function test_decembers_tab_read_in_january_stays_in_december(): void
    {
        $this->live();
        $this->at('2027-01-04 09:00:00');
        $this->hand([$this->row('30 Dec', 'Asha', '9801234567', 500)], []);
        $this->assertSame('2026-12-30', OnlineOrder::sole()->ordered_on->toDateString());
    }

    // ── Refunds ─────────────────────────────────────────────────────────────

    private function refunded(string $name, string $phone, float $online, string $note): array
    {
        $row = $this->row('8 Dec', $name, $phone, $online);
        $row[7] = $note;

        return $row;
    }

    private function refund(string $ref, float $amount): TestResponse
    {
        return $this->putJson("{$this->base}/online-orders/payments/".OnlinePayment::where('reference', $ref)->sole()->id.'/refund', ['refund' => $amount]);
    }

    private function paidBack(string $ref, ?string $on): TestResponse
    {
        return $this->putJson("{$this->base}/online-orders/payments/".OnlinePayment::where('reference', $ref)->sole()->id.'/paid-back', ['on' => $on]);
    }

    /** @return array<string, array{string, float, string}> category, amount and type by reference */
    private function books(): array
    {
        return Transaction::where('company_id', $this->company->id)->with('category')->orderBy('reference_no')->get()
            ->mapWithKeys(fn (Transaction $t) => [$t->reference_no => [$t->category->name, (float) $t->amount, $t->type]])->all();
    }

    public function test_the_sheets_words_for_a_refund(): void
    {
        $now = CarbonImmutable::now('Asia/Kathmandu');
        $read = fn (string $goods, string $note = '', float $online = 3000) => SheetRows::read([self::HEAD, ['8 Dec', 'Asha', '', '9801234567', (string) $online, '0', $goods, $note, '', '']], $now, 'dec 2026')[0];
        foreach ([
            ['paid 2700 extra 1. blue top', '', 2700.0], ['1.850 hat', '200 NEED TO REFUND', 200.0], ['1. 600 REFUND 2. green top', '', 600.0],
            ['2. 1650 REFUND (UPDATED)', '', 1650.0], ['bow 1650 green', 'refund', null], ['black bag', '9000 refund', null], ['top', 'refund sent qr in group', null], ['refund (sent)', '', null], ['top 1900', 'refund', null],
        ] as [$goods, $note, $hint]) {
            $row = $read($goods, $note);
            $this->assertSame([true, $hint], [$row['refund_noted'], $row['refund_hint']], "{$goods} {$note}");
        }
        foreach (['2 extra socks', 'left amt paid', 'top 1500'] as $goods) {
            $this->assertFalse($read($goods)['refund_noted'], $goods);
        }
    }

    public function test_a_payment_with_a_refund_waits_and_only_the_rest_is_a_sale(): void
    {
        $this->live();
        $rows = [$this->refunded('Asha', '9801234567', 3000, 'paid 2700 extra'), $this->refunded('Bina', '9841111222', 800, 'refund'),
            $this->refunded('Chandra', '9860000111', 500, 'refund?'), $this->row('8 Dec', 'Dipa', '9811111111', 400)];
        $mails = [$this->mail('2026-12-08 11:00', 3000, 'A1', '980****567'), $this->mail('2026-12-08 11:05', 800, 'A2', '984****222'),
            $this->mail('2026-12-08 11:10', 500, 'A3', '986****111'), $this->mail('2026-12-08 11:15', 400, 'A4', '981****111')];
        $this->assertSame(1, $this->hand($rows, $mails)['entered']);
        $this->assertSame(['A4'], array_keys($this->books()));
        $page = $this->getJson("{$this->base}/online-orders")->assertOk()->json();
        $this->assertSame([3, 3], [$page['refunds']['open']['count'], $page['payments']['waiting']['count']]);
        $this->assertEquals([2700, null, null], array_column(collect($page['refunds']['list'])->sortBy('customer')->values()->all(), 'refund_hint'));

        $this->refund('A1', 3001)->assertStatus(422);
        $this->refund('A1', -1)->assertStatus(422);
        $this->paidBack('A1', '2026-12-09')->assertStatus(422);
        $this->refund('A1', 2700)->assertOk()->assertJsonPath('refund', 2700);
        $this->refund('A2', 800)->assertOk();
        $this->refund('A3', 0)->assertOk();
        // Saying it enters nothing by itself; the next reading does, once.
        $this->assertCount(1, $this->books());
        $this->assertSame(3, $this->hand($rows, $mails)['entered']);
        $this->assertSame(0, $this->hand($rows, $mails)['entered']);
        $sales = 'Sales of Goods Test';
        $held = 'Customer money to pay back';
        $expected = ['A1' => [$sales, 300.0, 'income'], 'A1-R' => [$held, 2700.0, 'income'], 'A2-R' => [$held, 800.0, 'income'], 'A3' => [$sales, 500.0, 'income'], 'A4' => [$sales, 400.0, 'income']];
        $this->assertSame($expected, $this->books());
        $this->assertSame(['pending'], Transaction::pluck('status')->unique()->all());
        $page = $this->getJson("{$this->base}/online-orders")->json();
        $this->assertEquals([4, 4700, 0], [$page['payments']['entered']['count'], $page['payments']['entered']['amount'], $page['payments']['to_enter']['count']]);
        $this->assertEquals(3500, $page['refunds']['to_pay']['amount']);

        // Paid back: one expense, on that day, however often it is read or pressed.
        $this->paidBack('A1', '2026-12-09')->assertOk();
        $this->paidBack('A1', '2026-12-10')->assertOk();
        $this->hand($rows, $mails);
        $this->assertSame($expected + ['A1-P' => ['Paid back to customers', 2700.0, 'expense']], collect($this->books())->sortKeys()->pipe(fn ($b) => array_merge(array_flip([...array_keys($expected), 'A1-P']), $b->all())));
        $this->assertSame('2026-12-10', Transaction::where('reference_no', 'A1-P')->sole()->date->toDateString());
        $this->refund('A1', 100)->assertStatus(422);
        $this->paidBack('A1', null)->assertOk();
        $this->assertSame($expected, $this->books());
        $this->hand($rows, $mails);
        $this->assertSame($expected, $this->books());
    }

    public function test_practice_keeps_the_answers_and_enters_nothing(): void
    {
        $this->connect();
        $this->mode('practice')->assertOk();
        $rows = [$this->refunded('Asha', '9801234567', 3000, 'paid 2700 extra')];
        $mails = [$this->mail('2026-12-08 11:00', 3000, 'A1', '980****567')];
        $this->hand($rows, $mails);
        $this->refund('A1', 2700)->assertOk();
        $this->paidBack('A1', '2026-12-09')->assertOk();
        $this->assertSame(0, Transaction::count());
        $this->mode('live')->assertOk();
        $this->hand($rows, $mails);
        $this->assertSame(['A1', 'A1-P', 'A1-R'], array_keys($this->books()));
    }

    public function test_a_refund_noted_after_the_entry_corrects_it_only_while_it_is_pending(): void
    {
        $this->live();
        $mails = [$this->mail('2026-12-08 11:00', 3000, 'A1', '980****567'), $this->mail('2026-12-08 11:05', 800, 'A2', '984****222'), $this->mail('2026-12-08 11:10', 600, 'A3', '986****111')];
        $this->hand([$this->row('8 Dec', 'Asha', '9801234567', 3000), $this->row('8 Dec', 'Bina', '9841111222', 800), $this->row('8 Dec', 'Chandra', '9860000111', 600)], $mails);
        Transaction::where('reference_no', 'A2')->sole()->update(['status' => 'approved']);
        $rows = [$this->refunded('Asha', '9801234567', 3000, 'paid 2700 extra'), $this->refunded('Bina', '9841111222', 800, 'refund'), $this->refunded('Chandra', '9860000111', 600, 'refund')];
        $this->hand($rows, $mails);
        $this->assertCount(3, $this->books());

        $this->refund('A1', 2700)->assertOk()->assertJsonPath('sale_whole', false);
        $this->refund('A1', 2500)->assertOk();
        $this->refund('A2', 800)->assertOk()->assertJsonPath('sale_whole', true);
        $this->refund('A3', 600)->assertOk();
        $this->hand($rows, $mails);
        $books = $this->books();
        $this->assertSame([500.0, 2500.0, 800.0, 600.0], [$books['A1'][1], $books['A1-R'][1], $books['A2'][1], $books['A3-R'][1]]);
        $this->assertCount(4, $books);
        // No refund after all: whole again, once.
        $this->refund('A1', 0)->assertOk();
        $this->refund('A3', 0)->assertOk();
        $this->hand($rows, $mails);
        $books = $this->books();
        $this->assertSame([3000.0, 800.0, 600.0], [$books['A1'][1], $books['A2'][1], $books['A3'][1]]);
        $this->assertCount(3, $books);

        $this->paidBack('A2', '2026-12-10')->assertOk();
        $this->assertSame(['Paid back to customers', 800.0, 'expense'], $this->books()['A2-P']);
    }

    public function test_the_banks_lump_still_matches_a_payment_that_was_split(): void
    {
        $this->live();
        $rows = [$this->refunded('Asha', '9801234567', 500, '200 refund'), $this->refunded('Bina', '9841111222', 700, 'refund')];
        $this->hand($rows, [$this->mail('2026-12-07 16:00', 500, 'A1', '980****567'), $this->mail('2026-12-07 20:00', 700, 'A2', '984****222')]);
        $line = $this->line('2026-12-08', 'Online Payment Via Fonepay', 1200);
        $this->hand($rows, []);
        $this->assertFalse($line->fresh()->is_matched);
        $this->refund('A1', 200)->assertOk();
        $this->refund('A2', 700)->assertOk();
        $this->hand($rows, []);
        $this->assertTrue($line->fresh()->is_matched);
        $this->assertSame(1200.0, (float) Transaction::sum('amount'));
        // On a bank line now, so the split stays as it is.
        $this->refund('A1', 100)->assertStatus(422);
        $this->hand($rows, []);
        $this->assertSame(['A1', 'A1-R', 'A2-R'], array_keys($this->books()));
    }

    public function test_a_refund_needs_the_right_to_edit_income_and_this_company(): void
    {
        $this->live();
        $this->hand([$this->refunded('Asha', '9801234567', 500, 'refund')], [$this->mail('2026-12-08 11:00', 500, 'A1', '980****567')]);
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'viewer']);
        CompanyUserModule::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'online_orders', 'action' => 'view']);
        Sanctum::actingAs($clerk->fresh());
        $this->refund('A1', 100)->assertForbidden();
        $this->paidBack('A1', '2026-12-09')->assertForbidden();
        $this->assertNull(OnlinePayment::sole()->refund);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\JournalEntry;
use App\Models\NcmCodTransfer;
use App\Models\NcmConfig;
use App\Models\PaymentMethod;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\BackfillService;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Ncm\NcmClient;
use App\Services\Ncm\NcmTransferBooks;
use App\Services\Ncm\PortalNcmClient;
use App\Services\PaymentBalanceService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * NCM's COD transfers going into the books by themselves.
 *
 * The figures are the live account's, November 2026: how the office types a
 * transfer (one COD collection, one "ncm charges" expense, whole rupees), the
 * charge that was never typed, the one typed with its neighbour's amount, and
 * the transfer that carried a rebate.
 */
class NcmTransferBooksTest extends TestCase
{
    use RefreshDatabase;

    private const BANK = 'laxmi_sunrise_bank';

    private Company $company;

    private User $admin;

    private Staff $ncm;

    private NcmConfig $config;

    private Category $chargeCategory;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->admin = User::create([
            'name' => 'Owner', 'email' => 'ncm-books@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->company = Company::create([
            'name' => 'Packrs Courier',
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'),
            'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'created_by_id' => $this->admin->id,
        ]);
        $this->base = "/api/companies/{$this->company->id}";

        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision(
            $this->company, 'logistics', ['banking', 'cod_cashout'], $this->admin,
        );
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role' => 'company_admin',
        ]);
        foreach (['ncm', 'daily_cash', 'expenses', 'cod_cashout', 'reports'] as $module) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $module],
                ['enabled' => true],
            );
        }
        PaymentMethod::create([
            'company_id' => $this->company->id, 'key' => self::BANK,
            'label' => 'Laxmi Sunrise Bank', 'opening_balance' => 50_000, 'is_active' => true,
        ]);

        $this->ncm = Staff::create([
            'company_id' => $this->company->id, 'name' => 'Nepal Can Move',
            'position' => 'partner', 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        $this->chargeCategory = Category::create([
            'company_id' => $this->company->id, 'type' => 'expense', 'name' => 'NCM Delivery Charge',
        ]);
        $this->config = NcmConfig::create([
            'company_id' => $this->company->id,
            'environment' => 'production',
            'base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'p4ss',
            'sync_enabled' => true,
        ]);

        // What tells the app which account NCM pays into: the last one typed.
        $this->typedCollection('2026-10-01', 1_000);

        Sanctum::actingAs($this->admin, ['*']);
    }

    private function transfer(string $codId, string $date, float $cod, float $charge, float $credit = 0, ?float $paid = null): NcmCodTransfer
    {
        $net = round($cod - $charge + $credit, 2);

        return NcmCodTransfer::create([
            'company_id' => $this->company->id,
            'cod_id' => $codId,
            'transfer_date' => $date,
            'orders_count' => 200,
            'amount' => $paid ?? $net,
            'match_status' => 'unmatched',
            'details_synced_at' => now(),
            'statement_orders' => 200,
            'statement_cod' => $cod,
            'statement_charge' => $charge,
            'statement_credit' => $credit,
            'statement_net' => $net,
        ]);
    }

    private function typedCollection(string $date, float $amount, string $status = 'approved'): DailyCashPayment
    {
        return DailyCashPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->ncm->id,
            'date' => $date, 'amount' => $amount, 'category' => 'COD collection',
            'payment_method' => self::BANK, 'status' => $status, 'created_by' => $this->admin->id,
        ]);
    }

    private function typedCharge(string $date, float $amount, string $status = 'pending'): Transaction
    {
        return Transaction::create([
            'company_id' => $this->company->id, 'type' => 'expense', 'amount' => $amount,
            'category_id' => $this->chargeCategory->id, 'particulars' => 'ncm charges',
            'date' => $date, 'payment_method' => self::BANK, 'staff_id' => $this->ncm->id,
            'source' => 'manual', 'status' => $status, 'created_by_id' => $this->admin->id,
        ]);
    }

    private function enter(string $from = '2026-11-01', string $to = '2026-11-30', array $more = [])
    {
        return $this->postJson("{$this->base}/ncm/cod-transfers/enter", ['from' => $from, 'to' => $to] + $more);
    }

    private function state(NcmCodTransfer $t): array
    {
        return app(NcmTransferBooks::class)->state($this->company->id, '2026-11-01', '2026-11-30')[$t->id];
    }

    private function automaticCount(): int
    {
        return DailyCashPayment::where('reference_no', 'like', 'COD%')->count()
            + Transaction::where('source', NcmTransferBooks::SOURCE)->count();
    }

    // ── Entering ────────────────────────────────────────────────────────────

    public function test_a_transfer_goes_in_as_a_pending_collection_and_a_pending_charge(): void
    {
        $t = $this->transfer('COD981326', '2026-11-29', 92_416, 13_519.45);

        $this->enter()->assertOk()->assertJson(['transfers' => 1, 'entries' => 2]);

        $cash = DailyCashPayment::where('reference_no', 'COD981326')->sole();
        $this->assertSame('COD collection', $cash->category);
        $this->assertSame('92416.00', $cash->amount);
        $this->assertSame('pending', $cash->status);
        $this->assertSame($this->ncm->id, $cash->staff_id);
        $this->assertSame(self::BANK, $cash->payment_method);
        $this->assertSame('2026-11-29', $cash->date->toDateString());

        $charge = Transaction::where('reference_no', 'COD981326')->sole();
        $this->assertSame('expense', $charge->type);
        $this->assertSame('13519.45', $charge->amount);
        $this->assertSame('pending', $charge->status);
        $this->assertSame($this->chargeCategory->id, $charge->category_id);
        $this->assertSame('ncm cod charges COD981326', $charge->particulars);

        // To the paisa, what NCM sent.
        $this->assertSame(
            (int) round($t->amount * 100),
            (int) round($cash->amount * 100) - (int) round($charge->amount * 100),
        );
    }

    /** The COD belongs to the vendors, so none of it may show as earnings. */
    public function test_the_cod_is_never_entered_as_income(): void
    {
        $this->transfer('COD981326', '2026-11-29', 92_416, 13_519);
        $this->enter()->assertOk();

        $this->assertSame(0, Transaction::where('type', 'income')->count());
    }

    public function test_entering_again_adds_nothing(): void
    {
        $this->transfer('COD981326', '2026-11-29', 92_416, 13_519);
        $this->transfer('COD981325', '2026-11-29', 238_634, 37_471);

        $this->enter()->assertOk()->assertJson(['transfers' => 2, 'entries' => 4]);
        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'entries' => 0, 'in_books' => 2]);

        $this->assertSame(4, $this->automaticCount());
    }

    public function test_a_rebate_is_its_own_income_and_the_three_add_up_to_what_was_paid(): void
    {
        $t = $this->transfer('COD953736', '2026-11-05', 256_520, 36_691, 301_572.12);

        $this->enter()->assertOk()->assertJson(['transfers' => 1, 'entries' => 3]);

        $rebate = Transaction::where('type', 'income')->sole();
        $this->assertSame('301572.12', $rebate->amount);
        $this->assertSame('NCM rebate', $rebate->category->name);
        $this->assertSame('pending', $rebate->status);
        $this->assertEqualsWithDelta(521_401.12, (float) $t->amount, 0.001);
        $this->assertSame(NcmTransferBooks::IN_BOOKS, $this->state($t)['status']);
    }

    public function test_a_transfer_without_its_statement_waits(): void
    {
        $t = $this->transfer('COD1', '2026-11-05', 100, 10);
        $t->update(['statement_net' => null, 'statement_cod' => null, 'statement_charge' => null, 'statement_credit' => null]);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'waiting' => 1]);
        $this->assertSame(0, $this->automaticCount());
    }

    public function test_a_statement_that_does_not_add_up_to_the_payment_is_left_for_a_person(): void
    {
        $t = $this->transfer('COD1', '2026-11-05', 100_000, 10_000, 0, 89_999.99);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);
        $this->assertFalse($this->state($t)['can_force']);

        // Not even by name.
        $this->enter(more: ['ids' => [$t->id], 'anyway' => true])->assertOk();
        $this->assertSame(0, $this->automaticCount());
    }

    // ── Beside what is typed by hand ────────────────────────────────────────

    public function test_a_transfer_typed_by_hand_is_not_entered_again_and_is_not_touched(): void
    {
        $t = $this->transfer('COD950237', '2026-11-03', 247_919, 37_388.95);
        $cash = $this->typedCollection('2026-11-03', 247_919);
        // Whole rupees, and typed the next day.
        $charge = $this->typedCharge('2026-11-04', 37_389);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'in_books' => 1]);

        $this->assertSame(0, $this->automaticCount());
        $this->assertSame('typed', $this->state($t)['parts']['charge']['by']);
        $this->assertNull($cash->fresh()->reference_no);
        $this->assertSame('37389.00', $charge->fresh()->amount);
    }

    /** COD945978, 1 November: the COD was typed and Rs 37,865 of charges never was. */
    public function test_a_charge_nobody_typed_is_the_only_thing_added(): void
    {
        $this->transfer('COD945978', '2026-11-01', 250_000, 37_865);
        $this->typedCollection('2026-11-01', 250_000);

        $this->enter()->assertOk()->assertJson(['transfers' => 1, 'entries' => 1]);

        $this->assertSame('37865.00', Transaction::where('reference_no', 'COD945978')->sole()->amount);
        $this->assertSame(0, DailyCashPayment::where('reference_no', 'COD945978')->count());
    }

    /** COD953736 was typed with COD953735's charge. One entry answers for one transfer. */
    public function test_a_charge_typed_with_the_wrong_amount_is_flagged_and_not_doubled(): void
    {
        $right = $this->transfer('COD953735', '2026-11-05', 266_512, 38_344);
        $wrong = $this->transfer('COD953736', '2026-11-05', 256_520, 36_691);
        $this->typedCollection('2026-11-05', 266_512);
        $this->typedCollection('2026-11-05', 256_520);
        $this->typedCharge('2026-11-05', 38_344);
        $this->typedCharge('2026-11-05', 38_344);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1, 'in_books' => 1]);
        $this->assertSame(0, $this->automaticCount());

        $states = [$this->state($right)['status'], $this->state($wrong)['status']];
        $this->assertSame([NcmTransferBooks::IN_BOOKS, NcmTransferBooks::CHECK], $states);
        $this->assertStringContainsString('36,691.00', $this->state($wrong)['note']);
        $this->assertTrue($this->state($wrong)['can_force']);

        // Somebody looked, and wants it in anyway.
        $this->enter(more: ['ids' => [$wrong->id], 'anyway' => true])
            ->assertOk()->assertJson(['transfers' => 1, 'entries' => 1]);
    }

    public function test_a_rebate_typed_inside_the_collection_is_pointed_out(): void
    {
        $t = $this->transfer('COD953736', '2026-11-05', 256_520, 36_691, 301_572.12);
        $this->typedCollection('2026-11-05', 558_092);
        $this->typedCharge('2026-11-05', 36_691);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);

        $this->assertStringContainsString('301,572.12', $this->state($t)['note']);
        $this->assertSame(0, $this->automaticCount());
    }

    /** 30 April: only the Rs 4,02,150 that reached the bank was typed, and nothing else. */
    public function test_a_transfer_typed_as_what_reached_the_bank_is_not_entered_beside_it(): void
    {
        $t = $this->transfer('COD702708', '2026-11-05', 136_588, 23_748, 289_310);
        $this->typedCollection('2026-11-05', 402_150);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);
        $this->assertFalse($this->state($t)['can_force']);
        $this->assertStringContainsString('402,150.00', $this->state($t)['note']);

        $this->enter(more: ['ids' => [$t->id], 'anyway' => true])->assertOk();
        $this->assertSame(0, $this->automaticCount());
    }

    /** 6 October: the COD typed as it should be, and the rebate as a second collection. */
    public function test_a_rebate_typed_as_its_own_collection_is_not_entered_again(): void
    {
        $t = $this->transfer('COD913821', '2026-11-06', 96_305, 12_716, 265_987.5);
        $this->typedCollection('2026-11-06', 96_305);
        $this->typedCollection('2026-11-06', 265_987);
        $this->typedCharge('2026-11-06', 12_716);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);
        $this->assertStringContainsString('265,987.50', $this->state($t)['note']);
        $this->assertSame(0, $this->automaticCount());
    }

    /** The charge of 20 April was typed with the date 20 May. */
    public function test_a_charge_typed_under_the_wrong_month_stops_the_automatic_one(): void
    {
        $t = $this->transfer('COD691058', '2026-11-20', 182_435, 37_880);
        $this->typedCollection('2026-11-20', 182_435);
        $this->typedCharge('2026-12-20', 37_880, 'approved');

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);
        $this->assertStringContainsString('2026-12-20', $this->state($t)['note']);
        $this->assertSame(0, $this->automaticCount());
    }

    /** The same amount typed for a transfer of its own is nobody else's. */
    public function test_an_entry_that_has_its_own_transfer_does_not_hold_up_another(): void
    {
        $this->transfer('COD1', '2026-11-01', 100_000, 37_850);
        $this->transfer('COD2', '2026-12-22', 120_000, 37_850);
        $this->typedCollection('2026-12-22', 120_000);
        $this->typedCharge('2026-12-22', 37_850);

        $this->enter()->assertOk()->assertJson(['transfers' => 1, 'entries' => 2, 'check' => 0]);
    }

    /**
     * What is waiting in the live books the day this was written: 8 charges of
     * 17 and 20 December, typed in whole rupees and still pending.
     */
    public function test_the_pending_charges_of_december_are_recognised_one_by_one(): void
    {
        $december = [
            ['COD1008105', '2026-12-17', 282_488, 37_337.75, 37_334],
            ['COD1008106', '2026-12-17', 280_218, 38_511, 38_511],
            ['COD1008107', '2026-12-17', 199_951, 31_367, 31_367],
            ['COD1012979', '2026-12-20', 248_891, 34_839.25, 34_835],
            ['COD1012980', '2026-12-20', 256_775, 39_775, 39_775],
            ['COD1012981', '2026-12-20', 262_552, 39_321.5, 39_320],
            ['COD1012982', '2026-12-20', 244_841, 39_833.55, 39_833],
            ['COD1012983', '2026-12-20', 83_350, 13_209, 13_209],
        ];
        foreach ($december as [$id, $date, $cod, $charge, $typed]) {
            $this->transfer($id, $date, $cod, $charge);
            $this->typedCollection($date, $cod);
            $this->typedCharge($date, $typed);
        }
        // Paid on the 22nd and typed by nobody yet.
        $this->transfer('COD1016917', '2026-12-22', 38_598, 5_879);
        $before = Transaction::orderBy('id')->get(['id', 'amount', 'status', 'updated_at'])->toArray();

        $this->enter('2026-12-01', '2026-12-31')->assertOk()
            ->assertJson(['transfers' => 1, 'entries' => 2, 'in_books' => 8, 'check' => 0]);

        $this->assertSame(['COD1016917'], Transaction::where('source', NcmTransferBooks::SOURCE)->pluck('reference_no')->all());
        $this->assertSame($before, Transaction::where('source', 'manual')->orderBy('id')
            ->get(['id', 'amount', 'status', 'updated_at'])->toArray());
    }

    public function test_one_typed_after_the_automatic_entry_shows_as_twice_and_the_typed_one_can_be_kept(): void
    {
        $t = $this->transfer('COD950237', '2026-11-03', 247_919, 37_389);
        $this->enter()->assertOk();
        $typed = $this->typedCharge('2026-11-04', 37_389);

        $state = $this->state($t);
        $this->assertSame(NcmTransferBooks::CHECK, $state['status']);
        $this->assertTrue($state['can_keep_typed']);

        $this->postJson("{$this->base}/ncm/cod-transfers/{$t->id}/keep-typed")
            ->assertOk()->assertJson(['removed' => 1]);

        $this->assertNotNull($typed->fresh());
        $this->assertSame(0, Transaction::where('source', NcmTransferBooks::SOURCE)->count());
        // The collection had no typed twin and stays.
        $this->assertSame(1, DailyCashPayment::where('reference_no', 'COD950237')->count());
        $this->assertSame(NcmTransferBooks::IN_BOOKS, $this->state($t)['status']);

        $this->enter()->assertOk()->assertJson(['transfers' => 0]);
    }

    public function test_an_approved_automatic_entry_is_not_removed_for_a_typed_one(): void
    {
        $t = $this->transfer('COD950237', '2026-11-03', 247_919, 37_389);
        $this->enter()->assertOk();
        Transaction::where('source', NcmTransferBooks::SOURCE)->update(['status' => 'approved']);
        $this->typedCharge('2026-11-04', 37_389);

        $this->assertFalse($this->state($t)['can_keep_typed']);
        $this->postJson("{$this->base}/ncm/cod-transfers/{$t->id}/keep-typed")->assertStatus(422);
        $this->assertSame(1, Transaction::where('source', NcmTransferBooks::SOURCE)->count());
    }

    public function test_an_automatic_entry_somebody_deleted_does_not_come_back(): void
    {
        $t = $this->transfer('COD950237', '2026-11-03', 247_919, 37_389);
        $this->enter()->assertOk();
        Transaction::where('source', NcmTransferBooks::SOURCE)->sole()->delete();

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1]);
        $this->assertStringContainsString('deleted', $this->state($t)['note']);

        $this->enter(more: ['ids' => [$t->id], 'anyway' => true])->assertOk()->assertJson(['entries' => 1]);
    }

    // ── The figures around it ───────────────────────────────────────────────

    public function test_the_month_shows_both_sides_and_what_no_transfer_accounts_for(): void
    {
        $this->transfer('COD945978', '2026-11-01', 250_000, 37_865);
        $this->transfer('COD950237', '2026-11-03', 247_919, 37_388.95);
        $this->typedCollection('2026-11-01', 250_000);
        $this->typedCollection('2026-11-03', 247_919);
        $this->typedCharge('2026-11-03', 37_389);
        // Beside a transfer that has been read, and fitting nothing.
        $this->typedCharge('2026-11-06', 500);

        $before = $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")->assertOk();

        $this->assertEqualsWithDelta(75_253.95, $before->json('total.ncm.charge'), 0.001);
        $this->assertEqualsWithDelta(37_889, $before->json('total.books.charge'), 0.001);
        $this->assertEqualsWithDelta(-37_364.95, $before->json('total.difference.charge'), 0.001);
        $this->assertCount(1, $before->json('total.typed_only'));
        $this->assertEqualsWithDelta(500, $before->json('total.typed_only.0.amount'), 0.001);

        $this->enter()->assertOk()->assertJson(['entries' => 1]);

        $after = $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")->assertOk();
        $this->assertEqualsWithDelta(500.05, $after->json('total.difference.charge'), 0.001);
        $this->assertSame('2026-11', $after->json('months.0.month'));
    }

    /** The day it went live nothing had been pulled, and every typed entry was listed as unexplained. */
    public function test_entries_for_days_not_read_yet_are_counted_and_not_accused(): void
    {
        $this->typedCollection('2026-11-20', 250_000);
        $this->typedCharge('2026-11-20', 37_865);
        $waiting = $this->transfer('COD1', '2026-11-03', 100, 10);
        $waiting->update(['statement_net' => null, 'statement_cod' => null, 'statement_charge' => null, 'statement_credit' => null]);
        $this->typedCharge('2026-11-03', 37_389);

        $res = $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")->assertOk();

        $this->assertSame([], $res->json('total.typed_only'));
        $this->assertSame(3, $res->json('total.not_compared'));
    }

    /** COD1016916 on the first evening: its charge was also the amount of one a month before. */
    public function test_an_entry_whose_own_day_is_not_read_yet_holds_a_transfer_only_until_it_is(): void
    {
        $new = $this->transfer('COD1016916', '2026-11-28', 267_795, 37_850);
        $old = $this->transfer('COD979077', '2026-11-03', 249_098, 37_850);
        $old->update(['statement_net' => null]);
        $this->typedCollection('2026-11-03', 249_098);
        $this->typedCharge('2026-11-03', 37_850);

        $this->enter()->assertOk()->assertJson(['transfers' => 0, 'check' => 1, 'waiting' => 1]);
        $this->assertStringContainsString('may clear by itself', $this->state($new)['note']);
        $this->assertFalse($this->state($new)['can_force']);

        $old->update(['statement_net' => 211_248]);

        $this->enter()->assertOk()->assertJson(['transfers' => 1, 'entries' => 2, 'in_books' => 1]);
    }

    public function test_the_list_says_where_each_transfer_stands_when_asked(): void
    {
        $this->transfer('COD945978', '2026-11-01', 250_000, 37_865);

        $this->assertNull($this->getJson("{$this->base}/ncm/cod-transfers")->assertOk()->json('data.0.books'));
        $this->assertSame('ready', $this->getJson("{$this->base}/ncm/cod-transfers?with_books=1")
            ->assertOk()->json('data.0.books.status'));
    }

    /** Both halves of one bank credit count at the same moment: on approval. */
    public function test_the_bank_balance_moves_by_what_ncm_paid_and_only_once_approved(): void
    {
        $balance = fn () => app(PaymentBalanceService::class)->balanceFor($this->company->id, self::BANK);
        $start = $balance();
        $t = $this->transfer('COD953736', '2026-11-05', 256_520, 36_691, 301_572.12);

        $this->enter()->assertOk();
        $this->assertEqualsWithDelta($start, $balance(), 0.001);

        DailyCashPayment::where('reference_no', 'COD953736')->update(['status' => 'approved']);
        Transaction::where('reference_no', 'COD953736')->update(['status' => 'approved']);
        $this->assertEqualsWithDelta($start + (float) $t->amount, $balance(), 0.001);
    }

    public function test_ncm_collections_count_in_the_cod_flow_and_the_reconciliation(): void
    {
        $this->typedCollection('2026-11-03', 247_919);
        $this->typedCollection('2026-11-04', 9_999, 'pending');
        $range = 'start_date=2026-11-01&end_date=2026-11-30';

        $flow = json_encode($this->getJson("{$this->base}/cod-flow?{$range}")->assertOk()->json());
        $this->assertStringContainsString('247919', $flow);
        $this->assertStringNotContainsString('257918', $flow);

        $recon = json_encode($this->getJson("{$this->base}/reports/cod-reconciliation?{$range}")->assertOk()->json());
        $this->assertStringContainsString('247919', $recon);
        $this->assertStringContainsString('Nepal Can Move', $recon);
    }

    public function test_the_nightly_posting_leaves_automatic_collections_alone(): void
    {
        $this->transfer('COD950237', '2026-11-03', 247_919, 37_389);
        $this->enter()->assertOk();
        $cash = DailyCashPayment::where('reference_no', 'COD950237')->sole();
        $cash->update(['status' => 'approved']);

        app(BackfillService::class)->backfillDailyCash($this->company, $this->admin);

        $this->assertSame(0, JournalEntry::where('source_id', $cash->id)->count());
    }

    // ── Pulling, and doing it by itself ─────────────────────────────────────

    /** @param array<string, array<int, array<string, mixed>>> $statements by COD id */
    private function fakePortal(array $transfers, array $statements): void
    {
        $this->app->instance(NcmClient::class, new class($transfers, $statements) extends PortalNcmClient
        {
            /** @param array<int, array<string, mixed>> $transfers */
            public function __construct(private array $transfers, private array $statements) {}

            public function fetchOrders(NcmConfig $config, string $from, string $to): array
            {
                return [];
            }

            public function fetchPendingCod(NcmConfig $config): array
            {
                return ['orders' => 0, 'cod' => 0.0, 'returned' => 0.0, 'charge' => 0.0, 'net' => 0.0];
            }

            public function fetchCodTransfers(NcmConfig $config, ?string $from = null, ?string $to = null): array
            {
                return array_values(array_filter($this->transfers, fn ($t) => (! $from || $t['transfer_date'] >= $from)
                    && (! $to || $t['transfer_date'] <= $to)));
            }

            public function fetchTransferOrders(NcmConfig $config, string $codId): array
            {
                return $this->statements[$codId] ?? throw new \RuntimeException('no statement');
            }
        });
    }

    private function row(string $order, float $cod, float $charge): array
    {
        return ['order_id' => $order, 'reference' => null, 'customer_name' => null,
            'cod' => $cod, 'charge' => $charge, 'net' => round($cod - $charge, 2)];
    }

    public function test_a_range_asked_for_on_the_page_is_pulled_once_with_its_statements(): void
    {
        config(['services.ncm.live_sync' => true]);
        $this->fakePortal(
            [
                ['cod_id' => 'COD953736', 'transfer_date' => '2026-11-05', 'orders_count' => 3, 'amount' => 2_270.10],
                ['cod_id' => 'COD1', 'transfer_date' => '2026-12-05', 'orders_count' => 1, 'amount' => 5],
            ],
            ['COD953736' => [
                $this->row('1', 1_000.10, 80), $this->row('2', 500, 50),
                // The rebate: no COD, and a charge below zero.
                $this->row('3', 0, -900),
            ]],
        );

        $this->postJson("{$this->base}/ncm/cod-transfers/pull", ['from' => '2026-11-01', 'to' => '2026-11-30'])
            ->assertStatus(202);
        $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")
            ->assertOk()->assertJsonPath('pull.waiting', true);

        $this->artisan('ncm:pull-transfers')->assertSuccessful();

        $t = NcmCodTransfer::sole();
        $this->assertSame('1500.10', $t->statement_cod);
        $this->assertSame('130.00', $t->statement_charge);
        $this->assertSame('900.00', $t->statement_credit);
        $this->assertSame('2270.10', $t->statement_net);
        $this->assertSame(NcmTransferBooks::READY, $this->state($t)['status']);

        // Reading is all it does. Nothing goes in the books by pulling.
        $this->assertSame(0, $this->automaticCount());

        $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")
            ->assertOk()->assertJsonPath('pull.waiting', false)->assertJsonPath('pull.error', null);
    }

    public function test_a_failed_pull_says_why_and_does_not_sign_in_again_every_minute(): void
    {
        config(['services.ncm.live_sync' => true]);
        $this->fakePortal(
            [['cod_id' => 'COD1', 'transfer_date' => '2026-11-05', 'orders_count' => 3, 'amount' => 5]],
            [],
        );
        $this->postJson("{$this->base}/ncm/cod-transfers/pull", ['from' => '2026-11-01', 'to' => '2026-11-30'])
            ->assertStatus(202);

        $this->artisan('ncm:pull-transfers')->assertFailed();

        $fresh = $this->config->fresh();
        $this->assertNull($fresh->transfers_requested_from);
        $this->assertStringContainsString('1 of 1', $fresh->cod_last_error);
        $this->artisan('ncm:pull-transfers')->assertSuccessful();
    }

    public function test_pulling_is_refused_with_a_reason_when_the_server_may_not_reach_ncm(): void
    {
        config(['services.ncm.live_sync' => false]);

        $this->postJson("{$this->base}/ncm/cod-transfers/pull", ['from' => '2026-11-01', 'to' => '2026-11-30'])
            ->assertStatus(422);
        $this->assertNull($this->config->fresh()->transfers_requested_from);
    }

    public function test_the_hourly_sync_enters_nothing_until_it_is_switched_on(): void
    {
        config(['services.ncm.live_sync' => true]);
        $this->travelTo('2026-11-10 12:00:00');
        $this->fakePortal(
            [
                ['cod_id' => 'COD950237', 'transfer_date' => '2026-11-03', 'orders_count' => 1, 'amount' => 900],
                ['cod_id' => 'COD958270', 'transfer_date' => '2026-11-08', 'orders_count' => 1, 'amount' => 450],
            ],
            ['COD950237' => [$this->row('1', 1_000, 100)], 'COD958270' => [$this->row('2', 500, 50)]],
        );

        $this->artisan('ncm:sync')->assertSuccessful();
        $this->assertSame(2, NcmCodTransfer::count());
        $this->assertSame(0, $this->automaticCount());

        $this->putJson("{$this->base}/ncm/cod-transfers/automatic", ['on' => true, 'from' => '2026-11-05'])
            ->assertOk()->assertJson(['on' => true, 'from' => '2026-11-05']);

        $this->artisan('ncm:sync')->assertSuccessful();
        $this->artisan('ncm:sync')->assertSuccessful();

        // Only from the day chosen, only once, and still pending.
        $this->assertSame(['COD958270'], DailyCashPayment::where('reference_no', 'like', 'COD%')->pluck('reference_no')->all());
        $charge = Transaction::where('source', NcmTransferBooks::SOURCE)->sole();
        $this->assertSame('pending', $charge->status);
        $this->assertSame($this->admin->id, $charge->created_by_id);
    }

    // ── Who may ─────────────────────────────────────────────────────────────

    public function test_working_the_ncm_page_is_not_enough_to_write_in_the_books(): void
    {
        $clerk = User::create([
            'name' => 'Clerk', 'email' => 'clerk@example.test',
            'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'user', 'password_changed_at' => now(),
        ]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'accountant']);
        foreach (['view', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $clerk->id,
                'module_key' => 'ncm', 'action' => $action,
            ]);
        }
        $t = $this->transfer('COD981326', '2026-11-29', 92_416, 13_519);
        Sanctum::actingAs($clerk, ['*']);

        $this->enter()->assertForbidden();
        $this->putJson("{$this->base}/ncm/cod-transfers/automatic", ['on' => true, 'from' => '2026-11-05'])->assertForbidden();
        $this->postJson("{$this->base}/ncm/cod-transfers/{$t->id}/keep-typed")->assertForbidden();
        $this->getJson("{$this->base}/ncm/cod-transfers/books?from=2026-11-01&to=2026-11-30")->assertForbidden();
        // The list is theirs to read, without the books' side of it.
        $this->assertNull($this->getJson("{$this->base}/ncm/cod-transfers?with_books=1")->assertOk()->json('data.0.books'));

        $this->assertSame(0, $this->automaticCount());
    }
}

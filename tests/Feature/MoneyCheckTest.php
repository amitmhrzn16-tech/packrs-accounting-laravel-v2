<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\Company;
use App\Models\CompanyModule;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\ContraEntry;
use App\Models\Currency;
use App\Models\DailyCashPayment;
use App\Models\DailyCollection;
use App\Models\DmsRiderAssignment;
use App\Models\DmsSyncConfig;
use App\Models\ImportBatch;
use App\Models\MoneyCheckGap;
use App\Models\MoneyCheckSetting;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\CompanyProvisioningService;
use App\Services\Dms\RiderCodGroup;
use App\Services\Dms\RiderSettlementService;
use Carbon\CarbonImmutable;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The nightly money check. Off until switched on, its list says what does not
 * agree, it never calls money missing for want of a statement, and nothing it
 * looks at is changed.
 */
class MoneyCheckTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private DmsSyncConfig $config;

    private Staff $ravi;

    private Staff $sita;

    private string $base;

    private int $parcel = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // 9:30 in the evening in Kathmandu.
        $this->at('2026-12-18 15:45:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);

        $this->owner = $this->user('Owner', 'super_admin');
        $this->company = $this->company('Packrs Test');
        $this->base = "/api/companies/{$this->company->id}/money-check";
        app()->instance('currentCompany', $this->company);
        setPermissionsTeamId($this->company->id);
        app(CompanyProvisioningService::class)->provision($this->company, 'logistics', CompanyModule::ACCOUNTING_MODULES, $this->owner);
        CompanyUser::firstOrCreate(['company_id' => $this->company->id, 'user_id' => $this->owner->id], ['role' => 'company_admin']);

        $this->config = DmsSyncConfig::create([
            'company_id' => $this->company->id, 'dms_base_url' => 'https://dms.example.test',
            'dms_username' => 'master', 'dms_password' => 'secret', 'branch_id' => '1', 'sync_enabled' => true,
        ]);
        $this->ravi = $this->rider('Ravi Lama');
        $this->sita = $this->rider('Sita Rai');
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
            'name' => $name, 'email' => strtolower($name).'@money-check.example.test',
            'password_hash' => Hash::make('StrongPass!234'), 'role' => $role, 'password_changed_at' => now(),
        ]);
    }

    private function company(string $name): Company
    {
        return Company::create([
            'name' => $name, 'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'currency' => 'NPR',
            'fiscal_year_start_month' => 4, 'created_by_id' => $this->owner->id, 'timezone' => 'Asia/Kathmandu',
        ]);
    }

    private function rider(string $name): Staff
    {
        return Staff::create(['company_id' => $this->company->id, 'name' => $name, 'position' => 'Rider', 'is_active' => true, 'created_by' => $this->owner->id]);
    }

    private function delivered(Staff $rider, string $date, float $cod, array $other = []): DmsRiderAssignment
    {
        $parcel = DmsRiderAssignment::create($other + [
            'company_id' => $this->company->id, 'package_number' => 'P-'.++$this->parcel, 'rider_name' => $rider->name,
            'rider_key' => strtolower($rider->name), 'staff_id' => $rider->id, 'status' => 'Delivered', 'cod_amount' => $cod,
            'assigned_date' => $date, 'delivery_date' => $date, 'is_delivered' => true, 'cod_group' => RiderCodGroup::CASH,
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        app(RiderSettlementService::class)->rebuild($this->config, $date);

        return $parcel;
    }

    private function entry(Staff $rider, string $date, float $cash, float $fonepay = 0, array $other = []): DailyCollection
    {
        return DailyCollection::create($other + [
            'company_id' => $this->company->id, 'staff_id' => $rider->id, 'date' => $date,
            'cash_in' => $cash, 'fonepay_in' => $fonepay, 'status' => 'approved',
        ]);
    }

    private function bank(string $name = 'Laxmi Sunrise'): BankAccount
    {
        return BankAccount::create([
            'company_id' => $this->company->id, 'account_name' => $name, 'bank_name' => $name, 'account_number' => '00112233441234', 'opening_balance' => 0,
        ]);
    }

    private function line(BankAccount $on, string $date, string $text, float $debit, float $credit = 0): BankTransaction
    {
        $batch = ImportBatch::firstOrCreate(['company_id' => $on->company_id, 'file_name' => 'test.csv'], ['file_type' => 'csv', 'imported_by' => $this->owner->id]);

        return BankTransaction::create([
            'company_id' => $on->company_id, 'import_batch_id' => $batch->id, 'bank_account_id' => $on->id,
            'date' => $date, 'description' => $text, 'debit' => $debit, 'credit' => $credit, 'balance' => 0,
        ]);
    }

    /** A statement with a quiet line on every day, so it covers them all. */
    private function statement(string $from, string $to): BankAccount
    {
        $bank = $this->bank();
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $this->line($bank, $day->toDateString(), 'internet bill', 11);
        }

        return $bank;
    }

    private function switchOn(): void
    {
        MoneyCheckSetting::for($this->company->id)->fill(['enabled' => true, 'requested_at' => now()])->save();
    }

    private function check(): array
    {
        MoneyCheckSetting::where('company_id', $this->company->id)->update(['requested_at' => now()]);
        $this->artisan('money:check')->assertSuccessful();

        return $this->getJson($this->base)->assertOk()->json();
    }

    // ── The switch ──────────────────────────────────────────────────────────

    public function test_nothing_is_checked_until_it_is_switched_on(): void
    {
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $this->artisan('money:check')->assertSuccessful();

        $this->assertSame(0, MoneyCheckGap::count());
        $this->getJson($this->base)->assertOk()->assertJsonPath('settings.enabled', false)->assertJsonPath('checks', [])->assertJsonPath('gaps', []);
        $this->postJson("{$this->base}/run")->assertStatus(422);

        $this->putJson("{$this->base}/settings", ['enabled' => true])->assertOk()->assertJsonPath('checking', true);
        $this->artisan('money:check')->assertSuccessful();
        $this->assertSame(1, MoneyCheckGap::count());

        $this->putJson("{$this->base}/settings", ['enabled' => false])->assertOk()->assertJsonPath('checking', false);
    }

    public function test_it_runs_once_a_night_at_nine(): void
    {
        $this->at('2026-12-18 15:00:00'); // 8:45 PM
        MoneyCheckSetting::for($this->company->id)->fill(['enabled' => true])->save();
        $last = fn () => MoneyCheckSetting::sole()->last_run_at?->toDateTimeString();

        $this->artisan('money:check');
        $this->assertNull($last());

        $this->at('2026-12-18 15:16:00');
        $this->artisan('money:check');
        $this->assertSame('2026-12-18 15:16:00', $last());

        $this->at('2026-12-18 17:00:00');
        $this->artisan('money:check');
        $this->assertSame('2026-12-18 15:16:00', $last());

        $this->at('2026-12-19 15:20:00');
        $this->artisan('money:check');
        $this->assertSame('2026-12-19 15:20:00', $last());
    }

    public function test_who_may_see_it_and_who_may_switch_it(): void
    {
        $this->switchOn();
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'viewer']);
        Sanctum::actingAs($clerk);
        $this->getJson($this->base)->assertForbidden();

        foreach (['view', 'edit'] as $action) {
            CompanyUserModule::create([
                'company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'bank_recon', 'action' => $action,
            ]);
        }
        Sanctum::actingAs($clerk->fresh());
        $this->getJson($this->base)->assertOk();
        $this->putJson("{$this->base}/settings", ['enabled' => false])->assertForbidden();
    }

    // ── Riders ──────────────────────────────────────────────────────────────

    public function test_what_agrees_is_left_out_and_what_does_not_is_listed_by_rider(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-13', 700);
        $this->delivered($this->ravi, '2026-12-13', 300);
        $this->entry($this->ravi, '2026-12-13', 1000);
        // The DMS dates it a day later than the rider did.
        $this->delivered($this->ravi, '2026-12-15', 2200);
        $this->entry($this->ravi, '2026-12-14', 200, 2000);
        $this->delivered($this->sita, '2026-12-14', 5000);
        $this->entry($this->sita, '2026-12-14', 4600, 0, ['notes' => 'one shop paid 400 less', 'status' => 'pending']);
        $this->delivered($this->sita, '2026-12-16', 900);
        // Too new to count.
        $this->delivered($this->ravi, '2026-12-17', 8000);

        $page = $this->check();

        $this->assertSame(2, $page['open']);
        $this->assertSame('2026-12-14', $page['oldest']);
        $this->assertSame(['short', 'no_entry'], array_column($page['gaps'], 'what'));
        $this->assertSame(['Sita Rai', 'Sita Rai'], array_column($page['gaps'], 'subject'));
        $this->assertSame('one shop paid 400 less', $page['gaps'][0]['detail']['note']);
        $this->assertTrue($page['gaps'][0]['detail']['pending']);
        $riders = collect($page['checks'])->firstWhere('name', 'handover');
        $this->assertEquals([1300, 0], [$riders['missing'], $riders['extra']]);
        $this->assertSame([2, 1, 2], [$riders['matched'], $riders['waiting'], $riders['open']]);
    }

    public function test_a_rejected_entry_is_no_handover_and_office_typed_cash_is(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 1500);
        $this->entry($this->ravi, '2026-12-14', 1500, 0, ['status' => 'rejected']);
        $this->delivered($this->sita, '2026-12-14', 800);
        DailyCashPayment::create([
            'company_id' => $this->company->id, 'staff_id' => $this->sita->id, 'date' => '2026-12-14', 'amount' => 800,
            'category' => 'rider_collection', 'payment_method' => 'cash', 'status' => 'approved', 'created_by' => $this->owner->id,
        ]);

        $page = $this->check();

        $this->assertSame([['Ravi Lama', 'no_entry']], array_map(fn ($g) => [$g['subject'], $g['what']], $page['gaps']));
    }

    public function test_an_approved_entry_and_the_daily_cash_it_made_are_counted_once(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 1500);
        $entry = $this->entry($this->ravi, '2026-12-14', 1500, 0, ['status' => 'pending']);
        $this->postJson("/api/companies/{$this->company->id}/daily-collections/{$entry->id}/approve")->assertOk();
        $this->assertSame(1, DailyCashPayment::count());

        $this->assertSame([], $this->check()['gaps']);
    }

    public function test_parcels_handed_in_by_name_settle_their_entry_whatever_the_dates(): void
    {
        $this->switchOn();
        $entry = $this->entry($this->ravi, '2026-12-16', 3000, 0, ['dms_amount' => 3000]);
        $this->delivered($this->ravi, '2026-12-11', 1000, ['daily_collection_id' => $entry->id]);
        $this->delivered($this->ravi, '2026-12-16', 2000, ['daily_collection_id' => $entry->id]);

        $this->assertSame([], $this->check()['gaps']);
    }

    public function test_a_dms_name_nobody_fits_is_still_listed(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 700, ['rider_name' => 'Unknown Person', 'rider_key' => 'unknown person', 'staff_id' => null]);

        $gap = $this->check()['gaps'][0];

        $this->assertSame('Unknown Person', $gap['subject']);
        $this->assertTrue($gap['detail']['not_linked']);
    }

    // ── From one night to the next ──────────────────────────────────────────

    public function test_a_difference_goes_once_it_is_put_right_and_keeps_its_first_night(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $first = $this->check()['gaps'][0];

        $this->at('2026-12-19 15:45:00');
        $second = $this->check()['gaps'][0];
        $this->assertSame([$first['id'], $first['first_seen_at']], [$second['id'], $second['first_seen_at']]);

        $this->entry($this->ravi, '2026-12-14', 5000);
        $this->assertSame([], $this->check()['gaps']);
        $this->assertNotNull(MoneyCheckGap::sole()->cleared_at);
    }

    public function test_an_explained_one_stays_quiet_until_its_amount_changes(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $entry = $this->entry($this->ravi, '2026-12-14', 4500);
        $id = $this->check()['gaps'][0]['id'];

        $this->putJson("{$this->base}/gaps/{$id}", ['explanation' => 'Returned by the shop'])->assertOk()->assertJsonPath('explained_by', 'Owner');
        $page = $this->check();
        $this->assertSame([0, 'Returned by the shop'], [$page['open'], $page['explained'][0]['explanation']]);

        $entry->update(['cash_in' => 4000]);
        $page = $this->check();
        $this->assertSame([1, []], [$page['open'], $page['explained']]);

        $this->putJson("{$this->base}/gaps/{$id}", ['explanation' => 'x'])->assertOk();
        $this->putJson("{$this->base}/gaps/{$id}", ['explanation' => ''])->assertOk();
        $this->assertNull(MoneyCheckGap::sole()->explained_at);
    }

    // ── The bank ────────────────────────────────────────────────────────────

    public function test_without_a_statement_the_bank_checks_say_so_and_list_nothing(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $this->entry($this->ravi, '2026-12-14', 0, 5000);

        $page = $this->check();

        $this->assertSame([], $page['gaps']);
        foreach (['fonepay', 'transfer', 'cashout'] as $name) {
            $check = collect($page['checks'])->firstWhere('name', $name);
            $this->assertSame([false, 'no_statement'], [$check['can'], $check['why']]);
        }
    }

    public function test_the_statement_proves_fonepay_transfers_and_cashouts(): void
    {
        $this->switchOn();
        $bank = $this->statement('2026-11-25', '2026-12-17');
        $this->entry($this->ravi, '2026-12-08', 0, 2000);
        $this->line($bank, '2026-12-09', 'ravi:IS-100-..200-1-24-FPQR', 0, 1995);
        $lost = $this->entry($this->sita, '2026-12-08', 0, 3000);
        // Statement ends too soon after this one to say anything.
        $this->entry($this->sita, '2026-12-15', 0, 900);

        $contra = fn (string $date, float $amount) => ContraEntry::create([
            'company_id' => $this->company->id, 'date' => $date, 'reference' => 'cash', 'from_method' => 'cash',
            'to_method' => 'laxmi_sunrise_bank', 'amount' => $amount, 'created_by' => $this->owner->id,
        ]);
        $contra('2026-12-07', 40000);
        $this->line($bank, '2026-12-07', 'CASH DEPOSITED BY SOMEBODY', 0, 40000);
        $contra('2026-12-08', 61000);

        $cashout = fn (string $vendor, string $number, float $amount) => CodCashout::create([
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'reference_no' => $number, 'date' => '2026-12-06',
            'total_cod_payment' => $amount, 'cashout_amount' => $amount, 'payment_method' => 'laxmi_sunrise_bank',
            'status' => 'completed', 'created_by' => $this->owner->id,
        ]);
        $cashout('Good Shop', '25480', 10000);
        $this->line($bank, '2026-12-06', 'CIPS/Good Shop (25480)/Good Shop (25480)', 10008);
        $this->line($bank, '2026-12-08', 'CIPS/Good Shop (25480)/Good Shop (25480)', 10008);
        $cashout('Late Shop', '25481', 700);

        $before = $this->books();
        $page = $this->check();

        $found = collect($page['gaps'])->mapWithKeys(fn ($g) => ["{$g['kind']}:{$g['what']}" => $g]);
        $this->assertEqualsCanonicalizing(
            ['fonepay:not_arrived', 'transfer:not_in_bank', 'cashout:paid_twice', 'cashout:not_paid'], $found->keys()->all(),
        );
        $this->assertSame('Sita Rai', $found['fonepay:not_arrived']['subject']);
        $this->assertSame($lost->date->toDateString(), $found['fonepay:not_arrived']['date']);
        $this->assertEquals(-61000, $found['transfer:not_in_bank']['difference']);
        $this->assertEquals(10008, $found['cashout:paid_twice']['difference']);
        $this->assertSame('Late Shop', $found['cashout:not_paid']['subject']);

        $this->assertEquals($before, $this->books(), 'The check changed an entry.');

        // Taking the statement away settles nothing.
        BankTransaction::query()->delete();
        $this->assertSame(4, $this->check()['open']);
    }

    /** Everything it reads, as it stands. */
    private function books(): array
    {
        return collect(['daily_collections', 'daily_cash_payments', 'dms_rider_assignments', 'dms_rider_settlements', 'contra_entries',
            'cod_cashouts', 'bank_transactions', 'bank_matches', 'transactions', 'journal_entries'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toArray()])->all();
    }

    public function test_another_companys_money_is_not_looked_at(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $this->check();
        $other = $this->company('Another');

        $gap = MoneyCheckGap::sole();
        $this->putJson("/api/companies/{$other->id}/money-check/gaps/{$gap->id}", ['explanation' => 'x'])->assertNotFound();
    }
}

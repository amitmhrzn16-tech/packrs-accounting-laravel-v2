<?php

namespace Tests\Feature;

use App\Models\AdvancePayment;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Currency;
use App\Models\ExpenseVoucher;
use App\Models\PhoneBalanceLink;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Accounting\ProfitLossReport;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What the phone link answers on /phone/money. Everything here is made up. */
class PhoneMoneyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $shop;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 06:00:00');
        $this->seed([CurrencySeeder::class, PermissionSeeder::class]);
        $this->owner = User::create([
            'name' => 'Owner', 'email' => 'owner@money.example.test', 'password_hash' => Hash::make('StrongPass!234'),
            'role' => 'super_admin', 'password_changed_at' => now(),
        ]);
        $this->shop = $this->company('A shop');
        $link = PhoneBalanceLink::firstOrNew(['user_id' => $this->owner->id]);
        $this->secret = parse_url($link->issue(), PHP_URL_FRAGMENT);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $name, bool $theirs = true): Company
    {
        $company = Company::create([
            'name' => $name, 'profile' => 'retail', 'currency' => 'NPR', 'fiscal_year_start_month' => 4,
            'base_currency_id' => Currency::where('code', 'NPR')->value('id'), 'created_by_id' => $this->owner->id,
        ]);
        if ($theirs) {
            CompanyUser::create(['company_id' => $company->id, 'user_id' => $this->owner->id, 'role' => 'company_admin']);
        }

        return $company;
    }

    private function staff(string $name, bool $active = true): Staff
    {
        return Staff::create([
            'company_id' => $this->shop->id, 'name' => $name, 'phone' => '9800000001', 'position' => 'Rider',
            'salary' => 1000, 'join_date' => '2026-01-01', 'is_active' => $active, 'created_by' => $this->owner->id,
        ]);
    }

    private function entry(string $type, float $amount, string $date, ?string $category = null, ?Company $company = null): void
    {
        Transaction::create([
            'company_id' => ($company ?? $this->shop)->id, 'type' => $type, 'amount' => $amount, 'date' => $date,
            'particulars' => 'Private words', 'payment_method' => 'cash', 'status' => 'approved',
            'category_id' => $category, 'created_by_id' => $this->owner->id,
        ]);
    }

    private function voucher(?Staff $staff, float $amount, string $date, string $check, string $status = 'pending'): void
    {
        ExpenseVoucher::create([
            'company_id' => $this->shop->id, 'staff_id' => $staff?->id, 'date' => $date, 'amount' => $amount,
            'particulars' => [['label' => 'Private words', 'amount' => $amount]], 'notes' => 'Private words',
            'status' => $status, 'verification_status' => $check, 'payment_method' => 'cash',
        ]);
    }

    private function advance(Staff $staff, float $amount, float $back, string $date, string $status): void
    {
        AdvancePayment::create([
            'company_id' => $this->shop->id, 'staff_id' => $staff->id, 'amount' => $amount, 'recovered_amount' => $back,
            'date' => $date, 'reason' => 'Private words', 'payment_method' => 'cash', 'status' => $status,
            'created_by' => $this->owner->id,
        ]);
    }

    private function money(string $company = ''): TestResponse
    {
        return $this->getJson('/api/phone/money'.($company ? "?company={$company}" : ''), ['X-Phone-Link' => $this->secret]);
    }

    public function test_profit_and_expenses_are_this_month_as_on_the_page(): void
    {
        $fuel = Category::create(['company_id' => $this->shop->id, 'name' => 'Fuel', 'type' => 'expense'])->id;
        $this->entry('income', 9000, '2026-12-03');
        $this->entry('expense', 700, '2026-12-05', $fuel);
        $this->entry('expense', 300, '2026-12-19');
        $this->entry('expense', 5555, '2026-11-30');
        $this->entry('expense', 4444, '2026-12-05', null, $this->company('Somebody else', false));
        $this->advance($this->staff('Rider One'), 500, 0, '2026-12-10', 'pending');

        $answer = $this->money()->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertJsonPath('company', $this->shop->id);
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $this->assertEquals([
            'from' => '2026-12-01', 'to' => '2026-12-20', 'income' => 9000, 'expenses' => 1000,
            'advances' => 500, 'salaries' => 0, 'net' => 7500,
        ], $answer->json('profit'));
        $this->assertEquals(
            app(ProfitLossReport::class)->summary($this->shop->id, '2026-12-01', '2026-12-20')['net_profit'],
            $answer->json('profit.net'),
        );
        $this->assertEquals(2, $answer->json('expenses.count'));
        $this->assertEquals(1000, $answer->json('expenses.total'));
        $this->assertSame(['Expense', 'Fuel'], array_column($answer->json('expenses.latest'), 'name'));
        $this->assertSame(['2026-12-19', '2026-12-05'], array_column($answer->json('expenses.latest'), 'on'));
        $answer->assertDontSee('Private words')->assertDontSee('9800000001');
    }

    public function test_the_month_turns_at_midnight_in_nepal(): void
    {
        // 1 January in Nepal, still 31 December by the server's clock.
        Carbon::setTestNow('2026-12-31 19:00:00');
        $this->money()->assertOk()->assertJsonPath('profit.from', '2027-01-01')->assertJsonPath('profit.to', '2027-01-01');
    }

    public function test_pending_vouchers_of_any_age_by_what_they_wait_for(): void
    {
        $rider = $this->staff('Rider One');
        $this->voucher($rider, 100, '2026-08-01', 'pending');
        $this->voucher($rider, 200, '2026-12-18', 'verified');
        $this->voucher(null, 50, '2026-12-19', 'failed');
        $this->voucher($rider, 999, '2026-12-19', 'verified', 'approved');
        $this->voucher($rider, 999, '2026-12-19', 'pending', 'rejected');

        $vouchers = $this->money()->assertOk()->assertDontSee('Private words')->json('vouchers');
        $this->assertEquals([3, 350], [$vouchers['count'], $vouchers['total']]);
        $this->assertEquals(['count' => 1, 'total' => 100], $vouchers['verify']);
        $this->assertEquals(['count' => 1, 'total' => 200], $vouchers['approve']);
        $this->assertEquals(['count' => 1, 'total' => 50], $vouchers['failed']);
        $this->assertSame(['Office', 'Rider One', 'Rider One'], array_column($vouchers['latest'], 'name'));
        $this->assertSame(['failed', 'approve', 'verify'], array_column($vouchers['latest'], 'stage'));
    }

    public function test_advances_are_what_each_person_still_owes(): void
    {
        $one = $this->staff('Rider One');
        $this->advance($one, 1000, 400, '2026-10-01', 'partial');
        $this->advance($one, 300, 0, '2026-12-02', 'pending');
        $this->advance($one, 800, 0, '2026-12-02', 'cancelled');
        $this->advance($this->staff('Rider Two', false), 2000, 0, '2026-09-01', 'pending');
        $this->advance($this->staff('Rider Three'), 700, 700, '2026-09-01', 'recovered');

        $advances = $this->money()->assertOk()->json('advances');
        $this->assertEquals([2, 2900], [$advances['count'], $advances['total']]);
        $this->assertSame(['Rider Two', 'Rider One'], array_column($advances['people'], 'name'));
        $this->assertEquals([2000, 900], array_column($advances['people'], 'left'));
        $this->assertSame('2026-12-02', $advances['people'][1]['on']);
    }

    public function test_it_opens_only_to_the_link_and_only_the_owners_companies(): void
    {
        $other = $this->company('Somebody else', false);
        $this->money($other->id)->assertOk()->assertJsonPath('company', $this->shop->id)->assertDontSee('Somebody else');
        $this->getJson('/api/phone/money', ['X-Phone-Link' => 'not-a-link'])->assertNotFound();

        PhoneBalanceLink::query()->update(['enabled' => false]);
        $this->money()->assertNotFound();
        PhoneBalanceLink::query()->update(['enabled' => true]);
        $this->owner->forceFill(['role' => 'viewer'])->save();
        $this->money()->assertNotFound();
        $this->owner->forceFill(['role' => 'super_admin'])->save();

        CompanyUser::query()->delete();
        $this->money()->assertOk()->assertJsonPath('company', null)->assertJsonPath('profit', null);
    }

    public function test_with_no_link_it_shows_made_up_figures_in_the_same_shape(): void
    {
        $rider = $this->staff('Rider One');
        $this->entry('expense', 700, '2026-12-05');
        $this->voucher($rider, 100, '2026-12-01', 'pending');
        $this->advance($rider, 300, 0, '2026-12-02', 'pending');
        $real = $this->money()->json();
        $example = $this->getJson('/api/phone/money?company=two')->assertOk()->assertJsonPath('company', 'two')
            ->assertDontSee('Rider One')->json();

        $this->assertSame(array_keys($real), array_keys($example));
        foreach (['profit', 'expenses', 'vouchers', 'advances'] as $part) {
            $this->assertEqualsCanonicalizing(array_keys($real[$part]), array_keys($example[$part]));
        }
        foreach (['expenses.latest.0', 'vouchers.latest.0', 'advances.people.0'] as $row) {
            $this->assertEqualsCanonicalizing(array_keys(data_get($real, $row)), array_keys(data_get($example, $row)));
        }
        $p = $example['profit'];
        $this->assertEqualsWithDelta($p['income'] - $p['expenses'] - $p['advances'] - $p['salaries'], $p['net'], 0.05);
    }
}

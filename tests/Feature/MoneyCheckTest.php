<?php

namespace Tests\Feature;

use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\CompanyUser;
use App\Models\CompanyUserModule;
use App\Models\ContraEntry;
use App\Models\DailyCashPayment;
use App\Models\MoneyCheckGap;
use App\Models\MoneyCheckSetting;
use App\Services\Dms\RiderCodGroup;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MoneyCheckCase;

/**
 * The nightly money check. Off until switched on, its list says what does not
 * agree, it never calls money missing for want of a statement, and nothing it
 * looks at is changed.
 */
class MoneyCheckTest extends MoneyCheckCase
{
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
                'company_id' => $this->company->id, 'user_id' => $clerk->id, 'module_key' => 'money_check', 'action' => $action,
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
        $this->assertSame(['Rider', 'Rider'], array_column($page['gaps'], 'position'));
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

    // ── What the records show about a rider's difference ────────────────────

    public function test_it_names_the_parcel_for_exactly_what_is_missing(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 4600);
        $lost = $this->delivered($this->ravi, '2026-12-14', 400);
        // The same sum on another day, and with another rider, is not it.
        $this->delivered($this->ravi, '2026-12-11', 400);
        $this->entry($this->ravi, '2026-12-11', 400);
        $this->delivered($this->sita, '2026-12-14', 400);
        $this->entry($this->sita, '2026-12-14', 400);
        $this->entry($this->ravi, '2026-12-14', 4600);

        $gap = $this->check()['gaps'][0];

        $this->assertSame(['short', 2, [$lost->package_number]], [$gap['what'], $gap['detail']['parcels'], $gap['detail']['same_parcels']]);
        $this->assertArrayNotHasKey('no_cash', $gap['detail']);
    }

    public function test_it_tells_of_a_rejected_entry_and_a_second_one(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 1500);
        $this->entry($this->ravi, '2026-12-14', 1500, 0, ['status' => 'rejected']);
        $this->delivered($this->sita, '2026-12-13', 800);
        $this->entry($this->sita, '2026-12-13', 800);
        $this->entry($this->sita, '2026-12-14', 800);
        // The DMS has to be read for the day after too, or a missing delivery says nothing.
        $this->delivered($this->ravi, '2026-12-15', 700);
        $this->entry($this->ravi, '2026-12-15', 700);

        $gaps = collect($this->check()['gaps'])->keyBy('subject');

        $this->assertEquals([['date' => '2026-12-14', 'amount' => 1500]], $gaps['Ravi Lama']['detail']['rejected']);
        $this->assertArrayNotHasKey('same_parcels', $gaps['Ravi Lama']['detail'], 'A whole day missing is no one parcel.');
        $this->assertSame(['no_delivery', ['2026-12-13']], [$gaps['Sita Rai']['what'], $gaps['Sita Rai']['detail']['twice']]);
    }

    public function test_it_names_a_parcel_the_dms_says_brought_no_cash(): void
    {
        $this->switchOn();
        $this->delivered($this->ravi, '2026-12-14', 5000);
        $online = $this->delivered($this->ravi, '2026-12-14', 400, ['status' => 'Online Pay', 'is_delivered' => false, 'cod_group' => RiderCodGroup::ONLINE_PAY]);
        $this->delivered($this->ravi, '2026-12-14', 900, ['status' => 'Cancelled', 'is_delivered' => false, 'cod_group' => RiderCodGroup::CANCELLED]);
        $this->entry($this->ravi, '2026-12-14', 5400);

        $before = $this->books();
        $gap = $this->check()['gaps'][0];

        $this->assertSame('over', $gap['what']);
        $this->assertSame(['group' => 'Online Pay', 'numbers' => [$online->package_number]], $gap['detail']['no_cash']);
        $this->assertEquals($before, $this->books(), 'The check changed an entry.');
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
            $this->assertFalse($check['can']);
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

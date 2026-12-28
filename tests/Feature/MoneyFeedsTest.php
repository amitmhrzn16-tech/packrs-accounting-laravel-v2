<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankMatch;
use App\Models\BankTransaction;
use App\Models\CodCashout;
use App\Models\CompanyUser;
use App\Models\MoneyFeed;
use App\Models\PaymentMail;
use App\Models\PaymentMethod;
use App\Models\StatementFile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MoneyCheckCase;
use Tests\Support\StatementPdf;

/**
 * What the money check reads from outside: Fonepay's and CorporatePAY's mails,
 * and bank statements from CorporatePAY's mails or Slack. Each is off until an admin starts it, each
 * payment and line counts once, and no entry is written.
 */
class MoneyFeedsTest extends MoneyCheckCase
{
    private int $mail = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    /** The key inside a new script. */
    private function key(string $kind): string
    {
        $script = $this->postJson("{$this->base}/feeds/{$kind}/script")->assertOk()->json('script');
        $this->assertStringNotContainsString('__', $script);
        preg_match("/KEY = '(pm_\w+)'/", $script, $m);

        return $m[1];
    }

    /** @param list<array{id: string, at: string, text: string}> $mails */
    private function send(string $key, array $mails, ?string $readTo = '2026-12-18T15:40:00Z')
    {
        return $this->postJson('/api/payment-mails', ['mails' => $mails, 'read_to' => $readTo], ['Authorization' => "Bearer {$key}"]);
    }

    /** On the company's clock. */
    private function fonepay(string $at, float $amount, string $remark, string $rrn, string $number = '981****000'): array
    {
        return $this->mail($at, "Received Rs.{$amount} from {$number} for RRN {$rrn}, {$remark}. Download: x Watch: y Thank you.");
    }

    private function started(string $at, float $amount, string $type = 'Fund Transfer'): array
    {
        return $this->mail($at, "Transaction has been initiated by Maya using CORPORATEPAY. Transaction Type: {$type} Payment Channel: connectIPS (Real-Time) Transaction Amount: NRs. {$amount} For More Information, x");
    }

    private function failed(string $at, float $amount, string $remark, string $batch): array
    {
        return $this->mail($at, "Transaction initiated has been Failed at x. Batch Id: {$batch} Total Failed Transaction: 1 Total Failed Transaction Amount: NRs. {$amount} Remarks: {$remark} For More Information, x");
    }

    private function mail(string $at, string $text): array
    {
        return ['id' => 'm'.++$this->mail, 'at' => CarbonImmutable::parse($at, 'Asia/Kathmandu')->toIso8601String(), 'text' => $text];
    }

    /** A payment a day, so the mails speak for every day. */
    private function quietMails(string $from, string $to): array
    {
        $mails = [];
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $mails[] = $this->fonepay($day->toDateString().' 14:00', 11, 'a customer', '9000'.$day->format('Ymd'), '970****111');
        }

        return $mails;
    }

    // ── The mails ───────────────────────────────────────────────────────────

    public function test_only_a_key_in_use_is_heard_and_a_new_one_ends_the_old(): void
    {
        $this->assertFalse($this->getJson($this->base)->json('feeds.fonepay.on'));
        $this->send('pm_'.str_repeat('x', 48), [])->assertUnauthorized();
        $old = $this->key('fonepay');
        $this->send($old, [$this->fonepay('2026-12-10 13:00', 500, 'ravi', '100000000001')])->assertOk()->assertJson(['new' => 1]);
        $new = $this->key('fonepay');
        $this->send($old, [])->assertUnauthorized();
        $this->deleteJson("{$this->base}/feeds/fonepay")->assertOk()->assertJsonPath('feeds.fonepay.on', false);
        $this->send($new, [])->assertUnauthorized();
        $this->assertSame(1, PaymentMail::count(), 'What was read stays.');
        $this->assertStringNotContainsString($new, json_encode(DB::table('money_feeds')->get()));
    }

    public function test_only_an_admin_starts_a_source_and_no_secret_is_shown(): void
    {
        $clerk = $this->user('Clerk');
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $clerk->id, 'role' => 'accountant']);
        MoneyFeed::for($this->company->id, 'slack')->fill(['slack_bot_token' => 'xoxb-test-secret'])->save();
        Sanctum::actingAs($clerk);

        $this->postJson("{$this->base}/feeds/fonepay/script")->assertForbidden();
        $this->putJson("{$this->base}/feeds/slack", ['enabled' => false])->assertForbidden();
        $this->assertStringNotContainsString('xoxb', (string) json_encode($this->getJson($this->base)->json()));
    }

    public function test_a_payment_mailed_twice_is_one_and_a_strange_mail_is_pointed_out(): void
    {
        $key = $this->key('fonepay');
        $this->send($key, [
            $this->fonepay('2026-12-10 13:05', 500, 'ravi', '100000000001'), $this->fonepay('2026-12-10 13:00', 500, 'ravi', '100000000001'),
            $this->mail('2026-12-10 13:10', 'Your payment arrived.'),
        ])->assertOk()->assertExactJson(['new' => 1, 'known' => 1, 'unreadable' => 1]);

        $this->assertSame('2026-12-10 07:15:00', PaymentMail::sole()->at->toDateTimeString());
        $this->assertStringContainsString('1 of the last mails', $this->getJson($this->base)->json('feeds.fonepay.note'));
    }

    public function test_riders_fonepay_is_checked_from_the_mails_alone(): void
    {
        $this->switchOn();
        $this->entry($this->ravi, '2026-12-08', 0, 2000);
        $this->entry($this->ravi, '2026-12-09', 0, 700);
        $lost = $this->entry($this->sita, '2026-12-10', 0, 3000);
        $this->entry($this->sita, '2026-12-17', 0, 900);
        $this->send($this->key('fonepay'), [
            ...$this->quietMails('2026-11-20', '2026-12-18'),
            $this->fonepay('2026-12-09 13:00', 2000, 'ravi', '100000000001'),
            // His own number, and no name on this one.
            $this->fonepay('2026-12-07 13:00', 60, 'ravi', '100000000002'),
            $this->fonepay('2026-12-10 13:00', 700, 'hhh', '100000000003'),
        ])->assertOk();
        $this->entry($this->ravi, '2026-12-06', 0, 60);

        $before = $this->books();
        $page = $this->check();
        $checks = collect($page['checks'])->keyBy('name');

        $this->assertSame([['fonepay', 'not_arrived', 'Sita Rai']], array_map(fn ($g) => [$g['kind'], $g['what'], $g['subject']], $page['gaps']));
        $this->assertSame($lost->date->toDateString(), $page['gaps'][0]['date']);
        $this->assertSame([true, 3, 1, 'mails'], [$checks['fonepay']['can'], $checks['fonepay']['matched'], $checks['fonepay']['waiting'], $checks['fonepay']['by']]);
        $this->assertSame('no_statement', $checks['settled']['why']);
        $this->assertEquals($before, $this->books(), 'The check changed an entry.');
    }

    public function test_mails_that_stopped_make_nobody_late(): void
    {
        $this->switchOn();
        $this->entry($this->sita, '2026-12-10', 0, 3000);
        $this->send($this->key('fonepay'), [...$this->quietMails('2026-11-20', '2026-12-10'), ...$this->quietMails('2026-12-13', '2026-12-18')])->assertOk();

        $page = $this->check();
        $this->assertSame([], $page['gaps']);
        $this->assertSame(1, collect($page['checks'])->firstWhere('name', 'fonepay')['waiting']);
    }

    public function test_a_payment_with_a_mail_and_a_line_is_counted_once(): void
    {
        $this->switchOn();
        $bank = $this->statement('2026-11-10', '2026-12-17');
        $this->entry($this->ravi, '2026-12-08', 0, 2000);
        $this->entry($this->sita, '2026-12-08', 0, 2000);
        $this->send($this->key('fonepay'), [
            $this->fonepay('2026-12-09 13:00', 2000, 'ravi', '100000001111'),
            $this->fonepay('2026-12-09 13:05', 2000, 'sita', '100000002222'),
            $this->fonepay('2026-12-10 13:00', 800, 'a shop', '100000003333', '970****222'),
            $this->fonepay('2026-12-10 14:00', 600, 'another shop', '100000004444', '970****333'),
        ])->assertOk();
        $this->line($bank, '2026-12-09', 'ravi:IS-1-..1111-60-24-FPQR', 0, 1995);
        $this->line($bank, '2026-12-09', 'sita:IS-2-..22 22-60-24-FPQR', 0, 1995);
        $this->line($bank, '2026-12-10', 'a shop:IS-3-..3333-60-24-FPQR', 0, 595);

        $page = $this->check();
        $found = collect($page['gaps'])->mapWithKeys(fn ($g) => ["{$g['kind']}:{$g['what']}" => $g]);
        $this->assertEqualsCanonicalizing(['settled:short', 'settled:not_in_bank'], $found->keys()->all());
        $this->assertEquals([800, 600], [$found['settled:short']['expected'], $found['settled:short']['found']]);
        $this->assertSame('another shop', $found['settled:not_in_bank']['subject']);
        $this->assertSame([2, 2], collect($page['checks'])->whereIn('name', ['fonepay', 'settled'])->pluck('matched')->all());

        // The statement's word stands in for a mail that never came.
        PaymentMail::where('reference', '100000001111')->delete();
        $this->assertSame(2, collect($this->check()['checks'])->firstWhere('name', 'fonepay')['matched']);
    }

    // ── Going out ───────────────────────────────────────────────────────────

    public function test_a_failed_transfer_is_never_taken_for_paid(): void
    {
        $this->switchOn();
        $cashout = fn (string $vendor, string $number, float $amount) => CodCashout::create([
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'reference_no' => $number, 'date' => '2026-12-17',
            'total_cod_payment' => $amount, 'cashout_amount' => $amount, 'payment_method' => 'laxmi_sunrise_bank',
            'status' => 'completed', 'created_by' => $this->owner->id,
        ]);
        $cashout('Good Shop', '25480', 16000);
        $cashout('Late Shop', '25481', 700);
        $this->send($this->key('corporatepay'), [
            $this->started('2026-12-18 20:50', 16000),
            $this->failed('2026-12-18 20:56', 16000, 'Good Shop(25480)', 'B-1'), $this->failed('2026-12-18 20:56', 16000, 'Good Shop(25480)', 'B-1'),
            // This one was sent again.
            $this->started('2026-12-18 18:00', 700), $this->failed('2026-12-18 18:02', 700, 'Late Shop(25481)', 'B-2'), $this->started('2026-12-18 18:10', 700),
        ])->assertOk()->assertJson(['new' => 5, 'known' => 1]);

        $page = $this->check();
        $this->assertCount(1, $page['gaps']);
        $gap = $page['gaps'][0];
        $this->assertSame(['payout', 'failed', 'Good Shop', '25480', true], [$gap['kind'], $gap['what'], $gap['subject'], $gap['detail']['reference'], $gap['detail']['marked_paid']]);
        // Whether the other one left, only the statement can say.
        $payout = collect($page['checks'])->firstWhere('name', 'payout');
        $this->assertSame([true, 1, 1], [$payout['can'], $payout['matched'], $payout['waiting']]);

        $this->send(MoneyFeed::for($this->company->id, 'corporatepay')->newKey($this->owner), [$this->started('2026-12-18 21:20', 16000)])->assertOk();
        $this->assertSame([], $this->check()['gaps'], 'Sent again.');
    }

    public function test_a_started_transfer_is_looked_for_on_the_statement_and_apart_from_what_came_in(): void
    {
        $this->switchOn();
        $bank = $this->statement('2026-11-10', '2026-12-17');
        $this->send($this->key('corporatepay'), [
            $this->started('2026-12-08 19:00', 10000), $this->started('2026-12-09 19:00', 5000), $this->started('2026-12-09 19:05', 90000, 'Bulk Transfer'), $this->started('2026-12-16 19:00', 300),
        ])->assertOk();
        $this->line($bank, '2026-12-08', 'CIPS/Good Shop (25480)', 10008);
        // The same amount coming in is no payment going out.
        $this->line($bank, '2026-12-09', 'ravi:IS-1-..1111-60-24-FPQR', 0, 5000);

        $page = $this->check();
        $out = collect($page['gaps'])->where('kind', 'payout')->values();
        $this->assertSame([['not_in_bank', '2026-12-09']], $out->map(fn ($g) => [$g['what'], $g['date']])->all());
        $payout = collect($page['checks'])->firstWhere('name', 'payout');
        $this->assertSame([1, 2], [$payout['matched'], $payout['waiting']]);
    }

    // ── Statements by mail ──────────────────────────────────────────────────

    private const CSV = "Laxmi Sunrise,,,,\nAccount 0011 2233 4412 34,,,,\nDate,Description,Debit,Credit,Balance\n"
        ."2026-12-16,Opening day,0,100,1100\n2026-12-17,Internet,40,0,1060\n2026-12-17,ravi:IS-1-..1111-60-24-FPQR,0,495,1555\n";

    /** @param array<string, mixed> $body */
    private function statements(string $key, array $body)
    {
        return $this->postJson('/api/payment-mails/statements', $body, ['Authorization' => "Bearer {$key}"]);
    }

    private function mailed(string $id, string $contents = self::CSV, string $name = 'AccountStatement.csv'): array
    {
        return ['file' => ['id' => $id, 'at' => now()->subHour()->toIso8601String(), 'name' => $name, 'data' => base64_encode($contents)]];
    }

    public function test_a_mailed_statement_is_put_on_its_account_once(): void
    {
        $bank = $this->bank();
        $key = $this->key('corporatepay');

        $this->statements($key, ['ids' => ['18f0a:0', '18f0b:0']])->assertOk()->assertExactJson(['want' => ['18f0a:0', '18f0b:0']]);
        $this->statements($key, $this->mailed('18f0a:0'))->assertOk()->assertExactJson(['status' => 'read']);
        $this->statements($key, $this->mailed('18f0a:0'))->assertOk();
        $this->statements($key, $this->mailed('18f0b:0'))->assertOk();
        $this->statements($key, ['ids' => ['18f0a:0', '18f0b:0', '18f0c:1']])->assertExactJson(['want' => ['18f0c:1']]);

        $this->assertSame(3, BankTransaction::where('bank_account_id', $bank->id)->count());
        $this->assertSame(0, DB::table('transactions')->count() + DB::table('journal_entries')->count());
        $feeds = $this->getJson($this->base)->json('feeds');
        $this->assertSame([], $feeds['slack']['files']);
        $this->assertEqualsCanonicalizing([[3, 0], [0, 3]], array_map(fn ($f) => [$f['added'], $f['already_there']], $feeds['corporatepay']['files']));

        // Taken back like any upload, and the script is not asked for it again.
        $import = collect($feeds['corporatepay']['files'])->pluck('import_id')->filter()->sole();
        $this->deleteJson("/api/companies/{$this->company->id}/bank-reconciliation/imports/{$import}")->assertOk();
        $this->statements($key, ['ids' => ['18f0a:0', '18f0b:0']])->assertExactJson(['want' => []]);
        $this->assertSame(0, BankTransaction::count());
    }

    public function test_a_statement_mailed_before_its_account_is_here_waits_for_it(): void
    {
        $key = $this->key('corporatepay');
        $this->statements($key, $this->mailed('a:0'))->assertExactJson(['status' => 'trying']);
        $this->statements($key, ['ids' => ['a:0']])->assertExactJson(['want' => []]);
        $this->assertStringContainsString('Add the bank account', $this->getJson($this->base)->json('feeds.corporatepay.files.0.note'));

        // Another account does not help it, and it is not sent every fifteen minutes for nothing.
        $this->travel(5)->minutes();
        $bank = $this->bank();
        $bank->update(['account_number' => '99887766554433']);
        $this->statements($key, ['ids' => ['a:0']])->assertExactJson(['want' => ['a:0']]);
        $this->travel(5)->minutes();
        $this->statements($key, $this->mailed('a:0', str_replace('Account 0011 2233 4412 34', 'Account 1', self::CSV), 'AccountStatement.pdf'))->assertExactJson(['status' => 'refused']);
        $this->assertSame(0, BankTransaction::count());
    }

    public function test_the_waiting_statement_is_read_after_the_account_is_added(): void
    {
        $key = $this->key('corporatepay');
        $this->statements($key, $this->mailed('a:0'))->assertExactJson(['status' => 'trying']);
        $this->travel(5)->minutes();
        $this->bank();
        $this->statements($key, ['ids' => ['a:0']])->assertExactJson(['want' => ['a:0']]);
        $this->statements($key, $this->mailed('a:0'))->assertExactJson(['status' => 'read']);
        $this->assertSame([1, 3], [StatementFile::count(), BankTransaction::count()]);
    }

    public function test_only_corporatepays_own_key_hands_in_a_statement(): void
    {
        $this->bank();
        $this->statements('pm_nobody', $this->mailed('a:0'))->assertUnauthorized();
        $this->statements($this->key('fonepay'), $this->mailed('a:0'))->assertUnauthorized();
        $old = $this->key('corporatepay');
        $key = $this->key('corporatepay');
        $this->statements($old, $this->mailed('a:0'))->assertUnauthorized();
        $this->statements($key, [])->assertUnprocessable();
        $this->statements($key, ['ids' => ['<b>']])->assertUnprocessable();

        $wrong = str_replace("2026-12-17,Internet,40,0,1060\n", '', self::CSV);
        $this->statements($key, $this->mailed('b:0', $wrong))->assertExactJson(['status' => 'refused']);
        $this->statements($key, $this->mailed('c:0', self::CSV, 'x.exe'))->assertExactJson(['status' => 'refused']);
        $this->statements($key, ['file' => ['data' => '%%%'] + $this->mailed('d:0')['file']])->assertExactJson(['status' => 'refused']);
        $this->statements($key, ['ids' => ['b:0', 'c:0', 'd:0']])->assertExactJson(['want' => []]);
        $this->assertSame(0, BankTransaction::count());
        $this->assertSame([], Storage::disk('local')->allFiles('imports'));
    }

    public function test_only_corporatepays_script_looks_for_statements(): void
    {
        $script = fn (string $kind) => $this->postJson("{$this->base}/feeds/{$kind}/script")->json('script');
        $this->assertStringContainsString('const STATEMENTS = null;', $script('fonepay'));
        $this->assertStringContainsString('subject:\"Account Statement\" has:attachment newer_than:', $script('corporatepay'));
    }

    // ── The statement's own heading ─────────────────────────────────────────

    /** @return array{file: array<string, mixed>} */
    private function pdf(string $id, string $holder = 'PACKRS TEST PRIVATE LIMITED', string $number = '00112233441234'): array
    {
        $rows = [
            ['2026-12-10', 'CIPS/Good Shop(25480)/Good Shop(25480)/261210', 10008.0, 0.0, 90000.0],
            ['2026-12-10', 'CIPS/Good Shop(25480)/Good Shop(25480)/261210', 10008.0, 0.0, 79992.0],
            ['2026-12-11', 'CIPS/Tea Shop(25481)/Tea Shop(25481)/261211', 550.0, 0.0, 79442.0],
        ];

        return ['file' => ['subject' => 'Account Statement (Laxmi Sunrise Bank Limited)'] + $this->mailed($id, StatementPdf::make($rows, $number, holder: $holder), 'AccountStatement.PDF')['file']];
    }

    private function settled(string $vendor, string $number, float $amount): CodCashout
    {
        return CodCashout::create([
            'company_id' => $this->company->id, 'vendor_name' => $vendor, 'reference_no' => $number, 'date' => '2026-12-09',
            'collection_amount' => $amount, 'cashout_amount' => $amount, 'payment_method' => 'laxmi_sunrise_bank', 'status' => 'completed', 'created_by' => $this->owner->id,
        ]);
    }

    public function test_a_statement_adds_the_account_in_its_heading_and_marks_only_what_is_certain(): void
    {
        $this->settled('Good Shop', '25480', 10000);
        $this->settled('Tea Shop', '25481', 900);
        $key = $this->key('corporatepay');
        $entries = CodCashout::orderBy('id')->get()->toArray();

        $this->statements($key, $this->pdf('a:0'))->assertExactJson(['status' => 'read']);

        $account = BankAccount::sole();
        $this->assertSame(['PACKRS TEST PRIVATE LIMITED', '00112233441234', 'Laxmi Sunrise Bank Limited', 'SAMAKHUSI', 'current'],
            [$account->account_name, $account->account_number, $account->bank_name, $account->branch, $account->account_type]);
        // The second payment of the same settlement and the wrong amount are left for a person.
        $match = BankMatch::sole();
        $this->assertSame([true, null, 1], [$match->automatic, $match->confirmed_by, $match->lines()->count()]);
        $this->assertSame($entries, CodCashout::orderBy('id')->get()->toArray());
        $this->assertSame(0, DB::table('transactions')->count() + DB::table('journal_entries')->count());
        $file = $this->getJson($this->base)->json('feeds.corporatepay.files.0');
        $this->assertSame([3, 1, 'The account ending 1234 was added from this statement.'], [$file['added'], $file['matched'], $file['note']]);

        // One a person takes back is not made again by the next statement.
        $this->deleteJson("/api/companies/{$this->company->id}/bank-reconciliation/confirmed/{$match->id}")->assertOk();
        $this->statements($key, $this->pdf('b:0'))->assertExactJson(['status' => 'read']);
        $this->assertSame([1, 0, 3], [BankAccount::count(), BankMatch::count(), BankTransaction::count()]);
    }

    public function test_taking_a_statement_back_takes_its_own_matches_too_but_not_a_persons(): void
    {
        $this->settled('Good Shop', '25480', 10000);
        $tea = $this->settled('Tea Shop', '25481', 545);
        $key = $this->key('corporatepay');
        $this->statements($key, $this->pdf('a:0'));
        $this->assertSame(2, BankMatch::where('automatic', true)->count());
        $import = StatementFile::sole()->import_batch_id;
        $undo = "/api/companies/{$this->company->id}/bank-reconciliation";

        $mine = BankMatch::whereHas('entries', fn ($q) => $q->where('entry_id', $tea->id))->sole();
        $line = $mine->lines()->sole()->id;
        $this->deleteJson("{$undo}/confirmed/{$mine->id}")->assertOk();
        $this->postJson("{$undo}/confirm", ['bank_account_id' => BankAccount::sole()->id, 'matches' => [['lines' => [$line], 'entries' => [['type' => 'cod_cashout', 'id' => $tea->id]]]]])->assertOk();
        $this->deleteJson("{$undo}/imports/{$import}")->assertUnprocessable();
        $this->assertSame([2, 3], [BankMatch::count(), BankTransaction::count()], 'A refusal changes nothing.');

        $this->deleteJson("{$undo}/confirmed/".BankMatch::where('automatic', false)->sole()->id)->assertOk();
        $this->deleteJson("{$undo}/imports/{$import}")->assertOk();
        $this->assertSame([0, 0], [BankMatch::count(), BankTransaction::count()]);
    }

    public function test_another_holders_statement_adds_no_account(): void
    {
        $key = $this->key('corporatepay');
        $this->statements($key, $this->pdf('a:0', 'SISTER SHOP PVT LTD'))->assertExactJson(['status' => 'trying']);
        $this->assertSame([0, 0], [BankAccount::count(), BankTransaction::count()]);

        // The same last four digits are not the same account.
        $this->bank()->update(['account_number' => '99999999991234']);
        $this->statements($key, $this->pdf('b:0', 'SISTER SHOP PVT LTD'))->assertExactJson(['status' => 'trying']);
        // It is asked for again the next day, and read once its account is here.
        $this->travel(25)->hours();
        $this->statements($key, ['ids' => ['a:0', 'b:0']])->assertExactJson(['want' => ['a:0', 'b:0']]);
        BankAccount::sole()->update(['account_number' => '1234']);
        $this->statements($key, $this->pdf('a:0', 'SISTER SHOP PVT LTD'))->assertExactJson(['status' => 'read']);
        $this->assertSame(1, BankAccount::count());
    }

    // ── The heading in the books ────────────────────────────────────────────

    private function method(string $key, string $label): PaymentMethod
    {
        return PaymentMethod::firstOrCreate(['company_id' => $this->company->id, 'key' => $key], ['label' => $label, 'opening_balance' => 0, 'is_active' => true]);
    }

    /** A statement that pays this many settlements, each entered under the same heading. */
    private function paid(string $id, int $many, string $method, ?string $subject = null): array
    {
        $rows = [];
        for ($i = 0; $i < $many; $i++) {
            $number = 30000 + $i;
            $this->settled("Shop {$number}", (string) $number, 1000 + $i)->update(['payment_method' => $method]);
            $rows[] = ['2026-12-10', "CIPS/Shop {$number}({$number})/Shop", 1000.0 + $i, 0.0, 900000.0 - array_sum(range(1000, 1000 + $i))];
        }
        $file = $this->mailed($id, StatementPdf::make($rows, holder: 'PACKRS TEST PRIVATE LIMITED'), 'AccountStatement.PDF')['file'];

        return ['file' => $file + ($subject ? ['subject' => $subject] : [])];
    }

    public function test_an_account_is_tied_to_the_heading_its_entries_carry_and_takes_its_name(): void
    {
        $laxmi = $this->method('laxmi_sunrise_bank', 'laxmi Sunrise Bank');
        $this->method('nabil_bank', 'Nabil Bank');
        $key = $this->key('corporatepay');
        $balances = fn () => $this->getJson("/api/companies/{$this->company->id}/payment-methods/balances")->json('data');

        // This script did not send the subject, so nothing names the bank.
        $file = $this->paid('a:0', 25, 'laxmi_sunrise_bank');
        [$before, $entries] = [$balances(), CodCashout::orderBy('id')->get()->toArray()];
        $this->statements($key, $file)->assertExactJson(['status' => 'read']);

        $account = BankAccount::sole();
        $this->assertSame([$account->id, 'laxmi Sunrise Bank'], [$laxmi->fresh()->bank_account_id, $account->bank_name]);
        $this->assertSame([$before, $entries], [$balances(), CodCashout::orderBy('id')->get()->toArray()]);
        $this->assertSame(['laxmi Sunrise Bank', 'laxmi Sunrise Bank', []], array_values(array_intersect_key(
            $this->getJson($this->base)->json('feeds.statements.0'), array_flip(['account', 'heading', 'choices']))));

        // A person who takes it off is not overruled.
        $laxmi->fresh()->update(['bank_account_id' => null]);
        $this->statements($key, ['ids' => ['a:0']])->assertOk();
        $this->assertNull($laxmi->fresh()->bank_account_id);
    }

    public function test_an_account_already_here_is_put_right_at_the_next_look(): void
    {
        $laxmi = $this->method('laxmi_sunrise_bank', 'laxmi Sunrise Bank');
        $key = $this->key('corporatepay');
        $this->statements($key, $this->paid('a:0', 25, 'laxmi_sunrise_bank'));
        $laxmi->fresh()->update(['bank_account_id' => null]);
        BankAccount::sole()->forceFill(['bank_name' => 'Bank', 'heading_set_at' => null])->save();

        $this->statements($key, ['ids' => ['a:0']])->assertExactJson(['want' => []]);
        $this->assertSame([BankAccount::sole()->id, 'laxmi Sunrise Bank'], [$laxmi->fresh()->bank_account_id, BankAccount::sole()->bank_name]);
    }

    public function test_where_the_heading_is_not_plain_a_person_is_asked(): void
    {
        $laxmi = $this->method('laxmi_sunrise_bank', 'laxmi Sunrise Bank');
        $nabil = $this->method('nabil_bank', 'Nabil Bank');
        $key = $this->key('corporatepay');

        // The mail names one bank and the entries another.
        $this->statements($key, $this->paid('a:0', 25, 'nabil_bank', 'Account Statement (Laxmi Sunrise Bank Limited)'))->assertOk();
        $asked = $this->getJson($this->base)->json('feeds.statements.0');
        $this->assertNull($asked['heading']);
        $this->assertSame(['laxmi Sunrise Bank', 'Nabil Bank'], collect($asked['choices'])->pluck('label')->sort(SORT_FLAG_CASE | SORT_STRING)->values()->all());

        // Two headings carry the name.
        CodCashout::query()->update(['payment_method' => 'laxmi_sunrise_bank']);
        $second = $this->method('laxmi_sunrise_two', 'Laxmi Sunrise Bank 2');
        $this->statements($key, ['ids' => ['a:0']]);
        $this->assertSame(0, PaymentMethod::whereNotNull('bank_account_id')->count());

        // The answer, and then it is settled.
        $this->putJson("/api/companies/{$this->company->id}/payment-methods/{$laxmi->id}", ['bank_account_id' => $asked['id']])->assertOk();
        $this->statements($key, ['ids' => ['a:0']]);
        $this->assertSame('laxmi Sunrise Bank', $this->getJson($this->base)->json('feeds.statements.0.heading'));
        $this->assertNull($second->fresh()->bank_account_id ?? $nabil->fresh()->bank_account_id);
    }

    public function test_a_few_entries_do_not_decide_the_heading(): void
    {
        $this->method('laxmi_sunrise_bank', 'laxmi Sunrise Bank');
        $key = $this->key('corporatepay');
        $this->statements($key, $this->paid('a:0', 5, 'laxmi_sunrise_bank'))->assertOk();
        $this->assertSame([0, 'Bank'], [PaymentMethod::whereNotNull('bank_account_id')->count(), BankAccount::sole()->bank_name]);
        // The bank's own name is enough where it fits one heading.
        BankAccount::sole()->update(['bank_name' => 'Laxmi Sunrise Bank Limited']);
        $this->statements($key, ['ids' => ['a:0']]);
        $this->assertSame([1, 'Laxmi Sunrise Bank Limited'], [PaymentMethod::whereNotNull('bank_account_id')->count(), BankAccount::sole()->bank_name]);
    }

    // ── Slack ───────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $messages */
    private function slack(array $messages, array $files, array $replies = [], string $scopes = 'channels:history,files:read,chat:write'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([
            'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team' => 'T', 'user' => 'bot'], 200, ['x-oauth-scopes' => $scopes]),
            'slack.com/api/conversations.history*' => Http::response(['ok' => true, 'messages' => $messages]),
            'slack.com/api/conversations.replies*' => Http::response(['ok' => true, 'messages' => $replies]),
            'slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
            'files.slack.com/*' => fn ($request) => Http::response($files[basename((string) parse_url($request->url(), PHP_URL_PATH))] ?? '<html>', 200,
                ['Content-Type' => isset($files[basename((string) parse_url($request->url(), PHP_URL_PATH))]) ? 'application/octet-stream' : 'text/html']),
        ]);
    }

    private function message(string $id, string $name, array $other = []): array
    {
        return $other + ['ts' => (string) (now()->subHour()->timestamp).".{$id}", 'user' => 'U1', 'files' => [[
            'id' => "F{$id}", 'name' => $name, 'size' => 900, 'url_private_download' => "https://files.slack.com/{$name}",
        ]]];
    }

    private function slackOn(): void
    {
        MoneyFeed::for($this->company->id, 'slack')->fill([
            'enabled' => true, 'enabled_by' => $this->owner->id, 'slack_bot_token' => 'xoxb-test', 'slack_channel_id' => 'C0123456789',
        ])->save();
    }

    private function answers(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_contains($r->url(), 'chat.postMessage'))->map(fn ($r) => $r['text'])->values()->all();
    }

    public function test_slack_is_switched_on_only_when_it_works(): void
    {
        $this->slack([], [], scopes: 'chat:write,channels:history');
        $this->putJson("{$this->base}/feeds/slack", ['enabled' => true, 'slack_channel_id' => 'C0123456789'])->assertUnprocessable()->assertJsonPath('problems.0', 'Paste the Slack bot token first.');
        $this->putJson("{$this->base}/feeds/slack", ['enabled' => true, 'slack_channel_id' => 'C0123456789', 'slack_bot_token' => 'xoxb-test'])
            ->assertUnprocessable()->assertJsonPath('feeds.slack.on', false)->assertJsonPath('feeds.slack.has_token', true);
        $this->slack([], []);
        $this->putJson("{$this->base}/feeds/slack", ['enabled' => true, 'slack_channel_id' => 'C0123456789'])->assertOk()->assertJsonPath('feeds.slack.on', true);
        $this->assertStringNotContainsString('xoxb', (string) DB::table('money_feeds')->value('slack_bot_token'));
    }

    public function test_a_statement_in_slack_is_put_on_its_account_once_and_answered(): void
    {
        $bank = $this->bank();
        $this->slackOn();
        $twice = [$this->message('1', 'statement.csv'), $this->message('2', 'the-same-again.csv'), $this->message('3', 'photo.png'), $this->message('4', 'report.pdf', ['bot_id' => 'B1'])];
        $this->slack($twice, ['statement.csv' => self::CSV, 'the-same-again.csv' => self::CSV]);

        $this->artisan('money:statements')->assertSuccessful();
        $this->artisan('money:statements')->assertSuccessful();

        $this->assertSame(3, BankTransaction::where('bank_account_id', $bank->id)->count());
        $this->assertSame(['Read. 3 new lines, 16 Dec to 17 Dec.', 'Read. All of it was already there, 16 Dec to 17 Dec.'], $this->answers());
        $this->assertSame(0, DB::table('transactions')->count() + DB::table('journal_entries')->count());
        $page = $this->getJson($this->base)->json('feeds');
        $this->assertSame([['Laxmi Sunrise', '1234', '2026-12-17']], array_map(fn ($s) => [$s['account'], $s['ends'], $s['to']], $page['statements']));
        $this->assertCount(2, $page['slack']['files']);

        // What Slack brought can be taken back like any upload.
        $this->deleteJson("/api/companies/{$this->company->id}/bank-reconciliation/imports/".collect($page['slack']['files'])->pluck('import_id')->filter()->first())->assertOk();
        $this->assertSame(0, BankTransaction::count());
        $this->artisan('money:statements')->assertSuccessful();
        $this->assertSame(0, BankTransaction::count(), 'It came back by itself.');
    }

    public function test_one_sent_as_an_answer_to_a_reminder_is_found(): void
    {
        $this->bank();
        $this->slackOn();
        $reminder = ['ts' => '1.1', 'bot_id' => 'B1', 'reply_count' => 1];
        $this->slack([$reminder], ['statement.csv' => self::CSV], [$reminder, $this->message('1', 'statement.csv', ['thread_ts' => '1.1'])]);

        $this->artisan('money:statements')->assertSuccessful();
        $this->assertSame(3, BankTransaction::count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'chat.postMessage') && $r['thread_ts'] === '1.1');
    }

    public function test_a_file_that_does_not_prove_itself_adds_nothing(): void
    {
        $this->bank();
        $this->bank('Nabil')->update(['account_number' => '99887766554433']);
        $this->slackOn();
        $this->slack([$this->message('1', 'short.csv'), $this->message('2', 'list.csv'), $this->message('3', 'whose.csv'), $this->message('4', 'broken.xlsx')], [
            'short.csv' => str_replace("2026-12-17,Internet,40,0,1060\n", '', self::CSV),
            'list.csv' => "name,phone\nx,1\n",
            'whose.csv' => str_replace('0011 2233 4412 34', '', self::CSV),
            'broken.xlsx' => 'not a sheet',
        ]);

        $this->artisan('money:statements')->assertSuccessful();

        $this->assertSame(0, BankTransaction::count());
        $this->assertSame([StatementFile::REFUSED], StatementFile::pluck('status')->unique()->all());
        $this->assertCount(4, $this->answers());
        $this->assertStringContainsString('do not add up', $this->answers()[0]);
        $this->assertStringContainsString('which bank account', $this->answers()[2]);
        $this->assertSame([], Storage::disk('local')->allFiles('imports'));
    }

    public function test_slacks_own_trouble_is_tried_again_and_a_missing_account_waits(): void
    {
        $this->slackOn();
        $message = $this->message('1', 'statement.csv');
        $this->slack([$message], []);
        $this->artisan('money:statements')->assertSuccessful();
        $this->assertStringContainsString('Add the bank account', $this->getJson($this->base)->json('feeds.slack.note'));

        $this->bank();
        $this->artisan('money:statements')->assertSuccessful();
        $this->assertSame(StatementFile::TRYING, StatementFile::sole()->status);
        $this->assertSame([], $this->answers());

        $this->slack([$message], ['statement.csv' => self::CSV]);
        $this->artisan('money:statements')->assertSuccessful();
        $this->assertSame([StatementFile::READ, 3], [StatementFile::sole()->status, BankTransaction::count()]);
    }

    public function test_nothing_is_asked_of_slack_while_it_is_off(): void
    {
        $this->artisan('money:statements')->assertSuccessful();
        Http::assertNothingSent();
    }
}

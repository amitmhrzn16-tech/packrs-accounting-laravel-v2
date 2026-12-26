<?php

namespace Tests\Unit;

use App\Services\Banking\StatementDays;
use App\Services\Banking\StatementFile;
use App\Services\MoneyCheck\PaymentMails;
use App\Services\MoneyCheck\PaymentPairs;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Payment mails, and finding each payment on a statement. Every name, number and amount is made up. */
class PaymentMailsTest extends TestCase
{
    public function test_a_fonepay_mail_is_read_as_text_and_as_a_table(): void
    {
        $said = PaymentMails::fonepay("Received Rs.1,234.50 from 981****000 for RRN 100000000001, ravi nov 3. Download: example.test Watch: x\r\n Thank you.");
        $this->assertSame(['kind' => 'fonepay', 'reference' => '100000000001', 'amount' => 1234.5, 'party' => '981****000', 'remark' => 'ravi nov 3'], $said);
        $this->assertSame('Others: sita', PaymentMails::fonepay("| Received Rs.500\n from 981****000 for RRN AB1C2D3E4F5, Others: sita. Download: x |")['remark']);
        $this->assertNull(PaymentMails::fonepay('Received Rs.500 from 981****000 for RRN 100000000002, . Download: x')['remark']);
        $this->assertNull(PaymentMails::fonepay('Your one-time code is 123456'));
    }

    public function test_corporatepay_says_started_or_failed_and_never_the_other(): void
    {
        $started = PaymentMails::corporatePay("| Transaction has been initiated by *Maya* using CORPORATEPAY. Please log in. |\n| Transaction Type: | Fund Transfer |\n| Payment Channel: | connectIPS (Real-Time) |\n| Transaction Amount: | NRs. 32000 |\n\nFor More Information", 'mail-1');
        $this->assertSame(['started', 'mail-1', 32000.0, 'Maya', 'Fund Transfer', 'connectIPS (Real-Time)'],
            [$started['kind'], $started['reference'], $started['amount'], $started['party'], $started['remark'], $started['channel']]);

        $failed = PaymentMails::corporatePay('Transaction initiated has been Failed at 2026-11-20 20:56:05.591. Please log in. Batch Id: 201126-100 Total Failed Transaction: 1 Total Failed Transaction Amount: NRs. 16000.00 Remarks: Good Shop(25480) For More Information, x', 'mail-2');
        $this->assertSame(['failed', '201126-100', 16000.0, 'Good Shop(25480)', 1],
            [$failed['kind'], $failed['reference'], $failed['amount'], $failed['remark'], $failed['payments']]);
        $this->assertNull(PaymentMails::corporatePay('Your OTP is 1234', 'mail-3'));
    }

    public function test_a_silence_of_fonepays_mails_is_not_an_unpaid_day(): void
    {
        $at = fn (string $t) => CarbonImmutable::parse($t, 'Asia/Kathmandu')->utc();
        $times = collect(['2026-11-10 13:00', '2026-11-11 12:00', '2026-11-14 12:30', '2026-11-15 14:00', '2026-11-16 15:00'])->map($at);

        // Nobody can say what was paid from the 11th to the 14th.
        $this->assertSame([['from' => '2026-11-10', 'to' => '2026-11-10'], ['from' => '2026-11-15', 'to' => '2026-11-16']],
            PaymentMails::covered($times, $at('2026-11-16 21:00'), 'Asia/Kathmandu'));
        // The script has not been heard since: the last day may be half.
        $this->assertSame([['from' => '2026-11-15', 'to' => '2026-11-15']],
            PaymentMails::covered(collect(['2026-11-15 14:00', '2026-11-16 15:00'])->map($at), null, 'Asia/Kathmandu'));
    }

    public function test_a_payment_is_found_by_its_number_whoever_paid_the_same_amount(): void
    {
        $pay = fn (string $id, string $rrn, string $payer, float $amount, string $date = '2026-11-19') => compact('id', 'date', 'payer', 'amount') + ['reference' => $rrn];
        $line = fn (string $id, string $text, float $amount, string $date = '2026-11-19') => compact('id', 'date', 'text', 'amount');

        $pairs = PaymentPairs::fonepay(
            [$pay('a', '100000001111', 'ravi', 500), $pay('b', '100000002222', 'ravi', 500), $pay('c', 'AB1C2D3E4F5', 'Others: sita', 700),
                $pay('d', '100000004444', 'bishnu kumari thapa', 900), $pay('e', '100000005555', 'ravi', 800), $pay('f', '100000006666', 'ravi', 100)],
            [$line('2', 'ravi:IS-10-..2222-60- 24-FPQR', 495), $line('1', 'ravi:IS-11-..11 11-60-24-FPQR', 495), $line('3', 'Others sita:IS-12-AB1C2D3E4F5- 60-24-FPQR', 695),
                $line('4', 'bishnu kumari thapa:IS-13- ..4', 895), $line('5', 'ravi:IS-14-..5555-60-24-FPQR', 595), $line('6', 'ravi:IS-15-..9999-60-24-FPQR', 95)],
        );

        ksort($pairs);
        $this->assertSame(['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4', 'e' => '5'], $pairs);
        $this->assertFalse(PaymentPairs::fits(800, 595));
    }

    public function test_a_transfer_going_out_carries_its_fee_and_each_line_is_one_transfer(): void
    {
        $pairs = PaymentPairs::goingOut(
            [['id' => 'a', 'date' => '2026-11-19', 'amount' => 10000.0], ['id' => 'b', 'date' => '2026-11-19', 'amount' => 10000.0], ['id' => 'c', 'date' => '2026-11-19', 'amount' => 400.0]],
            [['id' => '1', 'date' => '2026-11-19', 'amount' => 10008.0], ['id' => '2', 'date' => '2026-11-21', 'amount' => 10008.0], ['id' => '3', 'date' => '2026-11-18', 'amount' => 402.0], ['id' => '4', 'date' => '2026-11-19', 'amount' => 399.0]],
        );

        $this->assertSame(['a' => '1', 'b' => '2'], $pairs);
    }

    public function test_half_a_day_on_a_statement_is_left_out_until_the_rest_is_there(): void
    {
        $line = fn (string $date, float $in, float $balance) => ['date' => $date, 'debit' => 0.0, 'credit' => $in, 'balance' => $balance];
        $whole = [$line('2026-11-17', 100, 1100), $line('2026-11-18', 50, 1150), $line('2026-11-19', 10, 1160), $line('2026-11-19', 20, 1180), $line('2026-11-20', 5, 1185)];

        $this->assertSame([['from' => '2026-11-17', 'to' => '2026-11-20']], StatementDays::covered(collect($whole)));
        unset($whole[3]);
        $this->assertSame([['from' => '2026-11-17', 'to' => '2026-11-18'], ['from' => '2026-11-20', 'to' => '2026-11-20']], StatementDays::covered(collect($whole)));
    }

    public function test_a_statement_has_to_add_up_oldest_or_newest_first(): void
    {
        $lines = [
            ['date' => '2026-11-17', 'debit' => 0.0, 'credit' => 100.0, 'balance' => 1100.0],
            ['date' => '2026-11-18', 'debit' => 40.0, 'credit' => 0.0, 'balance' => 1060.0],
            ['date' => '2026-11-19', 'debit' => 0.0, 'credit' => 10.5, 'balance' => 1070.5],
        ];
        $this->assertTrue(StatementFile::addsUp($lines));
        $this->assertTrue(StatementFile::addsUp(array_reverse($lines)));
        unset($lines[1]);
        $this->assertFalse(StatementFile::addsUp($lines));
        $this->assertFalse(StatementFile::addsUp([]));
    }
}

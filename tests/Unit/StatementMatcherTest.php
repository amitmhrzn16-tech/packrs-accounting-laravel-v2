<?php

namespace Tests\Unit;

use App\Services\Banking\StatementMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Which entry a statement line belongs to, from remarks written the way the
 * office writes them.
 */
class StatementMatcherTest extends TestCase
{
    private function out(string $id, string $date, string $text, float $amount): array
    {
        return ['id' => $id, 'date' => $date, 'description' => $text, 'debit' => $amount, 'credit' => 0.0];
    }

    private function in(string $id, string $date, string $text, float $amount): array
    {
        return ['id' => $id, 'date' => $date, 'description' => $text, 'debit' => 0.0, 'credit' => $amount];
    }

    private function cod(string $id, string $date, string $vendor, ?string $number, float $amount): array
    {
        return ['id' => $id, 'date' => $date, 'vendor' => $vendor, 'reference' => $number, 'amount' => $amount];
    }

    private function match(array $lines, array $cashouts = [], array $other = [], array $paid = []): array
    {
        return (new StatementMatcher)->match($lines, ['cashouts' => $cashouts] + $other, $paid);
    }

    /** @return array<string, array{0: string, 1: list<string>}> line → its state and entries */
    private function answers(array $result): array
    {
        $answers = [];
        foreach ($result['groups'] as $group) {
            foreach ($group['lines'] as $line) {
                $answers[$line] = [$group['state'], array_column($group['entries'], 'id')];
            }
        }
        ksort($answers);

        return $answers;
    }

    public function test_settlement_number_and_amount_with_the_banks_fee_is_certain(): void
    {
        $result = $this->match(
            [
                $this->out('a', '2026-11-02', 'CIPS/Glamglitz (25480)/Glamglitz (25480)/261102-4997', 10008),
                $this->out('b', '2026-11-02', 'CIPS//ACCOUNTFT:KUMARI EXPRESS PVT. /cod of poon(25481)', 500),
            ],
            [
                $this->cod('c1', '2026-11-02', 'Glamglitz', '25480', 10000),
                $this->cod('c2', '2026-11-01', 'POON', '25481', 500),
                $this->cod('c3', '2026-11-02', 'Glamglitz', '25499', 10000),
            ],
        );

        $this->assertSame(['a' => ['certain', ['c1']], 'b' => ['certain', ['c2']]], $this->answers($result));
        $this->assertSame(8.0, $result['groups'][0]['difference']);
        $this->assertSame(['c3'], $result['unpaid']);
        $this->assertSame([], $result['unmatched']);
    }

    public function test_two_settlements_in_one_payment_and_one_in_two(): void
    {
        $result = $this->match(
            [
                $this->out('a', '2026-11-02', 'CIPS/Tra (25480/25481)/Tra', 1508),
                $this->out('b', '2026-11-03', 'CIPS/Lito (25490)/Lito', 60008),
                $this->out('c', '2026-11-03', 'CIPS/Lito (25490)/Lito', 40008),
            ],
            [
                $this->cod('c1', '2026-11-02', 'Tra', '25480', 1000),
                $this->cod('c2', '2026-11-02', 'Tra', '25481', 500),
                $this->cod('c3', '2026-11-03', 'Lito', '25490', 100000),
            ],
        );

        $this->assertSame([
            'a' => ['certain', ['c1', 'c2']], 'b' => ['certain', ['c3']], 'c' => ['certain', ['c3']],
        ], $this->answers($result));
    }

    public function test_the_same_number_paid_again_is_a_possible_double_payment(): void
    {
        $result = $this->match(
            [
                $this->out('first', '2026-10-15', 'CIPS/Feeman (25979)/Feeman', 38928),
                $this->out('again', '2026-10-16', 'CIPS/Feeman (25979)/Feeman', 38928),
            ],
            [$this->cod('c1', '2026-10-15', 'Feeman', '25979', 38920)],
        );

        $this->assertSame(['again' => ['repeat', ['c1']], 'first' => ['certain', ['c1']]], $this->answers($result));
        $this->assertSame(['first'], $result['groups'][1]['earlier']);
    }

    public function test_a_payment_confirmed_earlier_still_shows_up_a_second_one(): void
    {
        $result = $this->match(
            [$this->out('again', '2026-10-16', 'CIPS/Feeman (25979)/Feeman', 38928)],
            [$this->cod('c1', '2026-10-15', 'Feeman', '25979', 38920)],
            paid: ['c1' => ['confirmed-line']],
        );

        $this->assertSame(['again' => ['repeat', ['c1']]], $this->answers($result));
        $this->assertSame(['confirmed-line'], $result['groups'][0]['earlier']);
        $this->assertSame([], $result['unpaid']);
    }

    public function test_the_wrong_number_with_the_right_vendor_and_amount_is_not_called_a_double(): void
    {
        $result = $this->match(
            [
                $this->out('a', '2026-10-15', 'CIPS/Feeman (25979)/Feeman', 508),
                $this->out('b', '2026-10-17', 'CIPS/Feeman (25979)/Feeman', 508),
            ],
            [
                $this->cod('c1', '2026-10-15', 'Feeman', '25979', 500),
                $this->cod('c2', '2026-10-17', 'Feeman', '26001', 500),
            ],
        );

        $this->assertSame(['a' => ['certain', ['c1']], 'b' => ['likely', ['c2']]], $this->answers($result));
    }

    public function test_a_payment_the_bank_returned_pays_nothing(): void
    {
        $result = $this->match(
            [
                $this->out('sent', '2026-10-15', 'CIPS/Naturasoul (26078)/Naturasoul/261015', 2308),
                $this->in('back', '2026-10-16', 'Rev-CIPS/Naturasoul (26078)/Naturasoul/261015', 2308),
                $this->out('resent', '2026-10-16', 'CIPS/Naturasoul (26078)/Naturasoul/261016', 2308),
            ],
            [$this->cod('c1', '2026-10-15', 'Naturasoul', '26078', 2300)],
        );

        $this->assertSame([
            'back' => ['returned', []], 'resent' => ['certain', ['c1']], 'sent' => ['returned', []],
        ], $this->answers($result));
    }

    public function test_without_a_number_vendor_amount_and_date_make_it_likely(): void
    {
        $result = $this->match(
            [
                $this->out('a', '2026-10-15', 'CIPS/cod of Mato Crafts/cod of Mato', 9708),
                $this->out('b', '2026-10-15', 'CIPS/cod of Emaera/cod of Emaera', 708),
                $this->out('c', '2026-10-15', 'CIPS/cod of Somebody Else/cod', 9708),
            ],
            [
                $this->cod('c1', '2026-10-14', 'mato crafts', '24169', 9700),
                $this->cod('c2', '2026-10-15', 'Emaera', '24170', 700),
                $this->cod('c3', '2026-10-01', 'Emaera', '24001', 700),
            ],
        );

        $this->assertSame(['a' => ['likely', ['c1']], 'b' => ['check', ['c2']]], $this->answers($result));
        $this->assertSame(['c'], $result['unmatched']);
        $this->assertSame(['c3'], $result['unpaid']);
    }

    public function test_the_right_number_for_another_amount_says_the_difference(): void
    {
        $result = $this->match(
            [$this->out('a', '2026-10-15', 'CIPS/Amorelle (25016)/Amorelle', 100002)],
            [$this->cod('c1', '2026-10-15', 'AMORELLE', '25016', 147435)],
        );

        $this->assertSame(['a' => ['differs', ['c1']]], $this->answers($result));
        $this->assertSame(-47433.0, $result['groups'][0]['difference']);
    }

    /** Settlement numbers started again from 1 once, so an old one can be anybody's. */
    public function test_a_short_number_under_another_name_needs_the_amount_and_a_persons_eye(): void
    {
        $result = $this->match(
            [
                $this->out('a', '2026-10-15', 'CIPS/Glamglitz (1390)/Glamglitz', 1008),
                $this->out('b', '2026-10-15', 'CIPS/Glamglitz (1391)/Glamglitz', 5008),
            ],
            [
                $this->cod('c1', '2026-10-15', 'Kiyowo Nepal', '1390', 1000),
                $this->cod('c2', '2026-10-15', 'Kiyowo Nepal', '1391', 1000),
            ],
        );

        $this->assertSame(['a' => ['likely', ['c1']]], $this->answers($result));
        $this->assertSame(['b'], $result['unmatched']);
    }

    public function test_ncm_is_matched_a_day_at_a_time(): void
    {
        $transfers = [
            ['id' => 'n1', 'date' => '2026-06-01', 'reference' => 'COD1', 'amount' => 1000.0],
            ['id' => 'n2', 'date' => '2026-06-01', 'reference' => 'COD2', 'amount' => 500.0],
            ['id' => 'n3', 'date' => '2026-06-05', 'reference' => 'COD3', 'amount' => 900.0],
        ];
        $result = $this->match([
            $this->in('a', '2026-06-01', 'CIPS/NCM COD/NEPAL CAN MOVE', 992),
            $this->in('b', '2026-06-01', 'CIPS/NCM COD/NEPAL CAN MOVE', 492),
            $this->in('c', '2026-06-05', 'CIPS/NCM COD/NEPAL CAN MOVE', 300),
            $this->in('d', '2026-08-05', 'CIPS/NCM COD/NEPAL CAN MOVE', 300),
        ], other: ['ncm' => $transfers]);

        $this->assertSame([
            'a' => ['certain', ['n1', 'n2']], 'b' => ['certain', ['n1', 'n2']], 'c' => ['differs', ['n3']],
        ], $this->answers($result));
        $this->assertSame(['d'], $result['unmatched']);
    }

    public function test_deposits_salaries_and_expenses_go_by_amount_and_date(): void
    {
        $result = $this->match([
            $this->in('cash', '2026-06-02', 'CASH DEPOSITED BY RAM', 50000),
            $this->in('named', '2026-06-02', 'salin maharjan:IS-1-2-FPQR', 700),
            $this->in('plain', '2026-06-02', 'okay:IS-3-4-FPQR', 900),
            $this->out('cheque', '2026-06-05', '94339018 CASH WITHDRAWAL BY ROSHAN', 18000),
            $this->out('salary', '2026-06-05', 'CIPS/salary jestha/salary', 21008),
            $this->out('bill', '2026-06-06', 'CIPS/internet/internet bill', 2508),
            $this->out('twice', '2026-06-06', 'CIPS/paper/paper', 300),
        ], other: [
            'deposits' => [
                ['id' => 'd1', 'date' => '2026-06-01', 'reference' => null, 'amount' => 50000.0, 'cash' => true],
                ['id' => 'd2', 'date' => '2026-06-02', 'reference' => 'Dipak', 'amount' => 700.0, 'cash' => false],
                ['id' => 'd3', 'date' => '2026-06-01', 'reference' => 'Salin COD', 'amount' => 700.0, 'cash' => false],
                ['id' => 'd4', 'date' => '2026-06-02', 'reference' => 'Rohit', 'amount' => 900.0, 'cash' => false],
            ],
            'salaries' => [
                ['id' => 's1', 'date' => '2026-06-04', 'reference' => '9018', 'amount' => 18000.0],
                ['id' => 's2', 'date' => '2026-06-04', 'reference' => null, 'amount' => 21000.0],
            ],
            'expenses' => [
                ['id' => 'e1', 'date' => '2026-06-05', 'text' => 'Internet', 'amount' => 2500.0],
                ['id' => 'e2', 'date' => '2026-06-05', 'text' => 'Paper', 'amount' => 300.0],
                ['id' => 'e3', 'date' => '2026-06-06', 'text' => 'Paper', 'amount' => 300.0],
            ],
        ]);

        $this->assertSame([
            'bill' => ['likely', ['e1']], 'cash' => ['certain', ['d1']], 'cheque' => ['certain', ['s1']],
            'named' => ['certain', ['d3']], 'plain' => ['likely', ['d4']], 'salary' => ['likely', ['s2']],
        ], $this->answers($result));
        // Two expenses fit, so neither is offered.
        $this->assertSame(['twice'], $result['unmatched']);
    }

    public function test_an_entry_is_never_offered_to_two_lines(): void
    {
        $result = $this->match([
            $this->in('a', '2026-06-02', 'x:IS-1-FPQR', 700),
            $this->in('b', '2026-06-02', 'y:IS-2-FPQR', 700),
        ], other: ['deposits' => [
            ['id' => 'd1', 'date' => '2026-06-02', 'reference' => '', 'amount' => 700.0, 'cash' => false],
        ]]);

        $this->assertCount(1, $result['groups']);
        $this->assertCount(1, $result['unmatched']);
    }
}

<?php

namespace Tests\Unit;

use App\Services\MoneyCheck\FonepayArrivals;
use App\Services\MoneyCheck\RiderClues;
use App\Services\MoneyCheck\RiderHandovers;
use PHPUnit\Framework\TestCase;

/** The two comparisons behind the money check, on plain rows. */
class MoneyCheckPiecesTest extends TestCase
{
    /** @param array<string, float> $delivered @param list<array{0: string, 1: float}> $entries */
    private function handovers(array $delivered, array $entries): array
    {
        return (new RiderHandovers)->match($delivered, array_map(
            fn ($e, $i) => ['id' => "e{$i}", 'date' => $e[0], 'amount' => $e[1]], $entries, array_keys($entries)));
    }

    private function what(array $found): array
    {
        return array_count_values(array_column($found, 'what'));
    }

    public function test_the_same_money_a_day_apart_is_not_a_difference(): void
    {
        // The rider dates it by the round, the DMS by the morning after.
        $found = $this->handovers(
            ['2026-12-10' => 1000, '2026-12-11' => 2500, '2026-12-12' => 4100],
            [['2026-12-09', 1000], ['2026-12-10', 2500], ['2026-12-11', 4100]],
        );

        $this->assertSame(['matched' => 3], $this->what($found));
    }

    public function test_the_same_date_wins_over_a_day_close_by(): void
    {
        $found = $this->handovers(['2026-12-10' => 500, '2026-12-11' => 500], [['2026-12-11', 500]]);

        $this->assertSame(['no_entry' => 1, 'matched' => 1], $this->what($found));
        $this->assertSame(['2026-12-10'], $found[0]['dates']);
    }

    public function test_two_days_in_one_entry_and_one_day_in_two(): void
    {
        $together = $this->handovers(['2026-12-10' => 700, '2026-12-11' => 900], [['2026-12-10', 1600]]);
        $this->assertSame(['matched' => 1], $this->what($together));
        $this->assertSame(['2026-12-10', '2026-12-11'], $together[0]['dates']);

        $apart = $this->handovers(['2026-12-11' => 1600], [['2026-12-10', 700], ['2026-12-11', 900]]);
        $this->assertSame(['matched' => 1], $this->what($apart));
        $this->assertSame(['e0', 'e1'], $apart[0]['entries']);
    }

    public function test_a_real_difference_names_the_amount(): void
    {
        $found = $this->handovers(['2026-12-10' => 5000], [['2026-12-10', 4600]]);

        $this->assertSame('differs', $found[0]['what']);
        $this->assertSame(-400.0, $found[0]['difference']);
    }

    public function test_sums_that_all_but_agree_are_one_difference_and_not_two(): void
    {
        $found = $this->handovers(['2026-12-11' => 9000], [['2026-12-10', 6000], ['2026-12-11', 2900]]);

        $this->assertSame(['differs' => 1], $this->what($found));
        $this->assertSame(-100.0, $found[0]['difference']);
    }

    public function test_a_delivery_with_no_entry_and_an_entry_with_no_delivery(): void
    {
        $found = $this->handovers(['2026-12-10' => 3000], [['2026-12-20', 800]]);

        $this->assertSame(['no_entry', 'no_delivery'], array_column($found, 'what'));
        $this->assertSame([-3000.0, 800.0], array_column($found, 'difference'));
    }

    public function test_a_day_of_prepaid_parcels_asks_for_nothing(): void
    {
        $this->assertSame([], $this->handovers(['2026-12-10' => 0], []));
    }

    public function test_every_rupee_is_counted_once_whatever_the_rows(): void
    {
        mt_srand(7);
        for ($round = 0; $round < 60; $round++) {
            $delivered = $entries = [];
            foreach (range(10, 20) as $d) {
                if (mt_rand(0, 3) > 0) {
                    $delivered["2026-12-{$d}"] = mt_rand(1, 40) * 100;
                }
                if (mt_rand(0, 3) > 0) {
                    $entries[] = ["2026-12-{$d}", mt_rand(1, 40) * 100];
                }
            }
            $found = $this->handovers($delivered, $entries);

            $this->assertEqualsWithDelta(array_sum($delivered), array_sum(array_column($found, 'expected')), 0.01);
            $this->assertEqualsWithDelta(array_sum(array_column($entries, 1)), array_sum(array_column($found, 'found')), 0.01);
            $used = array_merge(...array_column($found, 'entries'));
            $this->assertSame(count($entries), count(array_unique($used)));
        }
    }

    /** @param array<string, mixed> $over */
    private function clues(float $difference, array $over = []): array
    {
        $gap = ['what' => 'differs', 'dates' => ['2026-12-14'], 'entry_dates' => ['2026-12-14'], 'entries' => ['e0'], 'expected' => 5000.0, 'found' => 5000.0 + $difference, 'difference' => $difference];
        $given = $over + ['parcels' => [], 'entries' => [], 'rejected' => [], 'noCash' => []];

        return array_filter(RiderClues::for($gap, $given['parcels'], $given['entries'], $given['rejected'], $given['noCash']));
    }

    public function test_a_clue_is_only_given_when_it_points_somewhere(): void
    {
        $parcel = fn (string $number, string $group = 'Online Pay') => ['date' => '2026-12-14', 'amount' => 400.0, 'number' => $number, 'group' => $group];
        $this->assertSame(['parcels' => 3, 'same_parcels' => ['A', 'B', 'C']], $this->clues(-400, ['parcels' => array_map($parcel, ['A', 'B', 'C'])]));
        $this->assertSame(['parcels' => 4], $this->clues(-400, ['parcels' => array_map($parcel, ['A', 'B', 'C', 'D'])]));
        $this->assertSame(['no_cash' => ['group' => 'Online Pay', 'numbers' => ['A']]], $this->clues(400, ['noCash' => [$parcel('A')]]));
        $this->assertSame([], $this->clues(400, ['noCash' => [$parcel('A'), $parcel('B', 'Cancelled')]]));
        $this->assertSame([], $this->clues(400, ['noCash' => [['date' => '2026-12-12'] + $parcel('A')]]));

        // Its own entry is not a second one, nor is one a week away.
        $entry = fn (string $id, string $date) => ['id' => $id, 'date' => $date, 'amount' => 400.0];
        $this->assertSame([], $this->clues(400, ['entries' => [$entry('e0', '2026-12-14'), $entry('e1', '2026-12-21')]]));
        $this->assertSame(['twice' => ['2026-12-13']], $this->clues(400, ['entries' => [$entry('e1', '2026-12-13')]]));

        $this->assertSame(['rejected' => [['date' => '2026-12-14', 'amount' => 5000.0]]], $this->clues(-400, ['rejected' => [
            ['date' => '2026-12-14', 'amount' => 5000.0], ['date' => '2026-12-13', 'amount' => 5000.0],
        ]]));
    }

    // ── Fonepay ─────────────────────────────────────────────────────────────

    /** @param list<array{0: string, 1: string, 2: float, 3?: float}> $entries @param list<array{0: string, 1: string, 2: float}> $lines */
    private function fonepay(array $entries, array $lines): array
    {
        return (new FonepayArrivals)->match(
            array_map(fn ($e, $i) => ['id' => "e{$i}", 'date' => $e[0], 'person' => $e[1], 'name' => $e[1], 'amount' => $e[2], 'cash' => $e[3] ?? 0.0], $entries, array_keys($entries)),
            array_map(fn ($l, $i) => ['id' => "l{$i}", 'date' => $l[0], 'text' => $l[1].':IS-100-..200-1-24-FPQR', 'amount' => $l[2]], $lines, array_keys($lines)),
        );
    }

    public function test_a_payment_arrives_the_next_day_less_the_banks_fee(): void
    {
        $found = $this->fonepay([['2026-11-10', 'Ravi Lama', 2000]], [['2026-11-11', 'pay ravi', 1995]]);

        $this->assertSame('matched', $found[0]['what']);
        $this->assertSame(0.0, $found[0]['difference']);
    }

    public function test_the_riders_own_name_comes_before_an_equal_amount(): void
    {
        $found = $this->fonepay(
            [['2026-11-10', 'Ravi Lama', 2000], ['2026-11-10', 'Sita Rai', 2000]],
            [['2026-11-11', 'sita', 1995], ['2026-11-12', 'ravi', 1995]],
        );

        $this->assertSame(['matched' => 2], $this->what($found));
        $this->assertSame([['l1'], ['l0']], array_column($found, 'lines'));
    }

    public function test_one_entry_paid_in_four_goes(): void
    {
        $found = $this->fonepay([['2026-11-10', 'Ravi Lama', 1000]],
            [['2026-11-10', 'ravi', 95], ['2026-11-10', 'ravi', 195], ['2026-11-11', 'ravi', 295], ['2026-11-11', 'ravi', 395], ['2026-11-11', 'other', 60]]);

        $this->assertSame(['matched' => 1], $this->what($found));
        $this->assertCount(4, $found[0]['lines']);
    }

    public function test_cash_and_fonepay_typed_the_wrong_way_round(): void
    {
        $found = $this->fonepay([['2026-11-10', 'Ravi Lama', 700, 5200]], [['2026-11-11', 'ravi', 5195]]);

        $this->assertSame('swapped', $found[0]['what']);
    }

    public function test_what_never_came_what_came_short_and_what_nobody_entered(): void
    {
        $found = $this->fonepay(
            [['2026-11-10', 'Ravi Lama', 4000], ['2026-11-10', 'Sita Rai', 3000]],
            [['2026-11-11', 'sita', 2695], ['2026-11-20', 'ravi', 795], ['2026-11-20', 'customer', 100]],
        );

        $this->assertEqualsCanonicalizing(['not_arrived', 'differs', 'no_entry'], array_column($found, 'what'));
        $by = array_column($found, null, 'what');
        $this->assertSame('Ravi Lama', $by['not_arrived']['person']);
        $this->assertSame(-300.0, $by['differs']['difference']);
        $this->assertSame(800.0, $by['no_entry']['found']);
    }

    public function test_a_first_name_two_riders_share_is_not_guessed(): void
    {
        $found = $this->fonepay([['2026-11-01', 'Ravi Lama', 100], ['2026-11-01', 'Ravi Rai', 100]], [['2026-11-20', 'ravi', 795]]);

        $this->assertNotContains('no_entry', array_column($found, 'what'));
    }
}

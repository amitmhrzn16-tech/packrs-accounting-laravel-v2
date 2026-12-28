<?php

namespace App\Services\MoneyCheck;

/**
 * One rider: the COD the DMS shows delivered, day by day, against what the
 * rider handed in.
 *
 * The two dates often differ. The DMS puts a parcel on the day its status was
 * last changed, which is often the morning after it was delivered, and some
 * riders hand in two days together or one day in two goes. Compared strictly
 * by date, one such entry shows as two false differences. So the money is
 * matched first and the dates are allowed to be a day or two apart:
 *
 *  1. the same date and amount;
 *  2. the same amount on a day close by;
 *  3. a few entries next to each other that add up to a few days next to each
 *     other;
 *  4. what is left on the same date or close by, nearest amount first: a real
 *     difference;
 *  5. deliveries with no entry, and entries with no delivery.
 *
 * Pure: plain rows in, plain rows out.
 */
final class RiderHandovers
{
    /** Amounts this close are the same money. */
    public const TOLERANCE = 1.0;

    /** Days the DMS date may be after the rider's date. */
    private const DMS_LATER = 2;

    /** Days the DMS date may be before the rider's date. */
    private const DMS_EARLIER = 1;

    /** The most entries, or days, added up together. */
    private const TOGETHER = 3;

    /** Further apart than this share of the larger amount, two sums are not one handover. */
    private const NEAR = 0.6;

    /** @var list<array{date: string, day: int, amount: float}> */
    private array $delivered = [];

    /** @var list<array{id: string, date: string, day: int, amount: float}> */
    private array $entries = [];

    /** @var list<array<string, mixed>> */
    private array $found = [];

    /**
     * @param  array<string, float>  $delivered  date => COD delivered
     * @param  list<array{id: string, date: string, amount: float}>  $entries
     * @return list<array{what: string, dates: list<string>, entry_dates: list<string>, entries: list<string>, expected: float, found: float, difference: float}>
     *         what: matched, differs, no_entry or no_delivery
     */
    public function match(array $delivered, array $entries): array
    {
        $this->found = $this->delivered = $this->entries = [];
        ksort($delivered);
        foreach ($delivered as $date => $amount) {
            if ($amount >= self::TOLERANCE) {
                $this->delivered[] = ['date' => (string) $date, 'day' => self::day((string) $date), 'amount' => round($amount, 2)];
            }
        }
        usort($entries, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        foreach ($entries as $e) {
            if ($e['amount'] >= self::TOLERANCE) {
                $this->entries[] = ['id' => $e['id'], 'date' => $e['date'], 'day' => self::day($e['date']), 'amount' => round($e['amount'], 2)];
            }
        }

        foreach ([[0], [1, -1, 2]] as $shifts) {
            foreach ($shifts as $shift) {
                $this->sameAmount($shift);
            }
        }
        $this->sums();
        $this->nearest();

        foreach ($this->delivered as $d) {
            $this->add('no_entry', [$d], []);
        }
        foreach ($this->entries as $e) {
            $this->add('no_delivery', [], [$e]);
        }

        usort($this->found, fn ($a, $b) => ($a['dates'][0] ?? $a['entry_dates'][0]) <=> ($b['dates'][0] ?? $b['entry_dates'][0]));

        return $this->found;
    }

    private function sameAmount(int $shift): void
    {
        foreach ($this->delivered as $d => $day) {
            foreach ($this->entries as $e => $entry) {
                if ($day['day'] - $entry['day'] === $shift && self::same($day['amount'], $entry['amount'])) {
                    $this->take([$d], [$e], 'matched');
                    break;
                }
            }
        }
    }

    /** Two days in one entry, one day in two entries, and the like. The fewest pieces first. */
    private function sums(): void
    {
        for ($size = 3; $size <= 2 * self::TOGETHER; $size++) {
            for ($days = 1; $days <= self::TOGETHER; $days++) {
                $parts = $size - $days;
                if ($parts < 1 || $parts > self::TOGETHER) {
                    continue;
                }
                do {
                    $again = false;
                    foreach ($this->runs($this->delivered, $days) as $some) {
                        foreach ($this->runs($this->entries, $parts) as $given) {
                            if ($this->close($some, $given) && self::same($this->sum($this->delivered, $some), $this->sum($this->entries, $given))) {
                                $this->take($some, $given, 'matched');
                                $again = true;
                                break 2;
                            }
                        }
                    }
                } while ($again);
            }
        }
    }

    /**
     * What is left close together is one handover for a different amount.
     *
     * The same date is believed first, then sums that all but agree, and only
     * then the nearest amount on a day close by.
     */
    private function nearest(): void
    {
        $this->pair(1, 1, 0.2, true);
        for ($size = 3; $size <= 2 * self::TOGETHER; $size++) {
            for ($days = max(1, $size - self::TOGETHER); $days <= min(self::TOGETHER, $size - 1); $days++) {
                $this->pair($days, $size - $days, 0.03);
            }
        }
        $this->pair(1, 1, self::NEAR, true);
        $this->pair(1, 1, self::NEAR);
    }

    /** Joins runs that differ by at most $within of the larger sum, smallest difference first. */
    private function pair(int $days, int $parts, float $within, bool $sameDate = false): void
    {
        $pairs = [];
        foreach ($this->runs($this->delivered, $days) as $some) {
            foreach ($this->runs($this->entries, $parts) as $given) {
                $due = $this->sum($this->delivered, $some);
                $got = $this->sum($this->entries, $given);
                $apart = abs($this->delivered[$some[0]]['day'] - $this->entries[$given[0]]['day']);
                if ($this->close($some, $given) && abs($due - $got) <= $within * max($due, $got) && (! $sameDate || $apart === 0)) {
                    $pairs[] = [round(abs($due - $got), 2), $apart, $some, $given];
                }
            }
        }
        sort($pairs);
        foreach ($pairs as [, , $some, $given]) {
            if (array_diff_key(array_flip($some), $this->delivered) === [] && array_diff_key(array_flip($given), $this->entries) === []) {
                $this->take($some, $given, 'differs');
            }
        }
    }

    /**
     * Every run of $n rows next to each other in what is left.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<list<int>>
     */
    private function runs(array $rows, int $n): array
    {
        $keys = array_keys($rows);
        $runs = [];
        for ($i = 0; $i + $n <= count($keys); $i++) {
            $runs[] = array_slice($keys, $i, $n);
        }

        return $runs;
    }

    /** @param list<int> $days @param list<int> $entries */
    private function close(array $days, array $entries): bool
    {
        foreach ($days as $d) {
            foreach ($entries as $e) {
                $later = $this->delivered[$d]['day'] - $this->entries[$e]['day'];
                // Several together stretch over the days between them.
                $slack = max(count($days), count($entries)) - 1;
                if ($later > self::DMS_LATER + $slack || $later < -self::DMS_EARLIER - $slack) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param list<int> $keys */
    private function sum(array $rows, array $keys): float
    {
        return array_sum(array_map(fn ($k) => $rows[$k]['amount'], $keys));
    }

    /** @param list<int> $days @param list<int> $entries */
    private function take(array $days, array $entries, string $what): void
    {
        $this->add($what, array_map(fn ($k) => $this->delivered[$k], $days), array_map(fn ($k) => $this->entries[$k], $entries));
        foreach ($days as $k) {
            unset($this->delivered[$k]);
        }
        foreach ($entries as $k) {
            unset($this->entries[$k]);
        }
    }

    private function add(string $what, array $days, array $entries): void
    {
        $expected = round(array_sum(array_column($days, 'amount')), 2);
        $found = round(array_sum(array_column($entries, 'amount')), 2);
        $this->found[] = [
            'what' => $what,
            'dates' => array_column($days, 'date'),
            'entry_dates' => array_values(array_unique(array_column($entries, 'date'))),
            'entries' => array_column($entries, 'id'),
            'expected' => $expected,
            'found' => $found,
            'difference' => round($found - $expected, 2),
        ];
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) <= self::TOLERANCE;
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime($date.' UTC'), 86400);
    }
}

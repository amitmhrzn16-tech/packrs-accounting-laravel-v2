<?php

namespace App\Services\MoneyCheck;

/**
 * Fonepay the riders say they paid, against what the bank statement shows.
 *
 * Every Fonepay payment is a line of its own on the statement, with what the
 * payer typed in front: `ravi:IS-100-..200-FPQR`. The bank keeps Rs 5 of
 * each. Where the payer typed no rider's name, whose number it came from may
 * say it. A rider usually pays on the afternoon after the collection, in one go
 * or in a few. So, in order:
 *
 *  1. one line for the amount less the fee, the rider's name before no name;
 *  2. two to four lines with the rider's name that add up to it;
 *  3. a line for the *cash* figure: the two were typed the wrong way round;
 *  4. a line with the rider's name for nearly the amount: a difference;
 *  5. nothing: not arrived. And lines with one rider's name and no entry.
 *
 * Pure: plain rows in, plain rows out.
 */
final class FonepayArrivals
{
    /** What the bank keeps of each payment. */
    public const FEE = 5.0;

    /** Days after the collection that a payment may land, likeliest first. */
    private const DAYS = [1, 0, 2, 3, 4, -1];

    private const LAST_DAY = 4;

    /** A payment made in more goes than this is left for a person. */
    private const GOES = 4;

    /** Lines looked at together, so a rider who pays often can't make this slow. */
    private const POOL = 12;

    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    /** @var array<string, array<string, mixed>> */
    private array $lines = [];

    /** @var array<string, list<string>> line => the riders whose name it carries, or whose number it came from */
    private array $whose = [];

    /** @var list<array<string, mixed>> */
    private array $found = [];

    /**
     * @param  list<array{id: string, date: string, person: string, name: string, amount: float, cash: float}>  $entries
     * @param  list<array{id: string, date: string, text: string, amount: float, person?: ?string}>  $lines
     * @return list<array{what: string, person: string, date: string, entry: ?string, lines: list<string>, line_dates: list<string>, expected: float, found: float, difference: float}>
     *         what: matched, swapped, differs, not_arrived or no_entry. Amounts are before the bank's fee
     */
    public function match(array $entries, array $lines): array
    {
        $this->entries = $this->lines = $this->whose = $this->found = [];
        usort($entries, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        foreach ($entries as $e) {
            $this->entries[$e['id']] = $e + ['day' => self::day($e['date']), 'start' => self::start($e['name'])];
        }
        usort($lines, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        foreach ($lines as $l) {
            $this->lines[$l['id']] = $l + ['day' => self::day($l['date']), 'payer' => mb_strtolower(explode(':', $l['text'])[0])];
        }

        // Read before anything is taken off, so a name two riders share stays shared.
        $people = array_column($this->entries, 'start', 'person');
        $this->whose = array_map(function ($l) use ($people) {
            $named = array_map('strval', array_keys(array_filter($people, fn ($start) => self::carries($l['payer'], $start))));
            $number = $l['person'] ?? null;

            // One paid for another says so in the remark. A shared name is settled by the number.
            return count($named) === 1 || $number === null || ($named !== [] && ! in_array($number, $named, true)) ? $named : [$number];
        }, $this->lines);

        foreach ([true, false] as $named) {
            foreach (self::DAYS as $days) {
                $this->exact('amount', 'matched', $days, $named);
            }
        }
        $this->inGoes();
        foreach (self::DAYS as $days) {
            $this->exact('cash', 'swapped', $days, true);
        }
        $this->nearly();

        foreach ($this->entries as $id => $e) {
            $this->add('not_arrived', $e['person'], $id, []);
        }
        foreach ($this->lines as $id => $l) {
            if (count($this->whose[$id]) === 1) {
                $this->add('no_entry', $this->whose[$id][0], null, [$id]);
            }
        }
        usort($this->found, fn ($a, $b) => [$a['date'], $a['person']] <=> [$b['date'], $b['person']]);

        return $this->found;
    }

    private function exact(string $field, string $what, int $days, bool $named): void
    {
        foreach ($this->entries as $id => $e) {
            if ($e[$field] <= self::FEE) {
                continue;
            }
            foreach ($this->lines as $line => $l) {
                if ($l['day'] - $e['day'] === $days && self::fits($e[$field], $l['amount'], 1) && (! $named || $this->isNamed($line, $id))) {
                    $this->add($what, $e['person'], $id, [$line]);
                    break;
                }
            }
        }
    }

    private function inGoes(): void
    {
        foreach (range(2, self::GOES) as $goes) {
            foreach ($this->entries as $id => $e) {
                foreach ($this->sets(array_slice($this->theirs($id), 0, self::POOL), $goes) as $set) {
                    if (self::fits($e['amount'], array_sum(array_map(fn ($l) => $this->lines[$l]['amount'], $set)), $goes)) {
                        $this->add('matched', $e['person'], $id, $set);
                        break;
                    }
                }
            }
        }
    }

    /** The rider paid close to it: that payment is this entry, for a different amount. */
    private function nearly(): void
    {
        $pairs = [];
        foreach ($this->entries as $id => $e) {
            foreach ($this->theirs($id) as $line) {
                $off = abs($e['amount'] - $this->lines[$line]['amount'] - self::FEE);
                if ($off <= 0.2 * max($e['amount'], $this->lines[$line]['amount'])) {
                    $pairs[] = [round($off, 2), $id, $line];
                }
            }
        }
        sort($pairs);
        foreach ($pairs as [, $id, $line]) {
            if (isset($this->entries[$id], $this->lines[$line])) {
                $this->add('differs', $this->entries[$id]['person'], $id, [$line]);
            }
        }
    }

    /** @return list<string> lines left with this rider's name, on days the payment could land */
    private function theirs(string $entry): array
    {
        $day = $this->entries[$entry]['day'];

        return array_map('strval', array_keys(array_filter($this->lines, fn ($l, $id) => $l['day'] >= $day - 1
            && $l['day'] <= $day + self::LAST_DAY && $this->isNamed((string) $id, $entry), ARRAY_FILTER_USE_BOTH)));
    }

    /** @param list<string> $pool @return \Generator<int, list<string>> */
    private function sets(array $pool, int $size, int $from = 0): \Generator
    {
        if ($size === 0) {
            yield [];

            return;
        }
        for ($i = $from; $i <= count($pool) - $size; $i++) {
            foreach ($this->sets($pool, $size - 1, $i + 1) as $rest) {
                yield [$pool[$i], ...$rest];
            }
        }
    }

    /** @param list<string> $lines */
    private function add(string $what, string $person, ?string $entry, array $lines): void
    {
        $e = $entry === null ? null : $this->entries[$entry];
        $some = array_map(fn ($id) => $this->lines[$id], $lines);
        $due = $e === null ? 0.0 : (float) $e['amount'];
        // Whether the fee was kept shows only when the entry agrees without it.
        $got = array_sum(array_column($some, 'amount'));
        $paid = $some === [] || abs($due - $got) <= 1 ? $got : $got + self::FEE * count($some);
        $this->found[] = [
            'what' => $what,
            'person' => $person,
            'date' => $e['date'] ?? $some[0]['date'],
            'entry' => $entry,
            'lines' => $lines,
            'line_dates' => array_values(array_unique(array_column($some, 'date'))),
            'expected' => round($due, 2),
            'found' => round($paid, 2),
            'difference' => $what === 'swapped' ? 0.0 : round($paid - $due, 2),
        ];
        unset($this->entries[$entry ?? '']);
        foreach ($lines as $id) {
            unset($this->lines[$id]);
        }
    }

    /** Whether what a payer typed carries this rider's name. */
    public static function names(string $typed, string $rider): bool
    {
        return self::carries(mb_strtolower($typed), self::start($rider));
    }

    private function isNamed(string $line, string $entry): bool
    {
        return in_array((string) $this->entries[$entry]['person'], $this->whose[$line], true);
    }

    /** With the fee kept from every payment, or from none. */
    private static function fits(float $entered, float $arrived, int $goes): bool
    {
        return abs($entered - $arrived - self::FEE * $goes) <= 1 || abs($entered - $arrived) <= 0.5;
    }

    private static function carries(string $payer, string $start): bool
    {
        return $start !== '' && str_contains($payer, $start);
    }

    /** The start of the first name, which is what riders type. */
    private static function start(string $name): string
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}]+/u', mb_strtolower($name)) ?: [], fn ($w) => mb_strlen($w) >= 3));

        return mb_substr($words[0] ?? '', 0, 5);
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime($date.' UTC'), 86400);
    }
}

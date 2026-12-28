<?php

namespace App\Services\MoneyCheck;

/**
 * What the records show about one rider's difference, beside its amounts.
 *
 * The check knows that two sums do not agree and not why. These are the facts
 * that point at a reason: a parcel for exactly what is missing, an entry the
 * office rejected, a second entry for the same money. Each is only something
 * that is there. Whether it is the reason is for a person to say.
 *
 * Pure: plain rows in, plain rows out.
 */
final class RiderClues
{
    /** With more parcels than this for the same amount, a number points at nothing. */
    private const FEW = 3;

    /**
     * @param  array{what: string, dates: list<string>, entry_dates: list<string>, entries: list<string>, expected: float, found: float, difference: float}  $gap
     * @param  list<array{date: string, amount: float, number: string}>  $parcels  delivered on the days of the difference
     * @param  list<array{id: string, date: string, amount: float}>  $entries  everything this rider handed in
     * @param  list<array{date: string, amount: float}>  $rejected
     * @param  list<array{date: string, amount: float, number: string, group: string}>  $noCash  cancelled, or paid online
     * @return array{parcels?: ?int, same_parcels?: list<string>, no_cash?: ?array{group: string, numbers: list<string>}, rejected?: list<array{date: string, amount: float}>, twice?: list<string>}
     */
    public static function for(array $gap, array $parcels, array $entries, array $rejected, array $noCash): array
    {
        $off = abs($gap['difference']);
        $same = fn (float $amount) => abs($amount - $off) <= RiderHandovers::TOLERANCE;
        $days = [...$gap['dates'], ...$gap['entry_dates']];
        $clues = ['parcels' => count($parcels) ?: null];

        if ($gap['difference'] < 0) {
            // All of a day's money missing is the day, and no one parcel.
            $clues['same_parcels'] = $gap['found'] > 0 ? self::few(array_filter($parcels, fn ($p) => $same($p['amount']))) : [];
            $clues['rejected'] = array_slice(array_values(array_map(
                fn ($r) => ['date' => $r['date'], 'amount' => round($r['amount'], 2)],
                array_filter($rejected, fn ($r) => in_array($r['date'], $gap['dates'], true) || (self::near($r['date'], $days) && $same($r['amount']))),
            )), 0, self::FEW);
        } else {
            $numbers = [];
            foreach (array_filter($noCash, fn ($p) => in_array($p['date'], $days, true) && $same($p['amount'])) as $p) {
                $numbers[$p['group']][] = $p;
            }
            // In two groups at once it points at neither.
            if (count($numbers) === 1 && ($few = self::few(reset($numbers))) !== []) {
                $clues['no_cash'] = ['group' => (string) array_key_first($numbers), 'numbers' => $few];
            }
            $clues['twice'] = array_values(array_unique(array_column(array_filter($entries,
                fn ($e) => ! in_array($e['id'], $gap['entries'], true) && $same($e['amount']) && self::near($e['date'], $days)), 'date')));
        }

        return $clues;
    }

    /** @param array<array{number: string}> $parcels @return list<string> */
    private static function few(array $parcels): array
    {
        return count($parcels) <= self::FEW ? array_values(array_column($parcels, 'number')) : [];
    }

    /** @param list<string> $days */
    private static function near(string $date, array $days): bool
    {
        foreach ($days as $day) {
            if (abs(strtotime("{$date} UTC") - strtotime("{$day} UTC")) <= 2 * 86400) {
                return true;
            }
        }

        return false;
    }
}

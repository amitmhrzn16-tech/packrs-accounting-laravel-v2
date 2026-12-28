<?php

namespace App\Services\Banking;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The stretches of days an uploaded statement speaks for.
 *
 * A courier's account moves every working day, so more than three quiet days
 * in a row means that the statement for them has not been uploaded.
 *
 * A statement taken out at noon holds only half of that day. The next one
 * starts from another balance than the last one ended on, which is how the
 * missing half shows. Such a day is left out until the whole of it is there.
 */
final class StatementDays
{
    /**
     * @param  Collection<int, array{date: string, debit: float, credit: float, balance: float}>  $lines
     * @return list<array{from: string, to: string}>
     */
    public static function covered(Collection $lines): array
    {
        $days = $lines->groupBy('date')->sortKeys();
        $stretches = [];
        $before = null;
        foreach ($days as $day => $itsLines) {
            $last = array_key_last($stretches);
            if ($last === null || CarbonImmutable::parse($stretches[$last]['to'])->diffInDays($day) > 4) {
                $stretches[] = ['from' => $day, 'to' => $day];
            } elseif (self::follows($before, $itsLines)) {
                $stretches[$last]['to'] = $day;
            } else {
                // The day before is short of something.
                if ($stretches[$last]['from'] === $stretches[$last]['to']) {
                    unset($stretches[$last]);
                } else {
                    $stretches[$last]['to'] = self::dayBefore($days, $stretches[$last]['to']);
                }
                $stretches[] = ['from' => $day, 'to' => $day];
            }
            $before = $itsLines;
        }

        return array_values($stretches);
    }

    /** One of the day's lines carries on from a balance the day before left. */
    private static function follows(Collection $before, Collection $after): bool
    {
        $paisa = fn (float $n) => (int) round($n * 100);
        // Lines typed in or mailed may come without a balance. Then nothing can be told.
        if ($before->concat($after)->contains(fn ($l) => $paisa((float) $l['balance']) === 0)) {
            return true;
        }
        $left = $before->mapWithKeys(fn ($l) => [$paisa((float) $l['balance']) => true]);

        return $after->contains(fn ($l) => $left->has($paisa((float) $l['balance']) - $paisa((float) $l['credit']) + $paisa((float) $l['debit'])));
    }

    private static function dayBefore(Collection $days, string $day): string
    {
        return $days->keys()->filter(fn ($d) => $d < $day)->last();
    }
}

<?php

namespace App\Services\Vendors\Rebates;

/**
 * What a month of delivered parcels is worth to a vendor.
 *
 * The month's number of parcels picks the step: below the first one there is no
 * rebate, and from there its amounts count for all of the month's parcels, one
 * for inside the valley and two for outside, to NCM's branch or to the door.
 * No parcel gives back more than its own delivery charge.
 */
final class RebateRule
{
    public const PARCEL = 'parcel';

    public const PERCENT = 'percent';

    /** kind of delivery => in words */
    public const KINDS = ['inside' => 'inside valley', 'branch' => 'NCM branch', 'home' => 'NCM home'];

    /** @param  list<array{from: int, inside: float, branch: float, home: float}>  $steps  the lowest first */
    public function __construct(private readonly string $unit, private readonly array $steps) {}

    /**
     * @param  iterable<array{kind: string, charge: float, parcels: int}>  $parcels  the delivered ones, by kind and charge
     * @param  ?array{unit: string, from: ?int, inside: float, branch: float, home: float}  $own  the vendor's own amounts
     * @return array<string, mixed>
     */
    public function of(iterable $parcels, ?array $own = null): array
    {
        $groups = collect($parcels);
        $count = (int) $groups->sum('parcels');
        $minimum = $own['from'] ?? $this->steps[0]['from'] ?? null;
        $unit = $own['unit'] ?? $this->unit;
        $step = $next = null;
        foreach ($own ? [['from' => $minimum ?? 1] + $own] : $this->steps as $s) {
            if ($count >= $s['from']) {
                $step = $s;
            } else {
                $next = ['from' => $s['from'], 'more' => $s['from'] - $count] + self::rates($s);
                break;
            }
        }
        $rates = self::rates($step ?? []);

        $split = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $of = $groups->where('kind', $kind);
            $split[$kind] = ['parcels' => (int) $of->sum('parcels'), 'charges' => round($of->sum(fn ($g) => $g['charge'] * $g['parcels']), 2), 'rate' => $rates[$kind],
                'rebate' => round($of->sum(fn ($g) => self::each($unit, $rates[$kind], $g['charge']) * $g['parcels']), 2)];
        }

        return ['unit' => $unit, 'minimum' => $minimum, 'active' => $step !== null, 'from' => $step['from'] ?? null, 'split' => $split, 'next' => $next,
            'amount' => round(array_sum(array_column($split, 'rebate')), 2),
            'capped' => $unit === self::PARCEL && $groups->contains(fn ($g) => $rates[$g['kind']] > $g['charge'])];
    }

    /** One parcel's rebate. */
    public static function each(string $unit, float $rate, float $charge): float
    {
        return min(round($unit === self::PERCENT ? $charge * $rate / 100 : $rate, 2), max(0, $charge));
    }

    /** @return array{inside: float, branch: float, home: float} */
    public static function rates(array $of): array
    {
        return array_map(fn (string $kind) => round((float) ($of[$kind] ?? 0), 2), array_combine($k = array_keys(self::KINDS), $k));
    }

    /** In words, for the list of changes: "from 500 parcels a month: inside valley Rs 5, NCM branch Rs 10, NCM home Rs 20". */
    public static function words(string $unit, array $steps): string
    {
        return $steps === [] ? 'No amount' : implode('; ', array_map(fn (array $s) => 'from '.number_format($s['from']).($s['from'] == 1 ? ' parcel' : ' parcels').' a month: '.self::amounts($unit, $s), $steps));
    }

    public static function amounts(string $unit, array $of): string
    {
        $rates = self::rates($of);
        if (array_filter($rates) === []) {
            return 'no rebate';
        }
        $n = fn (float $rate) => rtrim(rtrim(number_format($rate, 2), '0'), '.');

        return implode(', ', array_map(fn (string $kind) => self::KINDS[$kind].' '.($unit === self::PERCENT ? $n($rates[$kind]).'%' : 'Rs '.$n($rates[$kind])), array_keys($rates)));
    }
}

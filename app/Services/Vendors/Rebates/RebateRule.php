<?php

namespace App\Services\Vendors\Rebates;

/**
 * What a month of parcels is worth to a vendor.
 *
 * The month's number of parcels picks the step, and the step's amount then
 * counts for all of the month's parcels, not only for those above it. It is
 * never more than the delivery charges themselves.
 */
final class RebateRule
{
    public const PARCEL = 'parcel';

    public const PERCENT = 'percent';

    /** @param  list<array{from: int, rate: float}>  $steps  the lowest first */
    public function __construct(private readonly string $unit, private readonly array $steps) {}

    /**
     * @param  ?array{unit: string, rate: float}  $own  the vendor's own amount
     * @return array{unit: string, rate: float, from: ?int, own: bool, amount: float, capped: bool, next: ?array{from: int, rate: float, more: int}}
     */
    public function of(int $parcels, float $charges, ?array $own = null): array
    {
        $step = $next = null;
        foreach ($own ? [] : $this->steps as $s) {
            if ($parcels >= $s['from']) {
                $step = $s;
            } else {
                $next = $s + ['more' => $s['from'] - $parcels];
                break;
            }
        }
        $unit = $own['unit'] ?? $this->unit;
        $rate = (float) ($own['rate'] ?? $step['rate'] ?? 0);
        $full = round($unit === self::PERCENT ? $charges * $rate / 100 : $parcels * $rate, 2);

        return ['unit' => $unit, 'rate' => $rate, 'from' => $step['from'] ?? null, 'own' => $own !== null,
            'amount' => min($full, max(0, $charges)), 'capped' => $full > $charges, 'next' => $next];
    }

    /** In words, for the list of changes: "1 to 999 parcels: Rs 5 a parcel, from 1,000: Rs 10 a parcel". */
    public static function words(string $unit, array $steps): string
    {
        return $steps === [] ? 'No amount' : implode(', ', array_map(fn (array $s) => 'from '.number_format($s['from']).($s['from'] === 1 ? ' parcel: ' : ' parcels: ').self::amount($unit, (float) $s['rate']), $steps));
    }

    public static function amount(string $unit, float $rate): string
    {
        $n = rtrim(rtrim(number_format($rate, 2), '0'), '.');

        return $rate == 0 ? 'no rebate' : ($unit === self::PERCENT ? "{$n}% of the delivery charges" : "Rs {$n} a parcel");
    }
}

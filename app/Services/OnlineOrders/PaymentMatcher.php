<?php

namespace App\Services\OnlineOrders;

/**
 * Whose payment is it.
 *
 *  1. The amount, and the ends of the phone number Fonepay shows: sure.
 *  2. What is left is lined up in order, the payments by time and the orders
 *     as the sheet lists them, on the same amount within two days. A customer's
 *     name in the remark makes it sure, and otherwise it is likely.
 *
 * Pure: plain rows in, plain rows out.
 */
final class PaymentMatcher
{
    /** Words customers type that are nobody's name. */
    private const COMMON = ['sweater', 'paid', 'payment', 'gym', 'wear', 'cloth', 'clothes', 'clothing', 'remarks', 'others', 'delivery',
        'charge', 'girliyapa', 'tiktok', 'whatsapp', 'activewear', 'indrive'];

    /**
     * @param  list<array{id: string, paid_at: string, amount: float, payer: string, remark: string}>  $payments  by time
     * @param  list<array{id: string, ordered_on: string, online: float, customer: string, phone_ends: list<string>}>  $orders  as the sheet lists them
     * @return array<string, array{order: string, sure: bool}> by payment
     */
    public static function match(array $payments, array $orders): array
    {
        $day = fn (string $date) => intdiv((int) strtotime(substr($date, 0, 10).' UTC'), 86400);
        $payments = array_map(fn ($p) => $p + ['day' => $day($p['paid_at']), 'words' => self::words($p['remark'])], $payments);
        $orders = array_map(fn ($o) => $o + ['day' => $day($o['ordered_on']), 'name' => mb_strtolower($o['customer'])], $orders);
        $found = $taken = [];

        $byAmount = [];
        foreach ($orders as $o) {
            $byAmount[(string) $o['online']][] = $o;
        }
        foreach ($payments as $p) {
            $best = null;
            foreach ($byAmount[(string) $p['amount']] ?? [] as $o) {
                $gap = $o['day'] - $p['day'];
                if (! isset($taken[$o['id']]) && $gap >= -1 && $gap <= 4 && self::phoneFits($p['payer'], $o['phone_ends'])
                    && ($best === null || abs($gap) < $best[0])) {
                    $best = [abs($gap), $o['id']];
                }
            }
            if ($best) {
                $found[$p['id']] = ['order' => $best[1], 'sure' => true];
                $taken[$best[1]] = true;
            }
        }

        $x = array_values(array_filter($payments, fn ($p) => ! isset($found[$p['id']])));
        $y = array_values(array_filter($orders, fn ($o) => ! isset($taken[$o['id']])));

        return $found + self::lineUp($x, $y);
    }

    /** The best line-up of two lists that never crosses. @return array<string, array{order: string, sure: bool}> */
    private static function lineUp(array $x, array $y): array
    {
        $score = array_fill(0, count($y) + 1, 0);
        $way = [];
        foreach ($x as $a => $p) {
            $row = [0];
            $w = '';
            foreach ($y as $b => $o) {
                [$best, $how] = $row[$b] > $score[$b + 1] ? [$row[$b], 'y'] : [$score[$b + 1], 'x'];
                if ($o['online'] === $p['amount'] && $o['day'] - $p['day'] >= -1 && $o['day'] - $p['day'] <= 2) {
                    $both = $score[$b] + (self::nameFits($p['words'], $o['name']) ? 7 : 3);
                    if ($both > $best) {
                        [$best, $how] = [$both, 'b'];
                    }
                }
                $row[] = $best;
                $w .= $how;
            }
            $score = $row;
            $way[$a] = $w;
        }

        $found = [];
        for ($a = count($x) - 1, $b = count($y) - 1; $a >= 0 && $b >= 0;) {
            switch ($way[$a][$b]) {
                case 'b':
                    $found[$x[$a]['id']] = ['order' => $y[$b]['id'], 'sure' => self::nameFits($x[$a]['words'], $y[$b]['name'])];
                    $a--;
                    $b--;
                    break;
                case 'x': $a--;
                    break;
                default: $b--;
            }
        }

        return $found;
    }

    /** @param list<string> $ends */
    private static function phoneFits(string $payer, array $ends): bool
    {
        return str_contains($payer, '*') && in_array(substr($payer, 0, 3).substr($payer, -3), $ends, true);
    }

    /** @return list<string> */
    private static function words(string $remark): array
    {
        preg_match_all('/[a-z]{4,}/', mb_strtolower($remark), $m);

        return array_values(array_diff($m[0], self::COMMON));
    }

    /** @param list<string> $words */
    private static function nameFits(array $words, string $name): bool
    {
        foreach ($words as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }
}

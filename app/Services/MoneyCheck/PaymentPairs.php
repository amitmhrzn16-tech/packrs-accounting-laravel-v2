<?php

namespace App\Services\MoneyCheck;

/**
 * Finds the line on the bank statement that a payment became.
 *
 * Coming in, the bank prints Fonepay's own payment number in the line, or its
 * last four digits: `ravi:IS-100-..0001-24-FPQR` is RRN 100000000001. Going
 * out, CorporatePAY's mail has only an amount, and the bank adds its fee.
 *
 * Pure: plain rows in, payment id => line id out. A line is used once.
 */
final class PaymentPairs
{
    /** The most a transfer costs, with room for the odd rounding. */
    private const TRANSFER_FEE = 12.01;

    /** A transfer waits for a second person, so it may leave days after it was started: four at most in a real week. */
    public const APPROVED_WITHIN = 5;

    /**
     * @param  list<array{id: string, date: string, reference: string, payer: string, amount: float}>  $payments
     * @param  list<array{id: string, date: string, text: string, amount: float}>  $lines
     * @return array<string, string>
     */
    public static function fonepay(array $payments, array $lines): array
    {
        $lines = array_map(fn ($l) => $l + self::printed($l['text']), $lines);
        $number = fn ($p, $l) => $l['number'] !== '' && ($l['whole'] ? $l['number'] === $p['reference']
            : strlen($l['number']) >= 4 && str_ends_with($p['reference'], $l['number']));
        $amount = fn ($p, $l) => self::fits($p['amount'], $l['amount']);

        return self::pair($payments, $lines, [
            fn ($p, $l) => $number($p, $l) && $amount($p, $l),
            fn ($p, $l) => $number($p, $l) && ($l['whole'] || self::name($p['payer']) === $l['payer']),
            // A long name leaves no room for the number.
            fn ($p, $l) => strlen($l['number']) < 4 && $amount($p, $l) && $l['payer'] !== ''
                && str_starts_with(self::name($p['payer']), mb_substr($l['payer'], 0, 12)),
        ], -1, 1);
    }

    /**
     * @param  list<array{id: string, date: string, amount: float}>  $started
     * @param  list<array{id: string, date: string, amount: float}>  $debits
     * @return array<string, string>
     */
    public static function goingOut(array $started, array $debits): array
    {
        $fee = fn ($p, $l) => round($l['amount'] - $p['amount'], 2);

        return self::pair($started, $debits, [
            fn ($p, $l) => $fee($p, $l) >= 0 && $fee($p, $l) <= self::TRANSFER_FEE,
        ], 0, self::APPROVED_WITHIN);
    }

    public static function fits(float $paid, float $arrived): bool
    {
        return abs($paid - $arrived - FonepayArrivals::FEE) <= 0.5 || abs($paid - $arrived) <= 0.01;
    }

    /** @param list<callable> $rules @return array<string, string> */
    private static function pair(array $payments, array $lines, array $rules, int $earliest, int $latest): array
    {
        $days = range($earliest, $latest);
        usort($days, fn ($a, $b) => [abs($a), $b] <=> [abs($b), $a]);
        $byDay = [];
        foreach ($lines as $l) {
            $byDay[self::day($l['date'])][$l['id']] = $l;
        }
        usort($payments, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        $pairs = [];
        foreach ($rules as $rule) {
            foreach ($days as $later) {
                foreach ($payments as $p) {
                    if (isset($pairs[$p['id']])) {
                        continue;
                    }
                    $on = self::day($p['date']) + $later;
                    foreach ($byDay[$on] ?? [] as $id => $l) {
                        if ($rule($p, $l)) {
                            $pairs[$p['id']] = (string) $id;
                            unset($byDay[$on][$id]);
                            break;
                        }
                    }
                }
            }
        }

        return $pairs;
    }

    /** @return array{number: string, whole: bool, payer: string} the PDF breaks these lines anywhere, so spaces mean nothing */
    private static function printed(string $text): array
    {
        $found = preg_match('/^(.*?):?IS-\d+-(\.\.)?([A-Za-z0-9]*)/', preg_replace('/\s+/', '', $text), $m);

        return ['number' => $found ? $m[3] : '', 'whole' => $found && $m[2] === '', 'payer' => $found ? self::name($m[1]) : ''];
    }

    private static function name(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
    }

    private static function day(string $date): int
    {
        return intdiv((int) strtotime($date.' UTC'), 86400);
    }
}

<?php

namespace App\Services\OnlineOrders;

use Carbon\CarbonImmutable;

/**
 * An order sheet's rows as orders.
 *
 * Columns: date, customer, address, phone, paid online, COD, goods, size,
 * delivery status, invoice number. A row with no date belongs to the day above
 * it, and a date that runs ahead counts as today. The sheet is never written.
 *
 * Pure: plain rows in, plain rows out.
 */
final class SheetRows
{
    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /**
     * @param  list<list<mixed>>  $values  the first row is the heading
     * @return list<array{order_key: string, sheet_row: int, ordered_on: ?string, customer: string, phone_ends: list<string>, goods: string, online: float, cod: float, status: string, cod_state: ?string, invoice_no: ?string, refund_noted: bool, refund_hint: ?float}>
     */
    public static function read(array $values, CarbonImmutable $now, string $tab): array
    {
        $orders = $seen = [];
        $day = null;
        foreach (array_slice($values, 1, null, true) as $i => $row) {
            $v = array_map(fn ($c) => trim((string) ($row[$c] ?? '')), range(0, 9));
            if (implode('', array_slice($v, 1, 7)) === '') {
                continue;
            }
            $day = self::day($v[0], $now) ?? $day;

            preg_match_all('/\d{10}/', $v[3], $m);
            $phones = $m[0];
            $who = $phones[0] ?? preg_replace('/[^\p{L}]+/u', '', mb_strtolower($v[1]));
            $base = "{$tab}|".($day?->toDateString() ?? '')."|{$who}";
            $seen[$base] = ($seen[$base] ?? 0) + 1;

            $cod = self::amount($v[5]);
            $status = trim(explode('//', $v[8])[0]);
            $online = self::amount($v[4]);
            $refund = self::refund(implode(' | ', [$v[1], $v[4], $v[6], $v[7], $v[8]]), $online);
            $orders[] = [
                'order_key' => hash('sha256', "{$base}|{$seen[$base]}"),
                'sheet_row' => $i + 1,
                'ordered_on' => $day?->min($now->startOfDay())->toDateString(),
                'customer' => mb_substr($v[1], 0, 255),
                'phone_ends' => array_map(fn ($p) => substr($p, 0, 3).substr($p, -3), $phones),
                'goods' => mb_substr(trim("{$v[6]} {$v[7]}"), 0, 500),
                'online' => $online,
                'cod' => $cod,
                'status' => mb_substr($status, 0, 100),
                'cod_state' => $cod > 0 ? self::codState($status) : null,
                'invoice_no' => preg_match('/\d{3,}/', $v[9], $n) ? $n[0] : null,
                'refund_noted' => $refund !== null,
                'refund_hint' => $refund ?: null,
            ];
        }

        return $orders;
    }

    /** Where the courier stands with an order's COD, from the status in the sheet. */
    public static function codState(string $status): string
    {
        $s = mb_strtolower($status);

        return match (true) {
            (bool) preg_match('/return|rtv|cancel/', $s) => 'returned',
            (bool) preg_match('/indrive|pickup by|pathao/', $s) => 'not_courier',
            (bool) preg_match('/^(delivered|verified|invoiced)/', $s) => 'owed',
            default => 'on_the_way',
        };
    }

    /**
     * Whether the row speaks of a refund, and the figure written right beside
     * the word: "paid 500 extra", "200 need to refund". Null is no refund, and
     * 0 is one with no figure, or a figure above what was paid.
     */
    private static function refund(string $text, float $online): ?float
    {
        if (! preg_match('/refund|paid\s*\d[\d,]*\s*extra\b/i', $text)) {
            return null;
        }
        $figure = preg_match('/paid\s*(\d[\d,]*)\s*extra\b/i', $text, $m) || preg_match('/(?<![\d.\/-])(\d[\d,]{2,})\s*(?:needs?\s+to\s+)?(?:be\s+)?refund/i', $text, $m)
            ? self::amount($m[1]) : 0.0;

        return $figure <= $online ? $figure : 0.0;
    }

    private static function amount(string $text): float
    {
        return preg_match('/^\d[\d,]*(\.\d+)?/', $text, $m) ? (float) str_replace(',', '', $m[0]) : 0.0;
    }

    private static function day(string $text, CarbonImmutable $now): ?CarbonImmutable
    {
        if (! preg_match('/^(\d{1,2})\s*(?:st|nd|rd|th)?\s*([a-z]{3})/i', $text, $m)) {
            return null;
        }
        $month = array_search(strtolower($m[2]), self::MONTHS, true);
        if ($month === false || ! checkdate($month + 1, (int) $m[1], $now->year)) {
            return null;
        }
        $day = $now->startOfDay()->setDate($now->year, $month + 1, (int) $m[1]);

        // December's tab, read in January.
        return $day->gt($now->addDays(60)) ? $day->subYear() : $day;
    }
}

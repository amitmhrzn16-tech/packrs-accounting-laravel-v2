<?php

namespace Tests\Support;

/** A small PDF drawn the way CorporatePay draws a statement, with made-up lines. */
class StatementPdf
{
    /** @param  list<array{0: string, 1: string, 2: float, 3: float, 4: float}>  $rows  date, description, debit, credit, balance */
    public static function make(array $rows, string $account = '00112233441234', int $perPage = 3, ?string $holder = null): string
    {
        $pages = [self::text(100, 'Account Activity').self::text(455, $account)];
        if ($holder !== null) {
            $pages[0] .= self::text(350, 'Account Name', 716).self::text(350, 'Account Type', 698).self::text(350, 'Branch Name', 680)
                .self::text(455, 'NPR CURRENT ACCOUNT', 698).self::text(455, 'SAMAKHUSI', 680);
            // A long name is set on two lines around its label.
            foreach (explode("\n", wordwrap($holder, 22)) as $i => $part) {
                $pages[0] .= self::text(455, $part, 721 - 9 * $i);
            }
        }
        foreach (array_chunk($rows, $perPage) as $some) {
            $page = '';
            foreach ([[34.17, 'Date'], [243.99, 'Description'], [357.23, 'Debit Amount'], [435.28, 'Credit Amount'], [523.33, 'Balance']] as [$x, $heading]) {
                $page .= self::text($x, $heading);
            }
            foreach ($some as [$date, $description, $debit, $credit, $balance]) {
                $page .= self::text(24.54, $date).self::text(29.43, '00:00:00').self::text(79.54, $date).self::text(84.43, '00:00:00');
                foreach (explode("\n", wordwrap($description, 34, "\n", true)) as $part) {
                    $page .= self::text(200, $part);
                }
                foreach ([[428, $debit], [508, $credit], [573, $balance]] as [$edge, $amount]) {
                    if ($amount != 0.0 || $edge === 573) {
                        $figure = number_format($amount, 2, '.', '');
                        $page .= self::text($edge - 8 * (0.556 * (strlen($figure) - 1) + 0.278), $figure);
                    }
                }
            }
            $pages[] = $page.self::text(24, 'Print On 2026-12-02 14:43');
        }

        $pdf = "%PDF-1.5\n";
        foreach ($pages as $i => $page) {
            $packed = gzcompress("q\nBT\n36 806 Td\nET\n".$page);
            $pdf .= ($i + 1)." 0 obj\n<</Filter/FlateDecode/Length ".strlen($packed).">>stream\n{$packed}\nendstream\nendobj\n";
        }

        return $pdf."trailer\n<<>>\n%%EOF";
    }

    private static function text(float $x, string $text, float $y = 700): string
    {
        return sprintf("BT\n1 0 0 1 %.2f %.2f Tm\n/F1 8 Tf\n(%s)Tj\nET\n", $x, $y, addcslashes($text, '()\\'));
    }
}

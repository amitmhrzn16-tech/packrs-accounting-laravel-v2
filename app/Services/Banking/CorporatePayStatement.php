<?php

namespace App\Services\Banking;

use RuntimeException;

/**
 * Reads the statement PDF a bank's CorporatePay (NCHL) portal gives out.
 *
 * Those files are drawn one text at a time, each with its own position on the
 * page, in the order a person reads them. So the text can be picked up without
 * a PDF library: unpack each page, take every piece of text with its position,
 * and let the position say which column it is in.
 *
 * Reading money off a picture of a table can go wrong quietly, so nothing is
 * returned until the figures prove themselves: the balance before the first
 * line, plus everything in, less everything out, has to land on a balance the
 * statement prints on its last day. A file that does not add up is refused
 * whole rather than half imported.
 */
class CorporatePayStatement
{
    /** Right edge of each money column, in points. The figures are right-aligned. */
    private const COLUMNS = ['debit' => 428.0, 'credit' => 508.0, 'balance' => 573.0];

    private const NOT_READABLE = 'This PDF is not a CorporatePay bank statement that can be read here.'
        .' Download the statement from CorporatePay as PDF, or upload it as Excel or CSV.';

    /**
     * @return array{account: ?string, about: array{holder: ?string, type: ?string, branch: ?string}, rows: list<array{date: string, description: string, debit: float, credit: float, balance: float}>}
     */
    public function read(string $path): array
    {
        $pdf = @file_get_contents($path);
        if ($pdf === false || ! str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF')) {
            throw new RuntimeException(self::NOT_READABLE);
        }
        if (preg_match('~/Encrypt\s+\d+\s+\d+\s+R~', $pdf)) {
            throw new RuntimeException('This PDF is locked with a password. Save a copy without the password and upload that.');
        }

        $rows = [];
        $account = null;
        $about = ['holder' => null, 'type' => null, 'branch' => null];
        foreach ($this->pages($pdf) as $i => $page) {
            $pieces = $this->pieces($page);
            if ($i === 0) {
                $account = $this->account($pieces);
                $about = $this->about($pieces);
            }
            $this->collect($pieces, $rows);
        }

        if ($rows === []) {
            throw new RuntimeException(self::NOT_READABLE);
        }

        $rows = array_map(fn (array $row) => ['description' => trim(preg_replace('/\s+/', ' ', $row['description']))] + $row, $rows);
        $this->mustAddUp($rows);

        return ['account' => $account, 'about' => $about, 'rows' => $rows];
    }

    /** The drawing instructions of each page, in order. @return list<string> */
    private function pages(string $pdf): array
    {
        preg_match_all('~<<[^>]*?/FlateDecode[^>]*?>>\s*stream\r?\n~', $pdf, $found, PREG_OFFSET_CAPTURE);

        $pages = [];
        foreach ($found[0] as [$header, $at]) {
            $start = $at + strlen($header);
            $end = strpos($pdf, 'endstream', $start);
            if ($end === false) {
                break;
            }
            // A page is some tens of kilobytes. The cap is for a file built to
            // unpack into something enormous.
            $page = @gzuncompress(substr($pdf, $start, $end - $start), 4_000_000);
            if ($page !== false && str_contains($page, ')Tj')) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /** Every piece of text on a page and where it sits. @return list<array{x: float, y: float, text: string}> */
    private function pieces(string $page): array
    {
        preg_match_all('~1 0 0 1 (-?[\d.]+) (-?[\d.]+) Tm|\(((?:\\\\.|[^\\\\)])*)\)\s*Tj~s', $page, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $pieces = [];
        $x = $y = 0.0;
        foreach ($found as $match) {
            if ($match[1] !== null) {
                [$x, $y] = [(float) $match[1], (float) $match[2]];

                continue;
            }
            $text = preg_replace_callback('~\\\\([0-7]{1,3}|.)~s', fn (array $m) => match (true) {
                ctype_digit($m[1]) => chr(octdec($m[1]) & 0xFF),
                default => ['n' => ' ', 'r' => ' ', 't' => ' ', 'b' => '', 'f' => ''][$m[1]] ?? $m[1],
            }, (string) $match[3]);
            $text = trim(mb_convert_encoding($text, 'UTF-8', 'Windows-1252'));
            if ($text !== '') {
                $pieces[] = ['x' => $x, 'y' => $y, 'text' => $text];
            }
        }

        return $pieces;
    }

    /** @param  list<array{x: float, text: string}>  $pieces */
    private function account(array $pieces): ?string
    {
        foreach ($pieces as $piece) {
            // The labels and the values are drawn separately, so it is found by
            // what it looks like: the only long run of digits on the cover.
            if (preg_match('/^\d{10,20}$/', $piece['text'])) {
                return $piece['text'];
            }
        }

        return null;
    }

    /**
     * Whose account it is, as the cover says. A long name takes two lines, set
     * around its label, so each value goes with the label nearest in height.
     *
     * @param  list<array{x: float, y: float, text: string}>  $pieces
     * @return array{holder: ?string, type: ?string, branch: ?string}
     */
    private function about(array $pieces): array
    {
        $labels = array_filter($pieces, fn (array $p) => $p['x'] > 340 && $p['x'] < 450);
        $said = [];
        foreach ($pieces as $piece) {
            if ($piece['x'] < 454 || $piece['x'] > 460 || $labels === []) {
                continue;
            }
            usort($labels, fn (array $a, array $b) => abs($a['y'] - $piece['y']) <=> abs($b['y'] - $piece['y']));
            if (abs($labels[0]['y'] - $piece['y']) < 9) {
                $said[$labels[0]['text']][] = $piece;
            }
        }
        $value = function (string $label) use ($said): ?string {
            $parts = $said[$label] ?? [];
            usort($parts, fn (array $a, array $b) => $b['y'] <=> $a['y']);

            return $parts === [] ? null : mb_substr(implode(' ', array_column($parts, 'text')), 0, 255);
        };

        return ['holder' => $value('Account Name'), 'type' => $value('Account Type'), 'branch' => $value('Branch Name')];
    }

    /**
     * @param  list<array{x: float, text: string}>  $pieces
     * @param  list<array<string, mixed>>  $rows
     */
    private function collect(array $pieces, array &$rows): void
    {
        $inTable = false;
        foreach ($pieces as ['x' => $x, 'text' => $text]) {
            if (! $inTable) {
                // The last heading of the table. The cover page has no table.
                $inTable = $text === 'Balance' && $x > 500;

                continue;
            }
            // The foot of the page, and of the last one.
            if (str_starts_with($text, 'Print On') || str_starts_with($text, '(Disclaimer')) {
                return;
            }

            if ($x < 60 && preg_match('/^\d{4}-\d\d-\d\d$/', $text)) {
                $rows[] = ['date' => $text, 'description' => '', 'debit' => 0.0, 'credit' => 0.0, 'balance' => null];

                continue;
            }
            if ($rows === []) {
                continue;
            }

            $row = &$rows[array_key_last($rows)];
            if ($x > 330 && preg_match('/^-?[\d,]+\.\d\d$/', $text)) {
                $row[$this->column($x, $text)] = (float) str_replace(',', '', $text);
            } elseif ($x > 130 && $x < 350) {
                // A line that did not fit the page carries on at the top of the
                // next one, which is why this follows the last row, not the page.
                $row['description'] .= ' '.$text;
            }
            unset($row);
        }
    }

    /** Which money column a figure is in, by its right-hand edge. */
    private function column(float $x, string $text): string
    {
        $narrow = preg_match_all('/[.,]/', $text);
        $minus = str_starts_with($text, '-') ? 1 : 0;
        $right = $x + 8 * (0.556 * (strlen($text) - $narrow - $minus) + 0.278 * $narrow + 0.333 * $minus);

        $nearest = 'balance';
        $distance = INF;
        foreach (self::COLUMNS as $name => $edge) {
            if (abs($edge - $right) < $distance) {
                [$nearest, $distance] = [$name, abs($edge - $right)];
            }
        }

        return $nearest;
    }

    /**
     * The bank prints a day's lines a little out of order now and then, so a
     * single step may not follow from the one above. The whole always does.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function mustAddUp(array $rows): void
    {
        $last = $rows[array_key_last($rows)]['date'];
        $opening = [];
        $closing = [];
        $moved = 0;
        foreach ($rows as $row) {
            if ($row['balance'] === null) {
                throw new RuntimeException("A line on {$row['date']} has no balance, so the statement could not be read safely. Nothing was imported.");
            }
            $moved += $this->paisa($row['credit']) - $this->paisa($row['debit']);
            if ($row['date'] === $rows[0]['date']) {
                $opening[] = $this->paisa($row['balance']) - $this->paisa($row['credit']) + $this->paisa($row['debit']);
            }
            if ($row['date'] === $last) {
                $closing[$this->paisa($row['balance'])] = true;
            }
        }

        foreach ($opening as $start) {
            if (isset($closing[$start + $moved])) {
                return;
            }
        }

        throw new RuntimeException('The amounts in this PDF do not add up to its own balance, so some of it was not read properly.'
            .' Nothing was imported. Upload the statement as Excel or CSV instead.');
    }

    private function paisa(float $amount): int
    {
        return (int) round($amount * 100);
    }
}

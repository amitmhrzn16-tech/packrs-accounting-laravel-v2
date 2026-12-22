<?php

namespace App\Services\Dms\StatusReport;

/**
 * Just enough PDF to print tables: landscape A4, Helvetica, wrapped cells,
 * repeated table headings and a page footer.
 *
 * Written out by hand because the app has no PDF library, and headings, text
 * and shaded rows did not justify adding one to the live server. Helvetica is
 * built into every PDF reader, which also means Latin characters only: other
 * scripts are transliterated where the server can and shown as "?" where it
 * cannot. The Slack message always has the original text.
 */
final class PdfTables
{
    private const WIDTH = 841.89;

    private const HEIGHT = 595.28;

    private const MARGIN = 28.0;

    private const FOOTER = 34.0;

    private const PAD = 3.0;

    /** Helvetica's advance widths for characters 32 to 126, per 1000 units. */
    private const WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** @var string[] page content streams */
    private array $pages = [];

    /** Distance from the top of the page to the next line. */
    private float $y = 0;

    public function __construct(private readonly string $footer)
    {
        $this->newPage();
    }

    private function newPage(): void
    {
        $this->pages[] = '';
        $this->y = self::MARGIN;
    }

    /** @param array{0: float, 1: float, 2: float} $color */
    public function line(string $text, float $size, bool $bold = false, array $color = [0.12, 0.14, 0.17], float $after = 4, float $keepWith = 0): void
    {
        $this->room($size * 1.25 + $after + $keepWith);
        $this->text($text, self::MARGIN, $this->y + $size, $size, $bold, $color);
        $this->y += $size * 1.25 + $after;
    }

    public function space(float $height): void
    {
        $this->y += $height;
    }

    /**
     * A table, breaking across pages between rows and repeating its headings.
     *
     * @param  list<array{0: string, 1: float}>  $columns  heading and width in points
     * @param  list<list<string>>  $rows
     * @param  array<int, bool>  $shaded  row numbers to print on orange
     */
    public function table(array $columns, array $rows, array $shaded = [], float $size = 7.5): void
    {
        $this->headings($columns, $size);

        foreach ($rows as $n => $row) {
            $cells = [];
            foreach ($columns as $c => [, $width]) {
                $cells[] = $this->wrap($row[$c] ?? '', $width - 2 * self::PAD, $size);
            }
            $height = max(array_map('count', $cells)) * $size * 1.2 + 2 * self::PAD;

            if ($this->y + $height > self::HEIGHT - self::FOOTER) {
                $this->newPage();
                $this->headings($columns, $size);
            }

            $total = array_sum(array_column($columns, 1));
            if ($shaded[$n] ?? false) {
                $this->fill(self::MARGIN, $this->y, $total, $height, [1.0, 0.93, 0.83]);
            }
            $this->row($columns, $cells, $size, false);
            $this->y += $height;
            $this->fill(self::MARGIN, $this->y - 0.4, $total, 0.4, [0.80, 0.83, 0.87]);
        }
    }

    public function output(): string
    {
        $count = count($this->pages);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Count '.$count.' /Kids ['
                .implode(' ', array_map(fn ($i) => (5 + 2 * $i).' 0 R', range(0, $count - 1))).'] >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];

        foreach ($this->pages as $i => $content) {
            $page = 'Page '.($i + 1).' of '.$count;
            $grey = [0.42, 0.45, 0.50];
            $content .= $this->textOp($this->footer, self::MARGIN, self::HEIGHT - 18, 7, false, $grey)
                .$this->textOp($page, self::WIDTH - self::MARGIN - $this->width($this->encode($page), 7), self::HEIGHT - 18, 7, false, $grey);
            $stream = (string) gzcompress($content);

            $objects[5 + 2 * $i] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::WIDTH, self::HEIGHT, 6 + 2 * $i,
            );
            $objects[6 + 2 * $i] = '<< /Length '.strlen($stream)." /Filter /FlateDecode >>\nstream\n".$stream."\nendstream";
        }

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "{$n} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** @param list<array{0: string, 1: float}> $columns */
    private function headings(array $columns, float $size): void
    {
        $cells = array_map(fn ($c) => $this->wrap($c[0], $c[1] - 2 * self::PAD, $size, true), $columns);
        $height = max(array_map('count', $cells)) * $size * 1.2 + 2 * self::PAD;
        // Never a heading alone at the foot of a page.
        $this->room($height + 3 * $size * 1.2);
        $this->fill(self::MARGIN, $this->y, array_sum(array_column($columns, 1)), $height, [0.89, 0.91, 0.93]);
        $this->row($columns, $cells, $size, true);
        $this->y += $height;
    }

    /** Prints one row's cells at the current height. */
    private function row(array $columns, array $cells, float $size, bool $bold): void
    {
        $x = self::MARGIN;
        foreach ($columns as $c => [, $width]) {
            foreach ($cells[$c] as $n => $line) {
                $this->pages[count($this->pages) - 1] .= $this->rawTextOp(
                    $line, $x + self::PAD, $this->y + self::PAD + $size * (0.9 + 1.2 * $n), $size, $bold, [0.12, 0.14, 0.17],
                );
            }
            $x += $width;
        }
    }

    private function room(float $height): void
    {
        if ($this->y + $height > self::HEIGHT - self::FOOTER) {
            $this->newPage();
        }
    }

    private function text(string $text, float $x, float $y, float $size, bool $bold, array $color): void
    {
        $this->pages[count($this->pages) - 1] .= $this->textOp($text, $x, $y, $size, $bold, $color);
    }

    private function textOp(string $text, float $x, float $y, float $size, bool $bold, array $color): string
    {
        return $this->rawTextOp($this->encode($text), $x, $y, $size, $bold, $color);
    }

    /** $text already in the PDF's own encoding. */
    private function rawTextOp(string $text, float $x, float $y, float $size, bool $bold, array $color): string
    {
        return sprintf(
            "BT %.3F %.3F %.3F rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $color[0], $color[1], $color[2], $bold ? 'F2' : 'F1', $size, $x, self::HEIGHT - $y,
            strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ']),
        );
    }

    private function fill(float $x, float $y, float $width, float $height, array $color): void
    {
        $this->pages[count($this->pages) - 1] .= sprintf(
            "%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n",
            $color[0], $color[1], $color[2], $x, self::HEIGHT - $y - $height, $width, $height,
        );
    }

    /** @return non-empty-list<string> lines in the PDF's own encoding */
    private function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $this->encode($text)) as $word) {
            $try = $line === '' ? $word : $line.' '.$word;
            if ($this->width($try, $size, $bold) <= $width) {
                $line = $try;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            // A word wider than the cell is broken rather than printed over the next one.
            while ($this->width($word, $size, $bold) > $width && strlen($word) > 1) {
                $n = strlen($word) - 1;
                while ($n > 1 && $this->width(substr($word, 0, $n), $size, $bold) > $width) {
                    $n--;
                }
                $lines[] = substr($word, 0, $n);
                $word = substr($word, $n);
            }
            $line = $word;
        }
        $lines[] = $line;

        return $lines;
    }

    private function width(string $encoded, float $size, bool $bold = false): float
    {
        $units = 0;
        for ($i = 0, $n = strlen($encoded); $i < $n; $i++) {
            $units += self::WIDTHS[ord($encoded[$i]) - 32] ?? 556;
        }

        return $units * $size / 1000 * ($bold ? 1.08 : 1.0);
    }

    /** UTF-8 to WinAnsi (Windows-1252). */
    private function encode(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($text, 'UTF-8'));

        if (preg_match('/[^\x{0000}-\x{00FF}–—‘’“”•…]/u', $text) && function_exists('transliterator_transliterate')) {
            $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: $text;
        }

        $before = mb_substitute_character();
        mb_substitute_character(ord('?'));
        $encoded = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        mb_substitute_character($before);

        return (string) $encoded;
    }
}

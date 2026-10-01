<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * No query filters a date with whereDate().
 *
 * whereDate() compiles to `date(`col`) >= ?`, and a column wrapped in a
 * function cannot be matched against an index — so a list filtered that way
 * scans its table however many rows the company has, with (company_id, date)
 * sitting there unusable. Two rounds of adding indexes made no difference for
 * exactly this reason before anybody looked at the generated SQL.
 *
 * 130 call sites were rewritten in terms of the whereDateFrom / whereDateUpTo /
 * whereDateOn macros. This is what stops the 131st: the habit is a natural one,
 * whereDate() reads perfectly well, and nothing about using it looks wrong in
 * review. A failing test naming the file is the only thing that says so.
 *
 * It is a text scan, which keeps it free of a database and therefore of being
 * skipped — the same reasoning as the reserved-word scan next door.
 */
class DateFiltersStaySargableTest extends TestCase
{
    /**
     * The two files allowed to name it: they explain why it is not used.
     */
    private const ALLOWED = [
        'DayBoundary.php',
        'SargableDateFilters.php',
    ];

    /** @return list<string> every PHP file under app/ */
    private function phpFiles(): array
    {
        $root = dirname(__DIR__, 2).'/app';
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Whether the offset sits on a line that is a comment.
     *
     * Prose explaining why whereDate() is avoided is not a use of it, and this
     * file would otherwise forbid the explanations.
     */
    private function isCommentLine(string $source, int $offset): bool
    {
        $lineStart = strrpos(substr($source, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $before = ltrim(substr($source, $lineStart, $offset - $lineStart));

        return str_starts_with($before, '*')
            || str_starts_with($before, '//')
            || str_starts_with($before, '#')
            || str_starts_with($before, '|');
    }

    public function test_nothing_filters_a_date_with_where_date(): void
    {
        $offences = [];

        foreach ($this->phpFiles() as $path) {
            if (in_array(basename($path), self::ALLOWED, true)) {
                continue;
            }

            $source = file_get_contents($path);

            if (! preg_match_all('/\b(?:or)?[wW]hereDate\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($m[0] as [$match, $offset]) {
                if ($this->isCommentLine($source, $offset)) {
                    continue;
                }
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $offences[] = basename($path).':'.$line;
            }
        }

        $this->assertSame(
            [],
            $offences,
            'whereDate() cannot use a date index — the column ends up inside date(), '
                .'and the query scans. Use whereDateFrom / whereDateUpTo / whereDateOn '
                ."(App\\Support\\SargableDateFilters) instead:\n  ".implode("\n  ", $offences)
        );
    }

    /** The scan has to be able to fail, or it is decoration. */
    public function test_the_scan_would_catch_a_real_use(): void
    {
        $code = "<?php\n\$q->whereDate('date', '>=', \$from);\n";

        $this->assertSame(1, preg_match_all('/\b(?:or)?[wW]hereDate\s*\(/', $code, $m));
        $this->assertFalse($this->isCommentLine($code, strpos($code, 'whereDate')));
    }

    /** And it must not flag the prose that explains the rule. */
    public function test_a_comment_mentioning_it_is_not_a_use(): void
    {
        $code = "<?php\n// whereDate('date', '>=', \$from) cannot use the index.\n";

        $this->assertTrue($this->isCommentLine($code, strpos($code, 'whereDate')));
    }
}

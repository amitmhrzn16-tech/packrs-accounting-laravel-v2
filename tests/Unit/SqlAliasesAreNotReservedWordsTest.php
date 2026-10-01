<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * No raw SQL alias may be a MySQL/MariaDB reserved word.
 *
 * The tests run on SQLite and production runs on MariaDB, so this whole class
 * of bug is invisible to every other test in the suite. `COUNT(*) as lines`
 * passed 909 tests and answered 1064 on the first page load in production,
 * because LINES is reserved — it belongs to LOAD DATA — and SQLite does not
 * reserve it.
 *
 * Quoting the alias would also work. This forbids it instead: a backtick makes
 * one query legal and leaves the next person to discover the rule the same way.
 *
 * Deliberately a text scan rather than a query run. It needs no database, so it
 * cannot be the test that gets skipped for want of a MySQL service, which is
 * exactly how the gap appeared.
 */
class SqlAliasesAreNotReservedWordsTest extends TestCase
{
    /**
     * Reserved in MySQL 8 / MariaDB and plausible as an alias somebody would
     * reach for. Not the full list, which runs past 250 words — these are the
     * ones that read like a column name.
     */
    private const RESERVED = [
        'lines', 'order', 'group', 'key', 'keys', 'range', 'rank', 'lead', 'lag',
        'usage', 'interval', 'match', 'option', 'values', 'read', 'write',
        'repeat', 'system', 'rows', 'row', 'check', 'force', 'ignore', 'left',
        'right', 'inner', 'outer', 'join', 'where', 'select', 'from', 'having',
        'limit', 'offset', 'union', 'exists', 'between', 'like', 'rlike',
        'div', 'mod', 'is', 'in', 'as', 'by', 'asc', 'desc', 'distinct',
        'current_date', 'current_time', 'default', 'null', 'true', 'false',
        'primary', 'unique', 'index', 'table', 'column', 'database', 'schema',
        'grant', 'revoke', 'lock', 'unlock', 'partition', 'window', 'over',
        'recursive', 'with', 'case', 'when', 'then', 'else', 'end', 'cast',
        'convert', 'binary', 'collate', 'using', 'natural', 'cross', 'straight_join',
        'condition', 'call', 'return', 'leave', 'loop', 'while', 'until',
        'declare', 'cursor', 'fetch', 'close', 'open', 'signal', 'resignal',
        'both', 'leading', 'trailing', 'escape', 'separator', 'outfile', 'infile',
        'terminated', 'enclosed', 'optionally', 'starting', 'load', 'replace',
        'delayed', 'low_priority', 'high_priority', 'quick', 'local', 'global',
        'session', 'status', 'variables', 'before', 'after', 'each', 'trigger',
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

    public function test_no_raw_select_aliases_a_reserved_word(): void
    {
        $reserved = array_map('strtolower', self::RESERVED);
        $offences = [];

        foreach ($this->phpFiles() as $path) {
            $source = file_get_contents($path);

            // Only the raw-SQL calls: an `as` inside ordinary PHP, a docblock,
            // or a prose comment is not an alias and must not be flagged.
            if (! preg_match_all(
                '/(?:selectRaw|whereRaw|havingRaw|orderByRaw|DB::raw|selectSub)\s*\(\s*([\'"])(.*?)\1/s',
                $source,
                $matches,
            )) {
                continue;
            }

            foreach ($matches[2] as $sql) {
                // `as foo` where foo is bare — a quoted or backticked alias is
                // legal and left alone.
                if (! preg_match_all('/\bas\s+([a-z_][a-z0-9_]*)\b/i', $sql, $aliases)) {
                    continue;
                }
                foreach ($aliases[1] as $alias) {
                    if (in_array(strtolower($alias), $reserved, true)) {
                        $offences[] = basename($path).": as {$alias}  —  in \"{$sql}\"";
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offences,
            'Raw SQL aliases a MySQL/MariaDB reserved word. SQLite accepts these and '
                .'MariaDB answers 1064, so no other test in this suite can catch it. '
                ."Rename the alias (not backtick it):\n  ".implode("\n  ", $offences)
        );
    }

    /** The guard has to be able to fail, or it is decoration. */
    public function test_the_scan_would_catch_the_bug_it_exists_for(): void
    {
        $sql = 'COUNT(*) as lines, SUM(cod_amount) as cod_amount';

        preg_match_all('/\bas\s+([a-z_][a-z0-9_]*)\b/i', $sql, $aliases);

        $this->assertContains('lines', $aliases[1]);
        $this->assertContains('lines', array_map('strtolower', self::RESERVED));
        // And that an innocent alias beside it is not flagged.
        $this->assertNotContains('cod_amount', array_map('strtolower', self::RESERVED));
    }
}

<?php

namespace App\Slack;

/**
 * A tool's JSON answer, as something a person can read in Slack.
 *
 * Generic on purpose. There are nineteen tools and more will come; a
 * hand-written layout for each would be nineteen things to keep in step with
 * the registry. Instead: scalars as "label: value", nested objects one level
 * down, lists as a count and their first rows on a line each. Long answers
 * are cut with a note saying so, never silently — Slack's section limit is
 * 3,000 characters and a half-printed table that looks whole is worse than a
 * short one that says "ask for a shorter range".
 */
final class SlackFormatter
{
    public const MAX_CHARS = 2800;

    public const LIST_ROWS = 10;

    public static function render(string $title, mixed $data): string
    {
        $lines = ["*{$title}*"];
        self::walk($data, $lines, 0);

        $text = implode("\n", $lines);

        if (mb_strlen($text) > self::MAX_CHARS) {
            $text = mb_substr($text, 0, self::MAX_CHARS)
                ."\n…_cut here. Ask for a shorter period, or open the app for the full report._";
        }

        return $text;
    }

    private static function walk(mixed $data, array &$lines, int $depth): void
    {
        if (! is_array($data)) {
            $lines[] = self::indent($depth).self::scalar($data);

            return;
        }

        foreach ($data as $key => $value) {
            $label = self::label((string) $key);

            if (! is_array($value)) {
                $lines[] = self::indent($depth)."{$label}: ".self::scalar($value);

                continue;
            }

            if (array_is_list($value)) {
                $count = count($value);
                $lines[] = self::indent($depth)."{$label}: {$count}";
                foreach (array_slice($value, 0, self::LIST_ROWS) as $row) {
                    $lines[] = self::indent($depth + 1).'• '.self::row($row);
                }
                if ($count > self::LIST_ROWS) {
                    $lines[] = self::indent($depth + 1).'… and '.($count - self::LIST_ROWS).' more';
                }

                continue;
            }

            if ($depth >= 2) {
                $lines[] = self::indent($depth)."{$label}: ".self::row($value);

                continue;
            }

            $lines[] = self::indent($depth)."{$label}:";
            self::walk($value, $lines, $depth + 1);
        }
    }

    /** One list row on one line: its scalar fields, joined. */
    private static function row(mixed $row): string
    {
        if (! is_array($row)) {
            return self::scalar($row);
        }

        $parts = [];
        foreach ($row as $k => $v) {
            if (is_array($v) || $v === null || $v === '') {
                continue;
            }
            $parts[] = is_int($k) ? self::scalar($v) : self::label((string) $k).' '.self::scalar($v);
        }

        return implode(' · ', $parts);
    }

    private static function scalar(mixed $v): string
    {
        return match (true) {
            $v === null => '—',
            is_bool($v) => $v ? 'yes' : 'no',
            is_float($v) => number_format($v, 2),
            is_int($v) => abs($v) >= 1000 ? number_format($v) : (string) $v,
            default => self::escape((string) $v),
        };
    }

    private static function label(string $key): string
    {
        return ucfirst(str_replace('_', ' ', $key));
    }

    private static function indent(int $depth): string
    {
        return str_repeat('    ', $depth);
    }

    /** Slack's three control characters, so data can never become markup. */
    public static function escape(string $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
    }
}

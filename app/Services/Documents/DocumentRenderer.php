<?php

namespace App\Services\Documents;

use App\Support\NepaliNumerals;

/**
 * Fills a document template's placeholders.
 *
 * Deliberately a very small language. These are legal documents, and the useful
 * property of a template is that somebody can read it and see what it will say
 * — which stops being true the moment it grows conditionals and loops. So:
 *
 *   {{ name }}          the value, HTML-escaped
 *   {{ name|np }}       the value with Devanagari digits, for Nepali clauses
 *   {{ name|amount }}   grouped in thousands: 25000 → 25,000
 *   {{ name|npamount }} both of the above: 25000 → २५,०००
 *   {{ name|blank }}    the value, or a signature rule when it is empty
 *   {{# block }}        a named preset block, inserted as trusted HTML
 *
 * Anything else is left alone rather than guessed at, and an unknown name
 * renders as a blank rule rather than as the literal placeholder: a printed
 * agreement reading "{{ salary_gross }}" is worse than one with a space to
 * write in, and both are visible, which is the point.
 */
class DocumentRenderer
{
    /** What an empty or unknown field prints as — a rule to write on. */
    public const BLANK = '______________';

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $blocks  preset key => HTML
     */
    public function render(string $body, array $values, array $blocks = []): string
    {
        // Blocks first: a preset's own text may carry placeholders of its own,
        // which the field pass below then fills.
        $body = preg_replace_callback(
            '/\{\{#\s*([a-z0-9_]+)\s*\}\}/i',
            fn (array $m) => $blocks[strtolower($m[1])] ?? '',
            $body,
        ) ?? $body;

        return preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*(?:\|\s*([a-z]+)\s*)?\}\}/i',
            fn (array $m) => $this->field($values, strtolower($m[1]), strtolower($m[2] ?? '')),
            $body,
        ) ?? $body;
    }

    /** Every placeholder a template mentions, so a form can ask for them. */
    public function placeholders(string $body): array
    {
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*(?:\|[a-z]+\s*)?\}\}/i', $body, $m);

        return array_values(array_unique(array_map('strtolower', $m[1] ?? [])));
    }

    /** Every preset block a template uses. */
    public function blockNames(string $body): array
    {
        preg_match_all('/\{\{#\s*([a-z0-9_]+)\s*\}\}/i', $body, $m);

        return array_values(array_unique(array_map('strtolower', $m[1] ?? [])));
    }

    /** @param array<string, mixed> $values */
    private function field(array $values, string $name, string $filter): string
    {
        $raw = $values[$name] ?? null;
        $value = is_scalar($raw) ? trim((string) $raw) : '';

        if ($value === '') {
            // A rule, whatever the filter. "रु. ______________" is what the
            // source agreements print for a figure left to be written in.
            return self::BLANK;
        }

        return match ($filter) {
            'np' => e(NepaliNumerals::from($value)),
            'amount' => e($this->amount($value)),
            'npamount' => e(NepaliNumerals::amount($value)),
            // `blank` is the default behaviour; naming it documents intent at
            // the call site, which on a legal template is worth a word.
            default => e($value),
        };
    }

    private function amount(string $value): string
    {
        $number = (float) preg_replace('/[^0-9.\-]/', '', $value);

        return number_format($number, fmod($number, 1) === 0.0 ? 0 : 2);
    }
}

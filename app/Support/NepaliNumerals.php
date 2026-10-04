<?php

namespace App\Support;

/**
 * Western digits as Devanagari, for the Nepali half of a bilingual document.
 *
 * The agreements these templates come from write every figure twice: NPR 25,000
 * in the English clause and रु. २५,००० in the Nepali one. Printing Western
 * digits in a Nepali sentence is not wrong so much as obviously unfinished, and
 * on a document somebody signs that matters.
 *
 * Digits only. Separators, decimal points and currency words are left exactly
 * as they are: ०२५,००० would be a different number, and translating "NPR" is
 * not this class's business.
 */
final class NepaliNumerals
{
    private const DIGITS = ['०', '१', '२', '३', '४', '५', '६', '७', '८', '९'];

    public static function from(string $value): string
    {
        return preg_replace_callback(
            '/\d/',
            fn (array $m) => self::DIGITS[(int) $m[0]],
            $value,
        ) ?? $value;
    }

    /** An amount grouped in thousands, then in Devanagari: 25000 → २५,००० */
    public static function amount(float|int|string $value): string
    {
        $number = (float) preg_replace('/[^0-9.\-]/', '', (string) $value);
        $formatted = number_format($number, fmod($number, 1) === 0.0 ? 0 : 2);

        return self::from($formatted);
    }
}

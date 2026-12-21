<?php

namespace App\Services\Dms;

/**
 * The comparable form of a vendor's name.
 *
 * Two systems name the same shop and neither is wrong. We hold "AMORELLE"; the
 * courier files it as "AMORELLE (Head Office)", because the panel writes the
 * branch into the name it displays. Compared literally those are different
 * vendors, so a vendor-side company matching its own rows by name matched none
 * of them — 62 packages fetched, 0 recognised as ours, and the money reported as
 * somebody else's.
 *
 * A trailing parenthetical is the courier's filing, not part of the shop's
 * name, so it comes off. Only a trailing one, and only a balanced one: a shop
 * genuinely called "Threads (Nepal) Pvt Ltd" keeps its middle, and a name whose
 * brackets are part of it keeps them wherever they are not at the end.
 *
 * One place, because a comparison that disagreed with itself between the fetch,
 * the scope check and the ledger would file the same parcel differently at each
 * step.
 */
final class VendorName
{
    public static function key(?string $name): string
    {
        return mb_strtolower(self::withoutBranch($name));
    }

    /**
     * The shop's name as a person would write it, with the courier's filing
     * removed but its capitals left alone.
     *
     * The panel's vendor dropdown labels every shop with the branch it belongs
     * to — "AMORELLE (Chabahil)" — while the package table prints the name
     * alone. Storing the label verbatim would put a branch nobody chose into
     * the vendor's name everywhere it is displayed here.
     */
    public static function withoutBranch(?string $name): string
    {
        $name = trim((string) $name);

        // Only a trailing, balanced parenthetical: the branch, not a bracket
        // that is genuinely part of the name.
        $name = (string) preg_replace('/\s*\([^()]*\)\s*$/u', '', $name);

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** Whether two names describe the same shop. */
    public static function same(?string $a, ?string $b): bool
    {
        $a = self::key($a);

        return $a !== '' && $a === self::key($b);
    }

    /**
     * A looser form, for finding a shop from a name somebody typed.
     *
     * The same shop is written "Deda Collection", "deda colllection" and
     * "DEDA-COLLECTION (Head Office)" across the panel, the cash-out sheet and
     * a person's keyboard. Lower case, the branch off, everything but letters
     * and digits gone, and a letter typed twice or three times read as once.
     * Only for lookup: two shops are never treated as one on this alone.
     */
    public static function looseKey(?string $name): string
    {
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', self::key($name));

        return (string) preg_replace('/(.)\1+/u', '$1', $key);
    }

    /**
     * How far apart two names are once loosened: 0 is the same shop typed
     * differently, a small number is a typo, a large one is another shop.
     */
    public static function distance(?string $a, ?string $b): int
    {
        $a = self::looseKey($a);
        $b = self::looseKey($b);

        // levenshtein() counts bytes; these keys are short and mostly ASCII,
        // and for the odd Devanagari name a byte count is still a fair ranking.
        return levenshtein(mb_substr($a, 0, 255), mb_substr($b, 0, 255));
    }
}

<?php

namespace App\Services\Dms\Sorting;

/**
 * The place words in an address, spelled one way.
 *
 * Addresses come typed by hand, so one place has many spellings: Swoyambhu,
 * Soyambhu, Shoyambu; Bansthali, Banasathali; Naya Thimi, Nayathimi. A word
 * is kept twice: folded (double letters and the usual swaps evened out), and
 * as a skeleton (its consonants alone), which survives a missing or wrong
 * vowel. Neighbouring words are also kept joined, so "naya thimi" and
 * "nayathimi" are the same place, and "purano thimi" is not "naya thimi".
 */
final class PlaceWords
{
    /** Words that say nothing about where: how to deliver, or what is next to it. */
    private const NOISE = [
        'deli', 'delivery', 'deliver', 'today', 'tomorrow', 'near', 'nearby', 'next', 'opposite', 'opp', 'behind',
        'front', 'the', 'and', 'of', 'to', 'in', 'at', 'on', 'from', 'by', 'no', 'house', 'ward', 'req', 'before', 'after', 'pm', 'am',
        'nepal', 'pvt', 'ltd', 'please', 'call', 'contact', 'block', 'road', 'rd', 'side', 'gate', 'area', 'location',
        // Found in every part of the city.
        'bank', 'school', 'college', 'collage', 'hospital', 'clinic', 'pharmacy', 'medical', 'store', 'stores', 'shop', 'mart',
        'pasal', 'petrol', 'pump', 'futsal', 'cafe', 'restaurant', 'hotel', 'hostel', 'girls', 'boys', 'party', 'palace', 'banquet',
        'building', 'office', 'center', 'centre', 'driving', 'health', 'care', 'academy', 'montessori', 'boarding', 'secondary',
        'public', 'national', 'international', 'mandir', 'temple', 'chowk', 'chwok', 'chok', 'tole', 'tol', 'marg', 'marga', 'height',
        'colony', 'housing', 'apartment', 'complex', 'gym', 'fitness', 'momo', 'kirana', 'furniture', 'traders', 'suppliers',
    ];

    /**
     * Every feature of an address, strongest kind first.
     *
     * @return array<string, string> feature => the words it was read from
     */
    public static function features(string $address): array
    {
        $words = self::words($address);
        $out = [];

        foreach ($words as $i => $word) {
            $out += self::forms($word, $word);
            if (isset($words[$i + 1])) {
                $pair = $words[$i + 1];
                $out += self::forms($word.$pair, $word.' '.$pair);
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function words(string $address): array
    {
        $plain = mb_strtolower($address);
        $plain = preg_replace('/\d+/', ' ', $plain) ?? '';
        $words = preg_split('/[^\p{L}\p{M}]+/u', $plain) ?: [];

        return array_values(array_filter(
            $words,
            fn (string $w) => mb_strlen($w) >= 2 && ! in_array($w, self::NOISE, true),
        ));
    }

    /** @return array<string, string> */
    private static function forms(string $word, string $said): array
    {
        $folded = self::fold($word);
        if ($folded === '') {
            return [];
        }

        $out = ['w:'.$folded => $said];
        $bones = self::skeleton($folded);
        // Two or three consonants fit too many places to mean one.
        if (strlen($bones) >= 3) {
            $out['s:'.$bones] = $said;
        }

        return $out;
    }

    public static function fold(string $word): string
    {
        $w = mb_strtolower(trim($word));
        $w = strtr($w, [
            'ph' => 'f', 'chh' => 'c', 'ch' => 'c', 'sh' => 's', 'ksh' => 'x', 'th' => 't', 'dh' => 'd',
            'bh' => 'b', 'gh' => 'g', 'kh' => 'k', 'jh' => 'j', 'w' => 'v', 'aa' => 'a', 'ee' => 'i', 'oo' => 'u',
            'ou' => 'u', 'z' => 'j', 'q' => 'k',
        ]);

        return preg_replace('/(.)\1+/u', '$1', $w) ?? $w;
    }

    private static function skeleton(string $folded): string
    {
        if (! preg_match('/^[a-z]+$/', $folded)) {
            return '';
        }

        $first = $folded[0];
        $rest = strtr(substr($folded, 1), ['a' => '', 'e' => '', 'i' => '', 'o' => '', 'u' => '', 'y' => '', 'h' => '', 'v' => '']);

        return preg_replace('/(.)\1+/', '$1', $first.$rest) ?? '';
    }
}

<?php

namespace App\Services\Pickups;

/**
 * What a vendor's message says about today's pickup.
 *
 * Fixed words, no AI. It reads the English and romanised Nepali that vendors
 * write, and a few words in Devanagari. A wrong yes sends a rider for nothing
 * and a wrong no leaves parcels behind, so anything it isn't sure of is for a
 * person.
 */
final class AnswerReader
{
    public const YES = 'yes';

    public const NO = 'no';

    /** About the pickup, and not a plain yes or no. */
    public const UNCLEAR = 'unclear';

    /** About something else, for the ordinary replies. */
    public const OTHER = 'other';

    private const LONGEST = 200;

    private const NO_WORDS = '/(?<![\w\p{M}])(?:no|nope|nah|nai|none|nothing|not|don.?t|cha+i?na|chh+a?i?na|cha(?:ena|yena)|xa(?:ina|ena|yena|ina)|xaina|xena|hudaina|hunna|pardaina|pardena|छैन|छैनन्|पर्दैन|होइन)(?![\w\p{M}])/u';

    private const YES_WORDS = '/(?<![\w\p{M}])(?:yes+|yeah|yep|yup|ya|cha|chha|xa|chan|chhan|xan|ho|have|aau?nus|aau?nu|aauna|pathau?nus|pathaidinu?s|lina|come|छ|छन्|हो|आउनुस्|आउनुहोस्)(?![\w\p{M}])/u';

    private const PLAIN_YES = '/(?<![\w\p{M}])(?:yes+|yeah|yep|yup|aau?nus|aauna|pathau?nus|pathaidinu?s|आउनुस्|आउनुहोस्)(?![\w\p{M}])/u';

    private const MORNING = '/(?<![\w\p{M}])(?:morning|bihana?|बिहान)(?![\w\p{M}])/u';

    private const AFTERNOON = '/(?<![\w\p{M}])(?:after ?noon|evening|diuso|dioso|diuso|beluka|दिउँसो|बेलुका)(?![\w\p{M}])/u';

    private const BOTH = '/(?<![\w\p{M}])(?:both|dubai|duba?i ?(?:time|choti)?|दुबै)(?![\w\p{M}])/u';

    /** Not today, so not an answer about today either. */
    private const LATER = '/(?<![\w\p{M}])(?:tomorrow|bholi|parsi|भोलि|पर्सि)(?![\w\p{M}])/u';

    private const QUESTION = '/\?|(?<![\w\p{M}])(?:when|kahile|kati baje|kaha|where|why|kina|kun|which|कहिले|कहाँ)(?![\w\p{M}])/u';

    /** "Ok" may mean "yes, we have" or "I have read this". */
    private const NOD = '/^\W*(?:ok(?:ay|k)?|hajur|huncha|hunxa|hunchha|thik (?:cha|xa)|la|sure|हजुर|हुन्छ|👍|🙏)\W*(?:sir|mam|maam|dai|didi)?\W*$/u';

    /** @return array{answer: string, slots: list<string>, parcels: ?int} slots is empty when no part of the day was named */
    public static function read(string $message): array
    {
        $is = fn (string $answer, array $slots = [], ?int $parcels = null) => compact('answer', 'slots', 'parcels');

        $text = trim(mb_strtolower(strtr($message, array_combine(mb_str_split('०१२३४५६७८९'), range(0, 9)))));
        // "Good morning" is a greeting, not a time to come.
        $text = trim((string) preg_replace('/(?:good|gud|shubha|शुभ)\s*(?:morning|mrng|afternoon|evening|day|प्रभात)|(?<!\w)gm(?!\w)/u', ' ', $text));
        // "No. of parcels" is not a no.
        $text = (string) preg_replace('/(?<!\w)(?:no\.? of|number of|phone no\.?|contact no\.?)/u', ' ', $text);

        if ($text === '' || mb_strlen($text) > self::LONGEST || preg_match('/(?<![a-z0-9])(?=[a-z]*\d)(?=\d*[a-z])[a-z0-9]{8}(?![a-z0-9])/', $text)) {
            return $is(self::OTHER);
        }
        if (preg_match(self::NOD, $text)) {
            return $is(self::UNCLEAR);
        }

        $parcels = self::parcels($text);
        $yes = $no = $yesSlots = $noSlots = [];
        $later = false;
        foreach (preg_split('/[,.;\n।]+|(?<!\w)(?:ra|but|tara|and|aru|matra)(?!\w)/u', $text) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            if (preg_match(self::LATER, $part)) {
                $later = true;

                continue;
            }
            $slots = self::slots($part);
            $saysNo = (bool) preg_match(self::NO_WORDS, $part);
            $saysYes = preg_match(self::YES_WORDS, $part) || $slots !== [] || self::parcels($part) !== null;
            if ($saysNo) {
                $no[] = $part;
                array_push($noSlots, ...$slots);
                // "No" and "yes" or "please come" in one breath is nobody's plain answer.
                if (preg_match(self::PLAIN_YES, $part)) {
                    return $is(self::UNCLEAR);
                }
            } elseif ($saysYes) {
                $yes[] = $part;
                array_push($yesSlots, ...$slots);
            }
        }

        if ($yes === [] && $no === []) {
            return $is($later || preg_match('/pick ?up/u', $text) ? self::UNCLEAR : self::OTHER);
        }
        if (preg_match(self::QUESTION, $text)) {
            return $is(self::UNCLEAR);
        }
        $yesSlots = array_values(array_unique($yesSlots));
        if ($yes !== [] && $no !== []) {
            // "Morning chaina, afternoon cha" names a time on each side. Anything else contradicts itself.
            return $noSlots !== [] && $yesSlots !== [] && array_intersect($noSlots, $yesSlots) === []
                ? $is(self::YES, self::inOrder($yesSlots), $parcels)
                : $is(self::UNCLEAR);
        }
        if ($no !== []) {
            // "Not in the morning" leaves the afternoon open.
            return $is(count(array_unique($noSlots)) === 1 ? self::UNCLEAR : self::NO);
        }

        return $is(self::YES, self::inOrder($yesSlots), $parcels);
    }

    /** @return list<string> */
    private static function slots(string $part): array
    {
        if (preg_match(self::BOTH, $part)) {
            return ['morning', 'afternoon'];
        }

        return array_values(array_filter([
            preg_match(self::MORNING, $part) ? 'morning' : null,
            preg_match(self::AFTERNOON, $part) ? 'afternoon' : null,
        ]));
    }

    /** "3 ota", "5 parcels", "yes 4". Never a time of day or a phone number. */
    private static function parcels(string $text): ?int
    {
        return preg_match('/(?<![\d:])(\d{1,3})\s*(?:ota|wota|vata|wata|ota|pcs?|pieces?|parcels?|packages?|packets?|pkgs?|items?|orders?|वटा|ओटा)(?!\w)/u', $text, $m)
            || preg_match('/(?:parcels?|packages?|pickup)\s*[:=-]?\s*(\d{1,3})(?![\d:]|\s*(?:baje|am|pm|o.?clock))/u', $text, $m)
            || preg_match('/^\W*(?:yes+|cha|chha|xa)\W*(\d{1,3})\W*$/u', $text, $m)
            ? (int) $m[1] : null;
    }

    /** @param list<string> $slots @return list<string> */
    private static function inOrder(array $slots): array
    {
        return array_values(array_intersect(['morning', 'afternoon'], $slots));
    }
}

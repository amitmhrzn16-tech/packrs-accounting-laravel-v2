<?php

namespace App\Services\Dms\Tracking;

use Carbon\CarbonImmutable;

/**
 * What the staff's note on a late parcel comes to, as one of a few reasons.
 *
 * The note itself never leaves here: they hold other customers' phone numbers,
 * names and remarks about people. A note nobody has taught this class about
 * gives no reason, and the website then says only what the status says.
 */
final class DelayReason
{
    /** Read in this order, because "call not received at location" is about the call. */
    private const REASONS = [
        'phone_off' => '/switch(ed)? ?off|phone off|mobile off|(not|un) ?reachable/',
        'no_answer' => '/(call|phone)( is)? not|not rec[ei]+v|no answer|not answer|not respond|no respon/',
        'wrong_number' => '/wrong (number|no)\b|number wrong|invalid number/',
        'address' => '/(location|address) (is )?(change|wrong|not clear)|(change|wrong) (location|address)/',
        'shop_hold' => '/(hold|stop) by (the )?(vendor|shop)|(vendor|shop) (hold|stop)/',
        'away' => '/not in (the )?location|not at (home|location)|not available|out of (valley|town|station|ktm|kathmandu)/',
        'road' => '/bato ban|road (is )?(clos|block)|strike|nepal ban|landslide|heavy rain/',
        'on_hold' => '/\bhold\b/',
    ];

    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /** Further off than this is a slip of the pen. */
    private const DAYS_AHEAD = 45;

    public static function of(string $remark, string $step): ?string
    {
        $note = self::plain($remark);
        if ($step === 'cancelled') {
            return match (true) {
                (bool) preg_match('/cancel\w* by (the )?(vendor|shop)/', $note) => 'by_shop',
                (bool) preg_match('/cancel\w* by (the )?c\w*m[eo]r|not order/', $note) => 'by_customer',
                default => null,
            };
        }
        if (! ParcelStep::isDelay($step)) {
            return null;
        }
        foreach (self::REASONS as $reason => $words) {
            if (preg_match($words, $note)) {
                return $reason;
            }
        }

        return null;
    }

    /** The day a note like "dec 25 or 27 receive" puts it off to: the first one named. */
    public static function until(string $remark, CarbonImmutable $written): ?string
    {
        $month = '(?<m>'.implode('|', self::MONTHS).'|january|february|march|april|june|july|august|sept|september|october|november|december)';
        $note = self::plain($remark);
        if (! preg_match("/\\b{$month} (?<d>\\d{1,2})\\b/", $note, $at)
            && ! preg_match("/\\b(?<d>\\d{1,2}) ?(?:st|nd|rd|th)? {$month}\\b/", $note, $at)) {
            return null;
        }
        $m = array_search(substr($at['m'], 0, 3), self::MONTHS, true) + 1;
        $written = $written->startOfDay();
        foreach ([$written->year, $written->year + 1] as $year) {
            if (! checkdate($m, (int) $at['d'], $year)) {
                continue;
            }
            $day = $written->setDate($year, $m, (int) $at['d']);
            if ($day->gte($written) && $day->lte($written->addDays(self::DAYS_AHEAD))) {
                return $day->format('Y-m-d');
            }
        }

        return null;
    }

    /** The parcel now goes to somebody else, so what came before is not this customer's story. */
    public static function isPassedOn(string $remark): bool
    {
        return (bool) preg_match('/forward(ed)? to (the )?(next|an ?other|new) c/', self::plain($remark));
    }

    private static function plain(string $remark): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($remark)));
    }
}

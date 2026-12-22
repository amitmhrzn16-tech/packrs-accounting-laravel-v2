<?php

namespace App\Support;

use App\Services\Dms\VendorName;

/**
 * What kind of expense a voucher line is, read from the words on it.
 *
 * Riders type their own labels, so one rider's petrol arrives as "Petrol",
 * "petro", "Ptrol", "Petrol bihan ko" and "Fuel (21-27 nov)". Compared label
 * by label those would be five expenses with one claim each and no usual
 * amount for any of them. The voucher's category is no help: it is chosen at
 * approval, after the comparison is needed.
 *
 * Only the common kinds are grouped. Any other label is its own kind, spelled
 * the way it was typed apart from case, digits and punctuation.
 */
final class ExpenseParticularType
{
    public const PETROL = 'petrol';

    public const PARKING = 'parking';

    public const RIDE_HAILING = 'ride_hailing';

    public const RECHARGE = 'recharge';

    public const EXTRA_WORK = 'extra_work';

    public const SERVICING = 'servicing';

    public const FOOD = 'food';

    public const OTHER = 'other';

    private const LABELS = [
        self::PETROL => 'Petrol',
        self::PARKING => 'Parking',
        self::RIDE_HAILING => 'Indrive, Pathao or Yango',
        self::RECHARGE => 'Phone recharge',
        self::EXTRA_WORK => 'Extra deliveries',
        self::SERVICING => 'Bike servicing',
        self::FOOD => 'Food',
        self::OTHER => 'Other',
    ];

    /**
     * Words that settle the kind, tried in this order: "extra petrol" is
     * petrol, and "out of service area" is extra work rather than a service.
     */
    private const WORDS = [
        self::PETROL => ['petrol', 'petro', 'petr', 'portal', 'fuel', 'fiel', 'diesel', 'पेट्रोल'],
        self::PARKING => ['parking'],
        self::RIDE_HAILING => ['indrive', 'drive', 'yango', 'pathao'],
        self::RECHARGE => ['recharge', 'sim'],
        self::EXTRA_WORK => [
            'extra', 'out', 'ot', 'overtime', 'delivery', 'deliveries', 'delivered',
            'package', 'packages', 'parcel', 'parcels', 'pkg',
        ],
        self::SERVICING => ['service', 'servicing', 'repair', 'repairing'],
        self::FOOD => ['khaja', 'lunch', 'food', 'tea', 'snacks'],
    ];

    public static function of(?string $label): string
    {
        $words = self::words($label);

        foreach (self::WORDS as $type => $known) {
            if (array_intersect($words, $known) !== []) {
                return $type;
            }
            if ($type === self::PETROL && array_filter($words, self::looksLikePetrol(...)) !== []) {
                return $type;
            }
        }

        return $words === [] ? self::OTHER : implode(' ', $words);
    }

    /** The kind as somebody should read it. */
    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? mb_strtoupper(mb_substr($type, 0, 1)).mb_substr($type, 1);
    }

    /** @return list<string> lower-case words, without digits or punctuation */
    private static function words(?string $label): array
    {
        $clean = (string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', mb_strtolower((string) $label));

        return array_values(array_filter(explode(' ', $clean), fn ($word) => $word !== ''));
    }

    /**
     * "Ptrol", "Pwtrol", "Pertro", "Petrok". Every one seen so far starts with
     * a p and is within two slips of the word; asking for both keeps "metro"
     * and "parcel" out.
     */
    private static function looksLikePetrol(string $word): bool
    {
        return mb_strlen($word) >= 5
            && str_starts_with($word, 'p')
            && VendorName::distance($word, 'petrol') <= 2;
    }
}

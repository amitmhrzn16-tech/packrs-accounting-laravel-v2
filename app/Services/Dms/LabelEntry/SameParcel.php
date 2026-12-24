<?php

namespace App\Services\Dms\LabelEntry;

use App\Services\Dms\StatusReport\StatusReportPackage;
use Carbon\CarbonImmutable;

/**
 * Finds a label's parcel among those a client already has in the DMS.
 *
 * The phone decides, since it is what both sides copy digit by digit. Pure.
 */
final class SameParcel
{
    /**
     * The parcels with one of these phones, made on or after a day. Newest first.
     *
     * @param  list<string>  $phones
     * @param  iterable<StatusReportPackage>  $parcels
     * @return list<StatusReportPackage>
     */
    public static function byPhone(array $phones, iterable $parcels, CarbonImmutable $since): array
    {
        $found = [];
        foreach ($parcels as $parcel) {
            if (self::madeSince($parcel, $since) && array_intersect($phones, self::phones($parcel)) !== []) {
                $found[] = $parcel;
            }
        }
        usort($found, fn ($a, $b) => $b->createdAt <=> $a->createdAt);

        return $found;
    }

    /**
     * Practice only: the parcel that is plainly this one although the phone
     * differs, so that a phone read wrong counts as wrong and not as missing.
     *
     * @param  iterable<StatusReportPackage>  $parcels
     */
    public static function byName(string $name, ?int $amount, iterable $parcels, CarbonImmutable $since): ?StatusReportPackage
    {
        $found = [];
        foreach ($parcels as $parcel) {
            similar_text(mb_strtolower($name), mb_strtolower($parcel->customer), $alike);
            if ($name !== '' && $alike >= 85 && self::amount($parcel) === $amount && self::madeSince($parcel, $since)) {
                $found[] = $parcel;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /** @return list<string> */
    public static function phones(StatusReportPackage $parcel): array
    {
        preg_match_all('/9\d{9}/', (string) preg_replace('/(?<=\d)[\s-]+(?=\d)/', '', $parcel->phone), $m);

        return array_values(array_unique($m[0]));
    }

    public static function amount(StatusReportPackage $parcel): ?int
    {
        return preg_match('/\d[\d,]*(\.\d+)?/', $parcel->amount, $m)
            ? (int) round((float) str_replace(',', '', $m[0]))
            : null;
    }

    private static function madeSince(StatusReportPackage $parcel, CarbonImmutable $since): bool
    {
        // The list says the day, not always the time.
        return $parcel->createdAt === null || $parcel->createdAt->format('Y-m-d') >= $since->format('Y-m-d');
    }
}

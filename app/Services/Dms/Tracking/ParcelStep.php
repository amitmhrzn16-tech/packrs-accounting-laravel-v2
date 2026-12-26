<?php

namespace App\Services\Dms\Tracking;

use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\VendorMessages\EveningCount;

/**
 * The DMS's many statuses as the few steps a customer cares about.
 *
 * A status nobody has mapped is "with us": true of every parcel in the DMS,
 * and it promises nothing.
 */
final class ParcelStep
{
    public const DELIVERED = 'delivered';

    private const STEPS = [
        'ready to pick' => 'booked',
        'pick up' => 'picked_up',
        'picked' => 'picked_up',
        'receive' => 'at_office',
        'warehouse' => 'at_office',
        'ready to dispatch' => 'at_office',
        'dispatched' => 'on_the_way',
        'in transit' => 'on_the_way',
        'ready to deliver' => 'with_rider',
        'call not received' => 'no_answer',
        'postponed' => 'postponed',
        'location change' => 'address_change',
        'cancelled' => 'cancelled',
        'canceled' => 'cancelled',
        'delivered' => self::DELIVERED,
        'verified' => self::DELIVERED,
        'online pay' => self::DELIVERED,
        'online pay vendor' => self::DELIVERED,
    ];

    public static function of(string $status): string
    {
        $key = StatusReportParser::key($status);

        return match (true) {
            isset(self::STEPS[$key]) => self::STEPS[$key],
            // "Invoiced # 27215"
            str_starts_with($key, 'invoiced') => self::DELIVERED,
            str_starts_with($key, 'return'), $key === 'delivery return receive' => 'returning',
            default => 'with_us',
        };
    }

    /**
     * The status as the DMS writes it, which is what the website shows.
     *
     * "Invoiced # 27215" loses its number: that is the shop's paperwork. A
     * status with a longer number in it is somebody's note, so it says nothing.
     */
    public static function words(?string $status): ?string
    {
        $words = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/#.*$/us', '', (string) $status)));

        return $words === '' || preg_match('/\d{5}/', $words) ? null : mb_substr($words, 0, 40);
    }

    /** 'Ready_To-Deliver ' and 'Ready to Deliver' are one status, and so is every invoice number. */
    public static function same(?string $a, ?string $b): bool
    {
        return StatusReportParser::key((string) self::words($a)) === StatusReportParser::key((string) self::words($b));
    }

    /** Tried or meant for today, and it did not happen. */
    public static function isDelay(string $step): bool
    {
        return in_array($step, ['no_answer', 'postponed', 'address_change'], true);
    }

    /**
     * What Nepal Can Move says of a parcel the DMS last saw leaving. Null when
     * that adds nothing.
     */
    public static function fromNcm(string $status): ?string
    {
        return match (true) {
            $status === EveningCount::DELIVERED => self::DELIVERED,
            $status === EveningCount::COMING_BACK => 'returning',
            (bool) preg_match('/^sent for delivery/i', $status) => 'out',
            (bool) preg_match('/^arrived/i', $status) => 'at_branch',
            (bool) preg_match('/^dispatched/i', $status) => 'on_the_way',
            default => null,
        };
    }

    /**
     * NCM's status as NCM writes it, with the day apart: "Delivered 23/12/2026"
     * is "Delivered" on 2026-12-23. Letters only, so nothing typed into it gets
     * out, and "Moved to return number" is our own note, not NCM's.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function ncmWords(?string $status): array
    {
        if (! preg_match('/^([a-z][a-z -]{2,39}?)(?: (\d{1,2})\/(\d{1,2})\/(\d{4}))?$/i', trim((string) $status), $m)
            || preg_match('/^moved to return/i', $m[1])) {
            return [null, null];
        }
        $dated = isset($m[4]) && checkdate((int) $m[3], (int) $m[2], (int) $m[4]);

        return [$m[1], $dated ? sprintf('%04d-%02d-%02d', $m[4], $m[3], $m[2]) : null];
    }

    /** Office work after a delivery: its day in the DMS is not the day of the delivery. */
    public static function isPaperwork(string $status): bool
    {
        return (bool) preg_match('/^(verified|invoiced)\b/', StatusReportParser::key($status));
    }
}

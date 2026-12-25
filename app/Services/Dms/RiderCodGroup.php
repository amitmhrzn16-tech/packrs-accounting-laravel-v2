<?php

namespace App\Services\Dms;

/**
 * Which part of a rider's day a parcel belongs to, from the DMS's own status.
 *
 * Cash: delivered, also after the office has verified or invoiced it. The
 * rider holds this money.
 * Day groups, read with the delivered parcels for the day: Cancelled, Online
 * Pay and Online Pay (Vendor). Shown apart, never in the cash the rider owes,
 * because the rider collected no cash for them.
 * Open groups, read as they stand now: Ready to Deliver, Postponed, Call Not
 * Received and Location Change. A parcel shows in one only while it still
 * has that status; once someone moves it on, it leaves.
 */
final class RiderCodGroup
{
    public const CASH = 'cash';

    public const CANCELLED = 'cancelled';

    public const ONLINE_PAY = 'online_pay';

    public const ONLINE_PAY_VENDOR = 'online_pay_vendor';

    public const READY_TO_DELIVER = 'ready_to_deliver';

    public const POSTPONED = 'postponed';

    public const CALL_NOT_RECEIVED = 'call_not_received';

    public const LOCATION_CHANGE = 'location_change';

    /** Paid before delivery. The rider carries it and collects nothing; its status says how far it is. */
    public const PREPAID = 'prepaid';

    /** No longer in any group the page shows. */
    public const MOVED_ON = 'moved_on';

    public const DAY_GROUPS = [self::CANCELLED, self::ONLINE_PAY, self::ONLINE_PAY_VENDOR];

    public const OPEN_GROUPS = [self::READY_TO_DELIVER, self::POSTPONED, self::CALL_NOT_RECEIVED, self::LOCATION_CHANGE];

    /** The DMS's own words for each group. */
    public const LABELS = [
        self::CASH => 'Delivered',
        self::CANCELLED => 'Cancelled',
        self::ONLINE_PAY => 'Online Pay',
        self::ONLINE_PAY_VENDOR => 'Online Pay (Vendor)',
        self::READY_TO_DELIVER => 'Ready to Deliver',
        self::POSTPONED => 'Postponed',
        self::CALL_NOT_RECEIVED => 'Call Not Received',
        self::LOCATION_CHANGE => 'Location Change',
    ];

    private const BY_STATUS = [
        'delivered' => self::CASH,
        'verified' => self::CASH,
        'invoiced' => self::CASH,
        'cancelled' => self::CANCELLED,
        'canceled' => self::CANCELLED,
        'online pay' => self::ONLINE_PAY,
        'online pay (vendor)' => self::ONLINE_PAY_VENDOR,
        'ready to deliver' => self::READY_TO_DELIVER,
        'postponed' => self::POSTPONED,
        'call not received' => self::CALL_NOT_RECEIVED,
        'location change' => self::LOCATION_CHANGE,
    ];

    /** The group for a status as the DMS writes it, or null for any other. */
    public static function forStatus(?string $status): ?string
    {
        $label = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', explode('#', (string) $status)[0])));

        return self::BY_STATUS[$label] ?? null;
    }
}

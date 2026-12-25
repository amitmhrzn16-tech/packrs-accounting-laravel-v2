<?php

namespace App\Services\Dms\Tracking;

use App\Services\Dms\StatusReport\StatusReportParser;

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

    /** Office work after a delivery: its day in the DMS is not the day of the delivery. */
    public static function isPaperwork(string $status): bool
    {
        return (bool) preg_match('/^(verified|invoiced)\b/', StatusReportParser::key($status));
    }
}

<?php

namespace App\Services\Dms\Tracking;

use App\Services\Dms\StatusReport\StatusReportParser;
use Carbon\CarbonImmutable;

/**
 * A parcel's way from the shop to the door, oldest step first.
 *
 * Each step is {step, status, at, why, until}: `status` in the DMS's own words, null
 * for the day it was booked and for steps kept before the words were. `at` is Kathmandu's clock: a day and a
 * time from the parcel's own log, or only the day while the log is unread.
 */
final class Journey
{
    /** Longer than any honest delivery. */
    private const MOST = 30;

    /**
     * @param  list<array{by: string, status: string, remark: string, at: string}>  $log  newest first
     * @return list<array{step: string, status: ?string, at: ?string, why: ?string, until: ?string}>
     */
    public static function fromLog(array $log, StatusReportParser $parser): array
    {
        $steps = [];
        foreach (array_reverse($log) as $entry) {
            $step = ParcelStep::of($entry['status']);
            $at = $parser->date($entry['at']);
            if (DelayReason::isPassedOn($entry['remark'])) {
                $steps = [];
            }
            if ($at === null || ParcelStep::words($entry['status']) === null) {
                continue;
            }
            $steps = self::add($steps, $entry['status'], $at->format('Y-m-d\TH:i'),
                DelayReason::of($entry['remark'], $step),
                ParcelStep::isDelay($step) ? DelayReason::until($entry['remark'], CarbonImmutable::instance($at)) : null);
        }

        return $steps;
    }

    /**
     * One more step, unless it only repeats the last one.
     *
     * A second call without an answer is news when it is another day.
     */
    public static function add(array $steps, string $status, ?string $at, ?string $why = null, ?string $until = null): array
    {
        $step = ParcelStep::of($status);
        $last = array_key_last($steps);
        $same = $last !== null && (isset($steps[$last]['status'])
            ? ParcelStep::same($steps[$last]['status'], $status)
            : $steps[$last]['step'] === $step);
        if ($same && (! ParcelStep::isDelay($step) || self::day($steps[$last]['at']) === self::day($at))) {
            // Same step the same day: the later note is the better informed one.
            $steps[$last]['why'] = $why ?? $steps[$last]['why'];
            $steps[$last]['until'] = $until ?? $steps[$last]['until'];

            return $steps;
        }
        $steps[] = ['step' => $step, 'status' => ParcelStep::words($status), 'at' => $at, 'why' => $why, 'until' => $until];

        return array_slice($steps, -self::MOST);
    }

    private static function day(?string $at): string
    {
        return substr((string) $at, 0, 10);
    }
}

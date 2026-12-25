<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Reads a rider's latest fixes for the office's live map: are they moving or
 * stopped (and since when), and is their phone sharing in the background or
 * only while the app is open.
 *
 * App 1.5 and later hand tracking to a background service that records a fix
 * every 30 seconds. Older apps watch the position from the page itself, which
 * reports about every second and stops when the app is closed. The gap between
 * fixes is the only sign of the app version the server has.
 */
class RiderMotion
{
    /** Two fixes closer than this count as the same spot. */
    public const STILL_RADIUS_M = 150;

    /** Moving means a fix this recent was away from where the rider is now. */
    public const MOVING_WINDOW_MIN = 5;

    /** A median gap shorter than this means the app reports only while open. */
    public const BACKGROUND_GAP_SEC = 10;

    /**
     * @param  array<int, array{lat: float, lng: float, recorded_at: Carbon}>  $fixes
     *                                                                           newest first
     * @return array{motion: ?string, stopped_since: ?string, tracker: ?string}
     */
    public static function read(array $fixes, Carbon $now): array
    {
        $out = ['motion' => null, 'stopped_since' => null, 'tracker' => null];
        if ($fixes === []) {
            return $out;
        }

        $out['tracker'] = self::tracker($fixes);

        $latest = $fixes[0];
        $since = $latest['recorded_at'];
        $moving = false;
        foreach ($fixes as $f) {
            $metres = GeoDistance::haversineKm($latest['lat'], $latest['lng'], $f['lat'], $f['lng']) * 1000;
            if ($metres > self::STILL_RADIUS_M) {
                $moving = $f['recorded_at']->greaterThanOrEqualTo($latest['recorded_at']->copy()->subMinutes(self::MOVING_WINDOW_MIN));
                break;
            }
            $since = $f['recorded_at'];
        }

        $out['motion'] = $moving ? 'moving' : 'stopped';
        if (! $moving) {
            $out['stopped_since'] = $since->toIso8601String();
        }

        return $out;
    }

    /** @param  array<int, array{recorded_at: Carbon}>  $fixes  newest first */
    private static function tracker(array $fixes): ?string
    {
        $gaps = [];
        $recent = array_slice($fixes, 0, 21);
        for ($i = 1; $i < count($recent); $i++) {
            $gaps[] = abs($recent[$i - 1]['recorded_at']->getTimestamp() - $recent[$i]['recorded_at']->getTimestamp());
        }
        if (count($gaps) < 4) {
            return null;
        }
        sort($gaps);
        $median = $gaps[intdiv(count($gaps), 2)];

        return $median < self::BACKGROUND_GAP_SEC ? 'app_open' : 'background';
    }
}

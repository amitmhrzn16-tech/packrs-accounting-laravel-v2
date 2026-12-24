<?php

namespace App\Services\Dms\Forecast;

/**
 * How many parcels vendors will book on each coming day.
 *
 * A day is: the level of the last weeks, times what its weekday usually is,
 * times what the season did in earlier years, times what its festival did in
 * earlier years. Plain averages, so every figure can be explained to the person
 * reading it, and no service is asked.
 *
 * It only ever looks at days before the one it is asked from, which is what
 * lets ForecastTest ask it about the past and compare.
 *
 * Pure: no database, no clock.
 */
final class ParcelForecaster
{
    /** Plain days the level is read from, and how fast an older one fades. */
    private const LEVEL_DAYS = 42;

    private const LEVEL_HALF_LIFE = 9.0;

    /** Plain days the weekdays are read from. */
    private const WEEKDAY_DAYS = 98;

    /** How much of last years' change of season to expect again. */
    private const SEASON_WEIGHT = 0.5;

    /** A small festival seen once says little: n years count n / (n + this). */
    private const DOUBT = 1.5;

    /** @var array<string, bool> */
    private array $plain = [];

    /** @var array<string, array{level: float, weekdays: array<int, float>}|null> */
    private array $known = [];

    /** @param array<string, int> $counts day => parcels booked */
    public function __construct(private readonly array $counts, private readonly FestivalCalendar $calendar) {}

    /**
     * @param  string  $today  days before it are known, it and later ones are not
     * @return list<array{day: string, expected: float, factor: float, festival: ?string, years: int}>
     */
    public function from(string $today, int $days, int $skip = 0): array
    {
        $now = $this->knownBy($today);
        if ($now === null) {
            return [];
        }

        $out = [];
        for ($i = $skip; $i < $skip + $days; $i++) {
            $day = FestivalCalendar::add($today, $i);
            [$factor, $festival, $years] = $this->festivalOn($day, $today);
            $normal = $now['level'] * $this->season($today, $day) * $now['weekdays'][FestivalCalendar::weekday($day)];
            $out[] = ['day' => $day, 'expected' => $normal * $factor, 'factor' => $factor, 'festival' => $festival, 'years' => $years];
        }

        return $out;
    }

    /**
     * The level and the weekdays, from the plain days before one day.
     *
     * @return array{level: float, weekdays: array<int, float>}|null null when there is too little to go by
     */
    private function knownBy(string $day): ?array
    {
        if (array_key_exists($day, $this->known)) {
            return $this->known[$day];
        }

        $byWeekday = $recent = [];
        for ($d = FestivalCalendar::add($day, -1), $seen = $gone = 0; $seen < self::WEEKDAY_DAYS && $gone < 200; $gone++, $d = FestivalCalendar::add($d, -1)) {
            if (! isset($this->counts[$d]) || ! $this->isPlain($d)) {
                continue;
            }
            $seen++;
            $byWeekday[FestivalCalendar::weekday($d)][] = $this->counts[$d];
            if ($seen <= self::LEVEL_DAYS) {
                $recent[] = [$d, $gone];
            }
        }
        if (count($byWeekday) < 7 || count($recent) < 14) {
            return $this->known[$day] = null;
        }

        $middle = array_map(self::median(...), $byWeekday);
        $average = array_sum($middle) / 7;
        if ($average <= 0) {
            return $this->known[$day] = null;
        }
        $weekdays = array_map(fn ($m) => max(0.02, $m / $average), $middle);

        $sum = $weight = 0.0;
        foreach ($recent as $at => [$d]) {
            $w = $weekdays[FestivalCalendar::weekday($d)];
            // A Saturday is a handful of parcels, and says little about the week.
            $counts = 0.5 ** ($at / self::LEVEL_HALF_LIFE) * min(1.0, $w);
            $sum += $counts * $this->counts[$d] / $w;
            $weight += $counts;
        }

        return $this->known[$day] = ['level' => $sum / $weight, 'weekdays' => $weekdays];
    }

    /** What the season did between these two days in earlier years, half believed. */
    private function season(string $today, string $day): float
    {
        $ahead = FestivalCalendar::daysBetween($today, $day);
        if ($ahead < 7) {
            return 1.0;
        }
        $changes = [];
        foreach ([364, 728, 1092] as $back) {
            $then = $this->around(FestivalCalendar::add($today, -$back - 7));
            $later = $this->around(FestivalCalendar::add($day, -$back));
            if ($then !== null && $later !== null) {
                $changes[] = log($later / $then);
            }
        }

        return $changes === [] ? 1.0 : exp(self::SEASON_WEIGHT * min(1, $ahead / 28) * array_sum($changes) / count($changes));
    }

    /** The level of the plain days within two weeks of a day long past. */
    private function around(string $day): ?float
    {
        $sums = $n = array_fill(0, 7, 0);
        for ($i = -14; $i <= 14; $i++) {
            $d = FestivalCalendar::add($day, $i);
            if (isset($this->counts[$d]) && $this->isPlain($d)) {
                $w = FestivalCalendar::weekday($d);
                $sums[$w] += $this->counts[$d];
                $n[$w]++;
            }
        }
        $total = $seen = 0;
        foreach ($n as $w => $count) {
            // Saturdays left out: the rest of the week decides.
            if ($count > 0 && $w !== 6) {
                $total += $sums[$w] / $count;
                $seen++;
            }
        }

        return $seen === 6 && $total > 0 ? $total / 6 : null;
    }

    /** @return array{0: float, 1: ?string, 2: int} times what, by which festival, seen in how many years */
    private function festivalOn(string $day, string $today): array
    {
        $factor = 1.0;
        $by = null;
        $years = 0;
        foreach ($this->calendar->near($day) as $f) {
            $seen = [];
            foreach ($this->calendar->earlier($f['key'], $f['anchor']) as $anchor) {
                $then = FestivalCalendar::add($anchor, $f['offset']);
                if ($then >= $today || ! isset($this->counts[$then])) {
                    continue;
                }
                $before = $this->knownBy($this->calendar->opens($f['key'], $anchor));
                if ($before !== null) {
                    $seen[] = $this->counts[$then] / ($before['level'] * $before['weekdays'][FestivalCalendar::weekday($then)]);
                }
            }
            if ($seen === []) {
                continue;
            }
            $n = count($seen);
            $mean = min(3.0, array_sum($seen) / $n);
            if (! $f['moves']) {
                $mean = 1 + ($mean - 1) * $n / ($n + self::DOUBT);
            }
            // One festival a day: the one that changes most, unless a great one is on.
            if ($by === null || (! $f['moves'] && abs($mean - 1) > abs($factor - 1))) {
                [$factor, $by, $years] = [$mean, $f['key'], $n];
            }
            if ($f['moves']) {
                break;
            }
        }

        return [$factor, $by, $years];
    }

    private function isPlain(string $day): bool
    {
        return $this->plain[$day] ??= $this->calendar->isPlain($day);
    }

    /** @param list<int|float> $values */
    public static function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n === 0 ? 0.0 : ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
    }
}

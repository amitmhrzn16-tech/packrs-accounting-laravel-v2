<?php

namespace App\Services\Dms\Forecast;

/**
 * How many parcels vendors will book on each coming day.
 *
 * A day is: the level of the last weeks, times what its weekday usually is,
 * times what its festival did in earlier years. Plain averages, so every figure
 * can be explained to the person reading it, and no service is asked. What the
 * season did in earlier years was tried on 2023 to 2026 and made it no better.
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

    private const LEVEL_HALF_LIFE = 14.0;

    /** Plain days the weekdays are read from. */
    private const WEEKDAY_DAYS = 98;

    /** A small festival seen once says little: n years count n / (n + this). */
    private const DOUBT = 1.5;

    /** Below this share of an ordinary day, nobody was working. */
    private const DAY_OFF = 0.3;

    /** The most a festival multiplies a day by. */
    private const MOST = 2.5;

    /** What a festival's own day counts, beside one for the day before and after. */
    private const OWN_DAY = 2;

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
            $normal = $now['level'] * $now['weekdays'][FestivalCalendar::weekday($day)];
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

    /** @return array{0: float, 1: ?string, 2: int} times what, by which festival, seen in how many years */
    private function festivalOn(string $day, string $today): array
    {
        $factor = 1.0;
        $by = null;
        $years = 0;
        foreach ($this->calendar->near($day) as $f) {
            $came = $usual = $weeks = 0.0;
            $n = 0;
            foreach ($this->calendar->earlier($f['key'], $f['anchor']) as $anchor) {
                $before = $this->knownBy($this->calendar->opens($f['key'], $anchor));
                if ($before === null) {
                    continue;
                }
                $has = false;
                // The days beside it steady a figure from one Saturday.
                foreach ($f['moves'] ? [0 => self::OWN_DAY, -1 => 1, 1 => 1] : [0 => 1] as $beside => $counts) {
                    $then = FestivalCalendar::add($anchor, $f['offset'] + $beside);
                    if ($then >= $today || ! isset($this->counts[$then]) || ! $this->calendar->teaches($then, $f['moves'])) {
                        continue;
                    }
                    $weekday = $before['weekdays'][FestivalCalendar::weekday($then)];
                    $came += $counts * $this->counts[$then];
                    $usual += $counts * $before['level'] * $weekday;
                    if ($beside === 0) {
                        $has = true;
                        $weeks += min(1.0, $weekday);
                    }
                }
                $n += $has ? 1 : 0;
            }
            if ($n === 0 || $usual <= 0) {
                continue;
            }
            $mean = min(self::MOST, $came / $usual);
            // A working day everyone was off is off again. Any other small
            // change seen once may have been chance.
            if (! $f['moves'] && ($mean > self::DAY_OFF || $weeks < 0.7)) {
                $mean = 1 + ($mean - 1) * $weeks / ($weeks + self::DOUBT);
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

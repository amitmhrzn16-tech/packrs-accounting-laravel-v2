<?php

namespace App\Services\Dms\Forecast;

/**
 * How well the forecast would have done on days already past.
 *
 * Each week of the past it is asked for the days ahead with nothing later than
 * that morning known, and its answers are laid beside what really came. So is
 * the simplest guess there is: the average of the last four same weekdays.
 * The misses also set the range shown around a coming day, but for days a
 * protest or an election shut: nobody can say when the next one comes.
 */
final class ForecastTest
{
    /** Days ahead: a day of the first week, of the first month, or beyond. */
    private const NEAR = 7;

    private const MONTH = 28;

    /** Below this share of a usual day a miss in percent means nothing. */
    private const WORTH_MEASURING = 0.25;

    /** A range without the lowest and the highest tenth of the misses. */
    private const LOW = 0.1;

    private const HIGH = 0.9;

    /**
     * @param  list<array{day: string, ahead: int, expected: float, simple: ?float, real: int, festival: bool, odd: bool}>  $tries
     */
    private function __construct(public readonly array $tries) {}

    /**
     * @param  array<string, int>  $counts
     * @param  int  $weeks  mornings asked, a week apart, back from today
     */
    public static function run(array $counts, FestivalCalendar $calendar, string $today, int $weeks = 52, int $reach = 56): self
    {
        $forecaster = new ParcelForecaster($counts, $calendar);
        $tries = [];
        for ($w = 1; $w <= $weeks; $w++) {
            $morning = FestivalCalendar::add($today, -7 * $w);
            foreach ($forecaster->from($morning, $reach) as $f) {
                if ($f['day'] >= $today || ! isset($counts[$f['day']])) {
                    continue;
                }
                $tries[] = [
                    'day' => $f['day'], 'ahead' => FestivalCalendar::daysBetween($morning, $f['day']), 'expected' => $f['expected'],
                    'simple' => self::simple($counts, $morning, $f['day']), 'real' => $counts[$f['day']],
                    'festival' => self::greatOne($calendar, $f['day']), 'odd' => ! $calendar->teaches($f['day'], true),
                ];
            }
        }

        return new self($tries);
    }

    /** The average of the last four same weekdays known that morning. */
    private static function simple(array $counts, string $morning, string $day): ?float
    {
        $back = (int) ceil((FestivalCalendar::daysBetween($morning, $day) + 1) / 7) * 7;
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $d = FestivalCalendar::add($day, -$back - 7 * $i);
            if (isset($counts[$d])) {
                $seen[] = $counts[$d];
            }
        }

        return $seen === [] ? null : array_sum($seen) / count($seen);
    }

    private static function greatOne(FestivalCalendar $calendar, string $day): bool
    {
        return ($calendar->near($day)[0]['moves'] ?? false) === true;
    }

    /**
     * Total miss beside total parcels, for the days so many days ahead.
     *
     * @return array{days: int, miss: ?float, simple_miss: ?float, in_range: ?float}
     */
    public function score(int $from, int $to, ?bool $festival = null): array
    {
        $days = $miss = $simple = $real = $in = 0;
        foreach ($this->tries as $t) {
            if ($t['ahead'] < $from || $t['ahead'] > $to || $t['simple'] === null || ($festival !== null && $t['festival'] !== $festival)) {
                continue;
            }
            $days++;
            $real += $t['real'];
            $miss += abs($t['expected'] - $t['real']);
            $simple += abs($t['simple'] - $t['real']);
            [$low, $high] = $this->range($t['expected'], $t['ahead'], $t['festival']);
            $in += $t['real'] >= floor($low) && $t['real'] <= ceil($high) ? 1 : 0;
        }

        return [
            'days' => $days,
            'miss' => $real > 0 ? round($miss / $real, 3) : null,
            'simple_miss' => $real > 0 ? round($simple / $real, 3) : null,
            'in_range' => $days > 0 ? round($in / $days, 3) : null,
        ];
    }

    /** @return array{0: float, 1: float} where most days like it ended up */
    public function range(float $expected, int $ahead, bool $festival): array
    {
        [$low, $high] = $this->spread($ahead, $festival);

        return [$expected * $low, $expected * $high];
    }

    /** @var array<string, array{0: float, 1: float}> */
    private array $spreads = [];

    /** @return array{0: float, 1: float} */
    private function spread(int $ahead, bool $festival): array
    {
        $band = $ahead < self::NEAR ? 0 : ($ahead < self::MONTH ? 1 : 2);

        return $this->spreads[$band.($festival ? 'f' : '')] ??= (function () use ($band, $festival) {
            $worth = self::WORTH_MEASURING * array_sum(array_column($this->tries, 'real')) / max(1, count($this->tries));
            $ratios = [];
            foreach ($this->tries as $t) {
                $its = $t['ahead'] < self::NEAR ? 0 : ($t['ahead'] < self::MONTH ? 1 : 2);
                if ($its === $band && $t['festival'] === $festival && ! $t['odd'] && $t['expected'] >= max(1, $worth)) {
                    $ratios[] = $t['real'] / $t['expected'];
                }
            }
            // Too few to go by: say it is anybody's guess.
            if (count($ratios) < 20) {
                return $festival ? [0.5, 1.6] : [0.75, 1.3];
            }
            sort($ratios);

            return [$ratios[(int) floor(self::LOW * (count($ratios) - 1))], $ratios[(int) ceil(self::HIGH * (count($ratios) - 1))]];
        })();
    }
}

<?php

namespace Tests\Unit;

use App\Services\Dms\Forecast\FestivalCalendar;
use App\Services\Dms\Forecast\ForecastTest;
use App\Services\Dms\Forecast\ParcelForecaster;
use PHPUnit\Framework\TestCase;

/** The prediction itself, on made-up parcels whose rules are known. */
class ParcelForecasterTest extends TestCase
{
    /** Sunday to Saturday. */
    private const WEEK = [130, 100, 110, 100, 110, 100, 20];

    private function calendar(array $festivals = [], array $oneOff = []): FestivalCalendar
    {
        return new FestivalCalendar(['known_until' => '2027-04-13', 'festivals' => $festivals, 'one_off' => $oneOff]);
    }

    private function dashain(): array
    {
        return ['dashain' => ['name' => 'Dashain', 'day_name' => 'Bijaya Dashami', 'before' => 10, 'after' => 3, 'moves' => true, 'days' => [
            '2024-10-12' => 'Ashwin 26, 2081', '2025-10-02' => 'Ashwin 16, 2082', '2026-10-21' => 'Kartik 4, 2083',
        ]]];
    }

    /** @param callable(string, float): float|null $also */
    private function parcels(string $from, string $to, ?callable $also = null): array
    {
        $counts = [];
        for ($d = $from; $d <= $to; $d = FestivalCalendar::add($d, 1)) {
            $n = (float) self::WEEK[FestivalCalendar::weekday($d)];
            $counts[$d] = (int) round($also ? $also($d, $n) : $n);
        }

        return $counts;
    }

    public function test_an_ordinary_week_comes_round_again(): void
    {
        $ahead = (new ParcelForecaster($this->parcels('2026-06-01', '2026-11-30'), $this->calendar()))->from('2026-12-01', 14);

        $this->assertCount(14, $ahead);
        foreach ($ahead as $f) {
            $this->assertEqualsWithDelta(self::WEEK[FestivalCalendar::weekday($f['day'])], $f['expected'], 1.5, $f['day']);
            $this->assertNull($f['festival']);
        }
    }

    public function test_it_follows_a_level_that_moved(): void
    {
        $counts = $this->parcels('2026-06-01', '2026-11-30', fn ($d, $n) => $d >= '2026-10-20' ? $n * 1.5 : $n);

        $sunday = (new ParcelForecaster($counts, $this->calendar()))->from('2026-12-06', 1)[0];

        $this->assertEqualsWithDelta(195, $sunday['expected'], 12);
    }

    public function test_a_festival_does_what_it_did_in_earlier_years_whatever_the_date(): void
    {
        $calendar = $this->calendar($this->dashain());
        $rush = function (string $d, float $n): float {
            foreach (['2024-10-12', '2025-10-02'] as $dashami) {
                $o = FestivalCalendar::daysBetween($dashami, $d);
                $n = match (true) {
                    $o >= -10 && $o <= -5 => $n * 1.6,
                    $o > -5 && $o <= 3 => 0,
                    default => $n,
                };
            }

            return $n;
        };
        $ahead = array_column((new ParcelForecaster($this->parcels('2024-01-01', '2026-10-10', $rush), $calendar))->from('2026-10-11', 20), null, 'day');

        // Eight days before Dashami, a Tuesday, and the day itself.
        $this->assertEqualsWithDelta(176, $ahead['2026-10-13']['expected'], 10);
        $this->assertSame(['dashain', 2], [$ahead['2026-10-13']['festival'], $ahead['2026-10-13']['years']]);
        $this->assertEqualsWithDelta(0, $ahead['2026-10-21']['expected'], 0.5);
        // Past its reach, an ordinary day again.
        $this->assertEqualsWithDelta(130, $ahead['2026-10-25']['expected'], 6);
        $this->assertSame([['name' => 'Dashain (Bijaya Dashami)', 'nepali' => 'Kartik 4, 2083']], $calendar->on('2026-10-21'));
    }

    private function holi(int|float $share, string $day = '2026-03-02', array $more = [], array $oneOff = []): float
    {
        $holi = ['holi' => ['name' => 'Holi', 'before' => 0, 'after' => 0, 'days' => [$day => 'Falgun 18, 2082', '2027-03-21' => 'Chaitra 7, 2083']]];
        $counts = $this->parcels('2025-10-01', '2027-03-14', fn ($d, $n) => $d === $day ? $n * $share : $n);

        return array_column((new ParcelForecaster($counts, $this->calendar($holi + $more, $oneOff)))->from('2027-03-15', 10), null, 'day')['2027-03-21']['expected'];
    }

    public function test_a_small_festival_seen_once_is_only_half_believed(): void
    {
        $this->assertEqualsWithDelta(130 * 0.8, $this->holi(0.5), 3);
    }

    public function test_a_working_day_everyone_was_off_is_off_again(): void
    {
        $this->assertEqualsWithDelta(0, $this->holi(0), 0.5);
        // A quiet Saturday is no proof of it.
        $this->assertGreaterThan(100, $this->holi(0, '2026-02-28'));
    }

    public function test_a_day_something_else_changed_teaches_nothing(): void
    {
        $this->assertEqualsWithDelta(130, $this->holi(0.2, oneOff: ['2026-03-02' => 'Curfew']), 3);
        $dashain = ['dashain' => ['days' => ['2026-03-07' => 'Falgun 23, 2082']] + $this->dashain()['dashain']];
        $this->assertEqualsWithDelta(130, $this->holi(1.8, more: $dashain), 3);
    }

    public function test_a_day_that_was_not_read_is_not_a_quiet_day(): void
    {
        $counts = $this->parcels('2026-06-01', '2026-11-30');
        foreach (['2026-11-15', '2026-11-22', '2026-11-23', '2026-11-29'] as $gap) {
            unset($counts[$gap]);
        }

        $this->assertEqualsWithDelta(130, (new ParcelForecaster($counts, $this->calendar()))->from('2026-12-06', 1)[0]['expected'], 2);
    }

    public function test_too_few_days_give_no_answer(): void
    {
        $this->assertSame([], (new ParcelForecaster($this->parcels('2026-11-25', '2026-11-30'), $this->calendar()))->from('2026-12-01', 5));
    }

    public function test_the_test_of_the_past_never_sees_what_came_later(): void
    {
        $calendar = $this->calendar();
        $steady = $this->parcels('2026-01-01', '2026-11-30');
        $jump = $this->parcels('2026-01-01', '2026-11-30', fn ($d, $n) => $d >= '2026-11-24' ? $n * 5 : $n);

        $this->assertLessThan(0.03, ForecastTest::run($steady, $calendar, '2026-12-01', 8, 14)->score(0, 6)['miss']);
        // Asked on 24 November, it cannot know of the jump that day.
        $tries = array_column(array_filter(ForecastTest::run($jump, $calendar, '2026-12-01', 1, 7)->tries, fn ($t) => $t['ahead'] === 5), null, 'day');
        $this->assertEqualsWithDelta(130, $tries['2026-11-29']['expected'], 3);
        $this->assertSame(650, $tries['2026-11-29']['real']);
    }

    public function test_the_calendar_in_the_app_is_whole(): void
    {
        $config = require __DIR__.'/../../config/nepali_festivals.php';
        foreach ($config['festivals'] as $key => $f) {
            $this->assertNotEmpty($f['days'], $key);
            $last = '';
            foreach ($f['days'] as $day => $nepali) {
                $this->assertSame($day, date('Y-m-d', strtotime($day)), $key);
                $this->assertGreaterThan($last, $day, $key);
                // The Nepali year is 56 or 57 ahead, and turns in the middle of April.
                $year = (int) substr($day, 0, 4) + (substr($day, 5) >= '04-13' ? 57 : 56);
                $this->assertStringEndsWith((string) $year, $nepali, "{$key} {$day}");
                $last = $day;
            }
            $this->assertLessThanOrEqual($config['known_until'], $last);
        }
        // Dashami to Laxmi Puja is 18 to 20 days, every year.
        $tihar = array_keys($config['festivals']['tihar']['days']);
        foreach (array_keys($config['festivals']['dashain']['days']) as $i => $dashami) {
            $this->assertContains(FestivalCalendar::daysBetween($dashami, $tihar[$i]), [18, 19, 20]);
        }
    }
}

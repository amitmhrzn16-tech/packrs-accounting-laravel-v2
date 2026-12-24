<?php

namespace App\Services\Dms\Forecast;

use DateTimeImmutable;

/** Which festival a day belongs to, from config/nepali_festivals.php. Pure. */
final class FestivalCalendar
{
    /** @var array<string, array{name: string, day_name?: string, before: int, after: int, moves?: bool, days: array<string, string>}> */
    private readonly array $festivals;

    /** @var array<string, string> */
    private readonly array $oneOff;

    public readonly string $knownUntil;

    /** @param array{known_until: string, festivals: array, one_off: array<string, string>} $config */
    public function __construct(array $config)
    {
        $this->festivals = $config['festivals'];
        $this->oneOff = $config['one_off'];
        $this->knownUntil = $config['known_until'];
    }

    /**
     * Every festival whose reach a day is in, the ones that move weeks first.
     *
     * @return list<array{key: string, offset: int, anchor: string, moves: bool}>
     */
    public function near(string $day): array
    {
        $near = [];
        foreach ($this->festivals as $key => $f) {
            foreach (array_keys($f['days']) as $anchor) {
                $offset = self::daysBetween($anchor, $day);
                if ($offset >= -$f['before'] && $offset <= $f['after']) {
                    $near[] = ['key' => $key, 'offset' => $offset, 'anchor' => $anchor, 'moves' => $f['moves'] ?? false];
                }
            }
        }
        usort($near, fn ($a, $b) => [$b['moves'], abs($a['offset'])] <=> [$a['moves'], abs($b['offset'])]);

        return $near;
    }

    /** A day that says what the business does when nothing is going on. */
    public function isPlain(string $day): bool
    {
        if (isset($this->oneOff[$day])) {
            return false;
        }
        foreach ($this->near($day) as $f) {
            if ($f['moves'] || $f['offset'] === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a past day shows what a festival does: not on a day something
     * else shut the city, and for a small one not within Dashain or Tihar.
     */
    public function teaches(string $day, bool $great): bool
    {
        return ! isset($this->oneOff[$day]) && ($great || ! ($this->near($day)[0]['moves'] ?? false));
    }

    /** @return list<string> the days a festival fell on before this one, the newest first */
    public function earlier(string $key, string $before): array
    {
        $days = array_values(array_filter(array_keys($this->festivals[$key]['days']), fn ($d) => $d < $before));
        rsort($days);

        return $days;
    }

    /** The first day a festival can change, for one of its anchors. */
    public function opens(string $key, string $anchor): string
    {
        return self::add($anchor, -$this->festivals[$key]['before']);
    }

    /** What falls on the day itself, with its Nepali date. @return list<array{name: string, nepali: string}> */
    public function on(string $day): array
    {
        $on = [];
        foreach ($this->festivals as $f) {
            if (isset($f['days'][$day])) {
                $on[] = ['name' => isset($f['day_name']) ? "{$f['name']} ({$f['day_name']})" : $f['name'], 'nepali' => $f['days'][$day]];
            }
        }

        return $on;
    }

    public function name(string $key): string
    {
        return $this->festivals[$key]['name'];
    }

    public static function add(string $day, int $days): string
    {
        return (new DateTimeImmutable($day.' UTC'))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    public static function daysBetween(string $from, string $to): int
    {
        return intdiv(strtotime($to.' UTC') - strtotime($from.' UTC'), 86400);
    }

    /** 0 is Sunday. */
    public static function weekday(string $day): int
    {
        return (int) gmdate('w', strtotime($day.' UTC'));
    }
}

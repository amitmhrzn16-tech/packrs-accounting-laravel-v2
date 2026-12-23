<?php

namespace App\Services\Dms\Sorting;

/**
 * Which area an address belongs to, from where parcels really went before.
 *
 * Built from counts of the place words in delivered parcels, area by area. An
 * address scores each area by how strongly its words point there. Nothing is
 * asked of a paid service, and the answer always comes with the words and
 * counts behind it. When the evidence is thin or split, the answer is that a
 * person should look: a wrong rider costs a day, a question costs a minute.
 *
 * Pure: it is handed the counts, so it can be tested without a database.
 */
final class AreaMatcher
{
    /** A sureness below this goes to a person. */
    public const SURE = 0.70;

    /** How many parcels' worth of "could be anywhere" each word starts with. */
    private const DOUBT = 2.0;

    /** Parcels with a word before the word is taken at its own count. */
    private const ENOUGH = 3;

    /**
     * How far each word is believed. Set by trying values on December's
     * parcels: at 1.15 about 3 in 4 are placed, and 9 in 10 of those rightly.
     */
    private const BELIEF = 1.15;

    /** The skeleton repeats what the word said, less exactly. */
    private const SKELETON_WEIGHT = 0.5;

    /** @var array<string, float> area => parcels counted */
    private array $areaTotals = [];

    private float $total = 0;

    /** @param array<string, array<string, float>> $counts feature => area => parcels */
    public function __construct(private readonly array $counts, array $areaTotals)
    {
        foreach ($areaTotals as $area => $n) {
            if ($n > 0) {
                $this->areaTotals[(string) $area] = (float) $n;
                $this->total += $n;
            }
        }
    }

    /**
     * @param  iterable<array{area: string, address: string, weight?: float}>  $deliveries
     */
    public static function learn(iterable $deliveries): self
    {
        $counts = $totals = [];
        foreach ($deliveries as $d) {
            $weight = (float) ($d['weight'] ?? 1.0);
            $totals[$d['area']] = ($totals[$d['area']] ?? 0) + $weight;
            foreach (PlaceWords::features($d['address']) as $feature => $_) {
                $counts[$feature][$d['area']] = ($counts[$feature][$d['area']] ?? 0) + $weight;
            }
        }

        return new self($counts, $totals);
    }

    /** @param list<string>|null $only areas to choose between, or every area */
    public function match(string $address, ?array $only = null): AreaMatch
    {
        $areas = array_map('strval', array_keys($this->areaTotals));
        if ($only !== null) {
            $areas = array_values(array_intersect($areas, $only));
        }
        if ($areas === []) {
            return new AreaMatch(null, 0.0, [], null, 0, 0);
        }

        $scores = [];
        foreach ($areas as $area) {
            $scores[$area] = log($this->prior($area));
        }

        $known = $spokenFor = [];
        foreach (PlaceWords::features($address) as $feature => $said) {
            $seen = $this->counts[$feature] ?? null;
            // The skeleton is only asked when the word itself is new to us.
            if ($seen === null || isset($spokenFor[$said])) {
                continue;
            }
            if (array_sum($seen) >= self::ENOUGH) {
                $spokenFor[$said] = true;
            }
            $n = array_sum($seen);
            $weight = self::BELIEF * ($feature[0] === 's' ? self::SKELETON_WEIGHT : 1.0);
            foreach ($areas as $area) {
                $prior = $this->prior($area);
                $share = (($seen[$area] ?? 0) + self::DOUBT * $prior) / ($n + self::DOUBT);
                $scores[$area] += $weight * log($share / $prior);
            }
            $known[$feature] = ['said' => $said, 'seen' => $seen, 'n' => $n];
        }

        if ($known === []) {
            return new AreaMatch(null, 0.0, [], null, 0, 0);
        }

        arsort($scores);
        $max = reset($scores);
        $sum = 0.0;
        foreach ($scores as $score) {
            $sum += exp($score - $max);
        }
        $shares = array_map(fn ($s) => exp($s - $max) / $sum, $scores);
        $best = (string) array_key_first($shares);

        [$said, $here, $of] = $this->reason($known, $best);
        $seenIn = [];
        foreach ($known as $k) {
            $seenIn += array_filter($k['seen']);
        }

        return new AreaMatch($best, $shares[$best], $shares, $said, $here, $of, array_map('strval', array_keys($seenIn)));
    }

    /** The words that spoke loudest for this area, with the count behind them. */
    private function reason(array $known, string $area): array
    {
        $top = null;
        $why = [null, 0, 0];
        foreach ($known as $feature => $k) {
            $here = $k['seen'][$area] ?? 0;
            if ($here <= 0) {
                continue;
            }
            $pull = ($here / ($k['n'] + 2)) * ($feature[0] === 's' ? 0.8 : 1.0) * log(1 + $here);
            if ($top === null || $pull > $top) {
                $top = $pull;
                $why = [$k['said'], (int) round($here), (int) round($k['n'])];
            }
        }

        return $why;
    }

    private function prior(string $area): float
    {
        return $this->areaTotals[$area] / $this->total;
    }
}

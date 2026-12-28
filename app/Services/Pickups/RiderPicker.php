<?php

namespace App\Services\Pickups;

/**
 * Which rider goes to a vendor today, and why, in this order:
 *
 *   the vendor's own rider, the vendor's backup, the area's rider, the area's
 *   backup, whoever delivers the area, whoever delivers the areas that cover
 *   it, and a relief rider.
 *
 * The first who is in. When several stand on one step, the one with the fewest
 * pickups so far. When nobody is left, a person picks.
 */
final class RiderPicker
{
    /**
     * @param  array<string, string>  $names  active riders, id => name
     * @param  array<string, true>  $away  riders who are not in on the day
     * @param  list<string>  $relief
     * @param  array<string, int>  $load  pickups each rider has on the day
     */
    public function __construct(
        private readonly array $names,
        private readonly array $away,
        private readonly array $relief,
        private array $load = [],
    ) {}

    /**
     * @param  array{rider: ?string, backup: ?string}  $vendor
     * @param  array{name: string, rider: ?string, backup: ?string, delivers: list<string>, covers: list<string>}|null  $area
     * @return array{rider: ?string, why: string}
     */
    public function pick(array $vendor, ?array $area): array
    {
        $steps = [
            [[$vendor['rider']], 'Usual rider for this vendor'],
            [[$vendor['backup']], 'Backup for this vendor'],
        ];
        if ($area !== null) {
            array_push($steps,
                [[$area['rider']], "Pickup rider for {$area['name']}"],
                [[$area['backup']], "Backup for {$area['name']}"],
                [$area['delivers'], "Delivers in {$area['name']}"],
                [$area['covers'], "Covers {$area['name']}"],
            );
        }
        $steps[] = [$this->relief, 'Relief rider'];

        $missed = [];
        foreach ($steps as [$riders, $why]) {
            $riders = array_values(array_filter($riders, fn ($id) => $id !== null && isset($this->names[$id])));
            $in = array_values(array_filter($riders, fn ($id) => ! isset($this->away[$id])));
            foreach (array_diff($riders, $in) as $id) {
                $missed[$id] = $this->names[$id];
            }
            if ($in === []) {
                continue;
            }
            usort($in, fn ($a, $b) => [$this->load[$a] ?? 0, $this->names[$a]] <=> [$this->load[$b] ?? 0, $this->names[$b]]);
            $this->load[$in[0]] = ($this->load[$in[0]] ?? 0) + 1;

            return ['rider' => $in[0], 'why' => $why.$this->because($missed)];
        }

        return ['rider' => null, 'why' => $missed === [] ? 'No rider is set for this vendor or its area' : 'Nobody is left'.$this->because($missed)];
    }

    /** @param array<string, string> $missed */
    private function because(array $missed): string
    {
        $names = array_values($missed);
        $last = array_pop($names);

        return match (count($missed)) {
            0 => '',
            1 => ", because {$last} is away",
            default => ', because '.implode(', ', $names)." and {$last} are away",
        };
    }
}

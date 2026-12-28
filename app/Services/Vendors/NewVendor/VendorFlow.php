<?php

namespace App\Services\Vendors\NewVendor;

/**
 * Takes one vendor from "typed in marketing" to "in accounting and in the DMS".
 *
 * What keeps a vendor from being made twice:
 *   - the same 10-digit mobile is the same vendor, in all three systems
 *   - both places are looked at again right before anything is sent
 *   - a step is kept as "sending" before the request goes out. If no answer
 *     comes, the place is looked at; not found there means a person looks, and
 *     nothing is sent a second time by itself
 *
 * A step that is done stays done: when the DMS fails, accounting is not undone
 * and not repeated, and only the DMS step is tried again.
 */
final class VendorFlow
{
    public const OFF = 'off';

    public const PRACTICE = 'practice';

    public const LIVE = 'live';

    private const TRIES = 4;

    /** @param array<string, Place> $places in the order they are done
     *  @param callable(array): void $save keeps the request, called before and after every step */
    public function __construct(private readonly array $places, private $save, private readonly string $mode = self::PRACTICE) {}

    /**
     * Whether a vendor is there already. Changes nothing.
     *
     * @return array{wrong: array<string, string>, same: array<string, list<array>>, close: array<string, list<array>>, unchecked: array<string, string>}
     */
    public function look(NewVendor $v): array
    {
        $seen = ['wrong' => $v->problems(), 'same' => [], 'close' => [], 'unchecked' => []];
        if (($key = $v->key()) === null) {
            return $seen;
        }
        foreach ($this->places as $name => $place) {
            try {
                $seen['same'][$name] = $place->withPhone($key);
                $seen['close'][$name] = array_values(array_filter($place->like($v), fn ($x) => $x['phone'] !== $key));
            } catch (NotReached|SaidNo $e) {
                $seen['unchecked'][$name] = $e->getMessage();
            }
        }

        return $seen;
    }

    /** Does what is left. Safe to call again and again. */
    public function work(array $r): array
    {
        if ($this->mode === self::OFF || ! in_array($r['state'], ['approved', 'trying again'], true)) {
            return $r;
        }
        $v = NewVendor::from($r['vendor']);
        foreach ($this->places as $name => $place) {
            if (in_array($r['steps'][$name]['state'], ['made', 'linked', 'would make', 'would link'], true)) {
                continue;
            }
            $r = $this->step($r, $name, $place, $v);
            if (! in_array($r['steps'][$name]['state'], ['made', 'linked', 'would make', 'would link'], true)) {
                $r['state'] = in_array($r['steps'][$name]['state'], ['try again', 'sending'], true) ? 'trying again' : 'needs a person';
                ($this->save)($r);

                return $r;
            }
        }
        $r['state'] = $this->mode === self::PRACTICE ? 'practised' : 'done';
        ($this->save)($r);

        return $r;
    }

    private function step(array $r, string $name, Place $place, NewVendor $v): array
    {
        $s = &$r['steps'][$name];
        $sent = $s['state'] === 'sending';
        try {
            $found = $place->withPhone($v->key());
            if (count($found) > 1) {
                return $this->person($r, $name, 'This number is on '.count($found).' vendors there.');
            }
            if ($found !== []) {
                return $this->finished($r, $name, $this->mode === self::PRACTICE ? 'would link' : ($sent ? 'made' : 'linked'),
                    $found[0]['ref'], $sent ? '' : "Already there as {$found[0]['name']}.");
            }
            if ($sent) {
                return $this->person($r, $name, 'It was sent once and is not in the list. Look there before it is sent again.');
            }
            if ($this->mode !== self::LIVE) {
                return $this->finished($r, $name, 'would make', null, '');
            }

            // Kept before the request goes out, so a crash in between can't lead to a second one.
            $s['state'] = 'sending';
            ($this->save)($r);
            $sent = true;
            try {
                $place->add($v);
            } catch (NotReached $e) {
                $sent = false;
                throw $e;
            }

            $ref = $place->withPhone($v->key())[0]['ref'] ?? null;

            return $ref !== null ? $this->finished($r, $name, 'made', $ref, '')
                : $this->person($r, $name, 'It said yes, but the vendor is not in the list.');
        } catch (SaidNo $e) {
            return $this->person($r, $name, $e->getMessage());
        } catch (NoAnswer|NotReached $e) {
            // Once sent it stays "sending", and the next turn looks at the list first.
            $s['state'] = $sent ? 'sending' : 'try again';
            $s['note'] = $e->getMessage();

            return ++$s['tries'] >= self::TRIES ? $this->person($r, $name, $e->getMessage().' Tried '.self::TRIES.' times.') : $r;
        }
    }

    private function finished(array $r, string $name, string $state, ?string $ref, string $note): array
    {
        $r['steps'][$name] = ['state' => $state, 'ref' => $ref, 'tries' => $r['steps'][$name]['tries'], 'note' => $note];
        ($this->save)($r);

        return $r;
    }

    private function person(array $r, string $name, string $why): array
    {
        $r['steps'][$name]['state'] = 'needs a person';
        $r['steps'][$name]['note'] = $why;

        return $r;
    }
}

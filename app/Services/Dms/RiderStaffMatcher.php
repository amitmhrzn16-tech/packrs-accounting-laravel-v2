<?php

namespace App\Services\Dms;

/**
 * Which staff member a DMS rider name means.
 *
 * The DMS and the staff list spell riders differently: the panel has
 * "aashish magar", "Tej Saud" and "rai prabin" where the staff list has
 * "aashish susling magar", "tej bahadur saud" and "prabin rai". An exact
 * match found almost none of them, so their parcels sat against no one.
 *
 * In order, stopping at the first step that finds anyone:
 *   1. a link somebody set by hand on the Rider COD check page;
 *   2. the same name, ignoring case and spacing;
 *   3. the same words in any order, allowing one typo in a long word;
 *   4. every word of the DMS name in the staff name, where the staff name has
 *      more (a middle name), allowing the same typo.
 * More than one person at a step is no answer: the rider is flagged for a
 * person to link, never given to a guess. Active staff are tried before
 * those who have left, and riders before office staff.
 *
 * Pure: it is handed the staff and links, so it can be tested without a
 * database and used for a whole sync with one load.
 */
final class RiderStaffMatcher
{
    public const HOW_LINKED = 'linked';

    public const HOW_EXACT = 'exact';

    public const HOW_SAME_WORDS = 'same_words';

    public const HOW_MORE_WORDS = 'more_words';

    /**
     * @param  list<array{id: string, name: string, is_active: bool, is_rider: bool}>  $staff
     * @param  array<string, string>  $links  rider key => staff id
     */
    public function __construct(private readonly array $staff, private readonly array $links = []) {}

    public static function forCompany(string $companyId): self
    {
        $staff = \App\Models\Staff::where('company_id', $companyId)
            ->get(['id', 'name', 'position', 'is_active'])
            ->map(fn ($s) => [
                'id' => (string) $s->id,
                'name' => (string) $s->name,
                'is_active' => (bool) $s->is_active,
                'is_rider' => mb_strtolower(trim((string) $s->position)) === 'rider',
            ])
            ->all();

        $links = \App\Models\DmsRiderLink::where('company_id', $companyId)
            ->pluck('staff_id', 'rider_key')
            ->map(fn ($id) => (string) $id)
            ->all();

        return new self($staff, $links);
    }

    public static function key(?string $name): string
    {
        return DmsRiderAssignmentSyncService::riderKey(VendorName::withoutBranch($name));
    }

    /** The staff id, or null when nobody or more than one person fits. */
    public function staffIdFor(?string $riderName): ?string
    {
        return $this->match($riderName)['staff_id'];
    }

    /**
     * @return array{staff_id: ?string, how: ?string, candidates: list<array{id: string, name: string}>}
     */
    public function match(?string $riderName): array
    {
        $key = self::key($riderName);
        $none = ['staff_id' => null, 'how' => null, 'candidates' => []];

        if ($key === '') {
            return $none;
        }

        if (isset($this->links[$key])) {
            return ['staff_id' => $this->links[$key], 'how' => self::HOW_LINKED, 'candidates' => []];
        }

        $words = self::words($key);

        $steps = [
            self::HOW_EXACT => fn (array $s) => DmsRiderAssignmentSyncService::riderKey($s['name']) === $key,
            self::HOW_SAME_WORDS => fn (array $s) => self::sameWords($words, self::words($s['name'])),
            self::HOW_MORE_WORDS => fn (array $s) => count($words) >= 2
                && self::containsWords(self::words($s['name']), $words),
        ];

        foreach ($steps as $how => $fits) {
            foreach ([true, false] as $active) {
                $found = array_values(array_filter(
                    $this->staff,
                    fn (array $s) => $s['is_active'] === $active && $fits($s),
                ));

                if ($found === []) {
                    continue;
                }

                $riders = array_values(array_filter($found, fn (array $s) => $s['is_rider']));
                $pick = count($found) === 1 ? $found : (count($riders) === 1 ? $riders : []);

                if ($pick !== []) {
                    return ['staff_id' => $pick[0]['id'], 'how' => $how, 'candidates' => []];
                }

                return [
                    'staff_id' => null,
                    'how' => null,
                    'candidates' => array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name']], $found),
                ];
            }
        }

        return $none;
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        return array_values(array_filter(
            preg_split('/[^\p{L}]+/u', mb_strtolower($name)) ?: [],
            fn ($w) => $w !== '',
        ));
    }

    /**
     * One typo in a word of six letters or more. Shorter words must be the
     * same, or "suman" would be "sujan".
     */
    private static function wordFits(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        return max(mb_strlen($a), mb_strlen($b)) >= 6 && VendorName::distance($a, $b) <= 1;
    }

    /** @param list<string> $a @param list<string> $b */
    private static function sameWords(array $a, array $b): bool
    {
        return count($a) === count($b) && self::containsWords($b, $a);
    }

    /**
     * Every word of $needles fits a different word of $hay.
     *
     * @param  list<string>  $hay
     * @param  list<string>  $needles
     */
    private static function containsWords(array $hay, array $needles): bool
    {
        if (count($needles) > count($hay)) {
            return false;
        }

        foreach ($needles as $needle) {
            $at = null;
            foreach ($hay as $i => $word) {
                if (self::wordFits($needle, $word)) {
                    $at = $i;
                    break;
                }
            }

            if ($at === null) {
                return false;
            }

            unset($hay[$at]);
        }

        return true;
    }
}

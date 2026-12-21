<?php

namespace Tests\Unit;

use App\Services\Dms\RiderStaffMatcher;
use PHPUnit\Framework\TestCase;

/**
 * DMS rider names against the staff list, with spellings taken from the live
 * panel and the staff list on 21 Dec 2026.
 */
class RiderStaffMatcherTest extends TestCase
{
    private function matcher(array $links = []): RiderStaffMatcher
    {
        $staff = [];
        $i = 0;
        foreach ([
            ['aashish susling magar', true], ['tej bahadur saud', true], ['prabin rai', false],
            ['prabin thapa magar', true], ['mingma lama', true], ['nabraj mahatara', true],
            ['Dil bahadur dyali', true], ['sujan bishwokarma', true], ['sujan gurung', true],
            ['dipak rai', true], ['Dipak rai', true], ['Santosh Sirmal', true],
            ['roshan magarati', true],
        ] as [$name, $rider]) {
            $staff[] = ['id' => 's'.++$i, 'name' => $name, 'is_active' => true, 'is_rider' => $rider];
        }
        $staff[] = ['id' => 'old', 'name' => 'raj ale', 'is_active' => false, 'is_rider' => true];
        $staff[] = ['id' => 'new', 'name' => 'raj ale', 'is_active' => true, 'is_rider' => true];

        return new RiderStaffMatcher($staff, $links);
    }

    private function staffName(?string $id): ?string
    {
        return [
            's1' => 'aashish susling magar', 's2' => 'tej bahadur saud', 's3' => 'prabin rai',
            's4' => 'prabin thapa magar', 's5' => 'mingma lama', 's6' => 'nabraj mahatara',
            's7' => 'Dil bahadur dyali', 's8' => 'sujan bishwokarma', 's9' => 'sujan gurung',
            's12' => 'Santosh Sirmal', 's13' => 'roshan magarati', 'new' => 'raj ale (active)',
        ][$id] ?? $id;
    }

    public function test_spellings_from_the_panel_find_their_staff(): void
    {
        $m = $this->matcher();

        foreach ([
            'santosh  sirmal' => 'Santosh Sirmal',
            'aashish magar  (Head Office)' => 'aashish susling magar',
            'Tej Saud' => 'tej bahadur saud',
            'rai prabin' => 'prabin rai',
            'Prabin magar' => 'prabin thapa magar',
            'Mingmar Lama' => 'mingma lama',
            'navraj  mahatara' => 'nabraj mahatara',
            'Dil diyali' => 'Dil bahadur dyali',
            'Sujan Bishwakarma' => 'sujan bishwokarma',
        ] as $dms => $expected) {
            $this->assertSame($expected, $this->staffName($m->staffIdFor($dms)), $dms);
        }
    }

    public function test_a_short_word_must_be_spelt_the_same(): void
    {
        // "suman" is one letter from "sujan", and a different person.
        $this->assertNull($this->matcher()->staffIdFor('Suman Bishwokarma'));
    }

    public function test_two_people_with_the_name_are_left_for_a_person_to_pick(): void
    {
        $match = $this->matcher()->match('dipak  rai');

        $this->assertNull($match['staff_id']);
        $this->assertCount(2, $match['candidates']);
    }

    public function test_a_link_set_by_hand_wins(): void
    {
        $m = $this->matcher(['dipak rai' => 's10', 'mangranti roshan' => 's13']);

        $this->assertSame('s10', $m->staffIdFor('dipak rai'));
        $this->assertSame('roshan magarati', $this->staffName($m->staffIdFor('Mangranti Roshan')));
        $this->assertSame(RiderStaffMatcher::HOW_LINKED, $m->match('Mangranti Roshan')['how']);
    }

    public function test_someone_still_working_is_chosen_over_someone_who_left(): void
    {
        $this->assertSame('new', $this->matcher()->staffIdFor('raj ale'));
    }

    public function test_a_name_nobody_has_matches_no_one(): void
    {
        $this->assertNull($this->matcher()->staffIdFor('pathao riders'));
        $this->assertNull($this->matcher()->staffIdFor('Nima sherpa'));
    }
}

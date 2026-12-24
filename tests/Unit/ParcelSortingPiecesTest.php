<?php

namespace Tests\Unit;

use App\Services\Dms\Sorting\AreaHistory;
use App\Services\Dms\Sorting\AreaMatcher;
use App\Services\Dms\Sorting\LoadPlanner;
use App\Services\Dms\Sorting\PlaceFinder;
use App\Services\Dms\Sorting\PlaceWords;
use PHPUnit\Framework\TestCase;

/** The parts of parcel sorting that need no database: spelling, matching, planning. */
class ParcelSortingPiecesTest extends TestCase
{
    /** @return list<array{area: string, address: string}> */
    private function past(): array
    {
        $past = [];
        foreach ([
            'bhaktapur' => ['suryabinayak', 'suryabinayak bhaktapur', 'balkot', 'naya thimi', 'bhaktapur'],
            'swoyambhu' => ['swoyambhu', 'banasthali', 'sitapaila', 'raniban banasthali', 'thulo bharyang'],
            'imadol' => ['imadol', 'gwarko', 'imadol lalitpur', 'tikathali', 'lubhu lalitpur'],
        ] as $area => $addresses) {
            foreach ($addresses as $address) {
                for ($i = 0; $i < 6; $i++) {
                    $past[] = ['area' => $area, 'address' => $address];
                }
            }
        }

        return $past;
    }

    public function test_one_place_spelled_many_ways_is_one_place(): void
    {
        $skeleton = fn (string $a) => array_values(array_filter(
            array_keys(PlaceWords::features($a)), fn ($f) => str_starts_with($f, 's:')));

        foreach (['swyambhu', 'soyambhu', 'swayambhu'] as $spelling) {
            $this->assertSame($skeleton('swoyambhu'), $skeleton($spelling), $spelling);
        }
        $this->assertArrayHasKey('w:nayatimi', PlaceWords::features('naya thimi'));
        $this->assertArrayHasKey('w:nayatimi', PlaceWords::features('NAYATHIMI'));
        // How to deliver, a phone number and "near" are not places.
        $this->assertSame(['balkot'], PlaceWords::words('near Balkot, deli today 9800000000'));
    }

    public function test_a_known_place_goes_to_its_area_with_the_count_behind_it(): void
    {
        $match = AreaMatcher::learn($this->past())->match('Suryabinayak, near the temple');

        $this->assertSame('bhaktapur', $match->area);
        $this->assertTrue($match->isSure());
        $this->assertSame('suryabinayak: 12 of 12 recent parcels went to this area', $match->reason());
    }

    public function test_a_misspelled_place_is_still_found(): void
    {
        $match = AreaMatcher::learn($this->past())->match('bansthali kharibot');

        $this->assertSame('swoyambhu', $match->area);
    }

    public function test_an_address_with_no_known_place_goes_to_a_person(): void
    {
        $matcher = AreaMatcher::learn($this->past());

        foreach (['ktm', 'xyzzy tower', '', '9800000000'] as $address) {
            $this->assertFalse($matcher->match($address)->isSure(), $address);
        }
        $this->assertFalse((new AreaMatcher([], []))->match('balkot')->isSure());
    }

    public function test_days_spent_covering_do_not_move_the_area(): void
    {
        $past = array_map(fn ($d) => $d + ['day' => '2026-12-01', 'weight' => 1.0], $this->past());
        // Imadol's rider covered Bhaktapur for a day.
        for ($i = 0; $i < 3; $i++) {
            $past[] = ['area' => 'imadol', 'address' => 'suryabinayak bhaktapur', 'day' => '2026-12-02', 'weight' => 1.0];
        }

        $history = AreaHistory::from($past);

        $this->assertSame('bhaktapur', $history->matcher->match('suryabinayak')->area);
        // Nor does it make them neighbours: the two share no place.
        $this->assertArrayNotHasKey('imadol', $history->neighbours['bhaktapur'] ?? []);
    }

    public function test_areas_that_share_a_place_are_neighbours(): void
    {
        $past = array_map(fn ($d) => $d + ['day' => '2026-12-01', 'weight' => 1.0], $this->past());
        for ($i = 0; $i < 6; $i++) {
            $past[] = ['area' => $i % 2 ? 'imadol' : 'bhaktapur', 'address' => 'koteshwor', 'day' => '2026-12-02', 'weight' => 1.0];
        }

        $near = AreaHistory::from($past)->neighbours;

        $this->assertSame('imadol', array_key_first($near['bhaktapur']));
        $this->assertSame('bhaktapur', array_key_first($near['imadol']));
    }

    private function parcel(string $id, ?string $area, array $over = []): array
    {
        return $over + ['id' => $id, 'area' => $area, 'sure' => $area !== null, 'shares' => [],
            'waited' => 0, 'urgent' => false, 'booked' => '2026-12-20'];
    }

    public function test_a_rider_who_is_in_keeps_their_own_parcels(): void
    {
        $plan = LoadPlanner::plan(
            [$this->parcel('1', 'a'), $this->parcel('2', null), $this->parcel('3', 'a')],
            [['id' => 'asha', 'areas' => ['a'], 'room' => 1]], [],
        );

        // Over the limit too: the limit is on covering, not on their own area.
        $this->assertSame(['asha', 'home'], [$plan['1']['rider'], $plan['1']['result']]);
        $this->assertSame('asha', $plan['3']['rider']);
        $this->assertSame([null, 'person'], [$plan['2']['rider'], $plan['2']['result']]);
    }

    public function test_a_leave_is_shared_among_neighbours_until_they_are_full(): void
    {
        $parcels = array_map(fn ($i) => $this->parcel((string) $i, 'gone'), range(1, 9));
        $plan = LoadPlanner::plan($parcels, [
            ['id' => 'near', 'areas' => ['n'], 'room' => 5],
            ['id' => 'nearer', 'areas' => ['m'], 'room' => 2],
            ['id' => 'far', 'areas' => ['f'], 'room' => 50],
        ], ['gone' => ['n' => 0.1, 'm' => 0.2]]);

        $by = array_count_values(array_map(fn ($p) => $p['rider'] ?? 'waits', $plan));
        // Far has never been there, so it is not asked even with room to spare.
        $this->assertSame(['near' => 5, 'nearer' => 2, 'waits' => 2], [
            'near' => $by['near'], 'nearer' => $by['nearer'], 'waits' => $by['waits'],
        ]);
    }

    public function test_two_neighbours_away_fall_to_whoever_is_left(): void
    {
        // a and b cover each other, and both are away.
        $plan = LoadPlanner::plan(
            [$this->parcel('1', 'a'), $this->parcel('2', 'b')],
            [['id' => 'chandra', 'areas' => ['c'], 'room' => 10]],
            ['a' => ['b' => 0.5, 'c' => 0.05], 'b' => ['a' => 0.5]],
        );

        $this->assertSame('chandra', $plan['1']['rider']);
        $this->assertSame([null, 'wait', 'b'], [$plan['2']['rider'], $plan['2']['result'], $plan['2']['from']]);
    }

    public function test_a_relief_rider_takes_the_biggest_empty_area_whole(): void
    {
        $parcels = [];
        foreach (['big' => 6, 'small' => 3] as $area => $n) {
            foreach (range(1, $n) as $i) {
                $parcels[] = $this->parcel("{$area}{$i}", $area);
            }
        }
        $plan = LoadPlanner::plan($parcels, [
            ['id' => 'relief', 'areas' => [], 'room' => 30],
            ['id' => 'near', 'areas' => ['n'], 'room' => 30],
        ], ['big' => ['n' => 0.1], 'small' => ['n' => 0.1]]);

        foreach ($plan as $id => $p) {
            $this->assertSame(str_starts_with($id, 'big') ? 'relief' : 'near', $p['rider'], $id);
            $this->assertSame('cover', $p['result']);
        }
    }

    public function test_the_parcel_that_waited_goes_first_and_does_not_wait_twice(): void
    {
        $plan = LoadPlanner::plan(
            [
                $this->parcel('old', 'gone', ['booked' => '2026-12-01']),
                $this->parcel('urgent', 'gone', ['urgent' => true]),
                $this->parcel('waited', 'gone', ['waited' => 1]),
                $this->parcel('waited-too', 'gone', ['waited' => 1]),
            ],
            [['id' => 'asha', 'areas' => ['a'], 'room' => 1]],
            ['gone' => ['a' => 0.3]],
        );

        $this->assertSame('asha', $plan['waited']['rider']);
        $this->assertSame('asha', $plan['waited-too']['rider']);
        $this->assertSame('wait', $plan['urgent']['result']);
        $this->assertSame('wait', $plan['old']['result']);
    }

    public function test_a_cover_set_by_hand_comes_before_the_ones_read_from_history(): void
    {
        $plan = LoadPlanner::plan(
            array_map(fn ($i) => $this->parcel((string) $i, 'gone'), range(1, 4)),
            [['id' => 'chosen', 'areas' => ['c'], 'room' => 3], ['id' => 'usual', 'areas' => ['u'], 'room' => 9]],
            ['gone' => ['u' => 0.9]],
            ['gone' => ['c']],
        );

        $this->assertSame(['chosen' => 3, 'usual' => 1], array_count_values(array_column($plan, 'rider')));
    }

    public function test_a_rider_with_two_areas_gets_both_and_one_full_load(): void
    {
        $plan = LoadPlanner::plan(
            [$this->parcel('1', 'a'), $this->parcel('2', 'b'), $this->parcel('3', 'gone')],
            [['id' => 'asha', 'areas' => ['a', 'b'], 'room' => 2], ['id' => 'bina', 'areas' => ['c'], 'room' => 2]],
            ['gone' => ['a' => 0.5, 'c' => 0.1]],
        );

        $this->assertSame(['asha', 'asha'], [$plan['1']['rider'], $plan['2']['rider']]);
        // Nearer, but her two areas have filled her day.
        $this->assertSame('bina', $plan['3']['rider']);
    }

    public function test_an_address_is_counted_under_the_nearest_place_it_names(): void
    {
        $finder = new PlaceFinder(['Naya Thimi', 'balkot', 'nakhipot', 'thimi', 'jawalakhel'], ['bhaktapur', 'lalitpur']);

        foreach ([
            'nayathimi, bhaktapur' => 'Naya Thimi', 'thimi, naya' => 'thimi', 'Lalitpur nakhipot' => 'nakhipot',
            'jawlakhel chowk' => 'jawalakhel', 'near temple, Bhaktapur' => 'bhaktapur', 'xyzzy tower' => null,
        ] as $address => $place) {
            $this->assertSame($place, $finder->find($address), $address);
        }
    }
}

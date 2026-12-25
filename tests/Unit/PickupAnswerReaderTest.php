<?php

namespace Tests\Unit;

use App\Services\Pickups\AnswerReader;
use App\Services\Pickups\RiderPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What vendors write, and who goes. Words only: no database. */
class PickupAnswerReaderTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function messages(): array
    {
        $all = [
            // The buttons.
            'Yes, morning' => 'yes m', 'Yes, afternoon' => 'yes a', 'No pickup today' => 'no',
            // Plain ones.
            'No' => 'no', 'YES both' => 'yes ma', 'cha' => 'yes', 'xa' => 'yes', 'chaina' => 'no', 'aaja xaina hai' => 'no', 'aja chhaina hai dai' => 'no',
            '3 ota cha' => 'yes 3', 'yes 5' => 'yes 5', 'Pickup xa 12 ota morning ma' => 'yes m 12', 'No. of parcels 4' => 'yes 4',
            'bihana ra diuso dubai' => 'yes ma', 'diuso matra' => 'yes a', 'छैन' => 'no', 'आज छैन' => 'no', 'छ, ३ वटा' => 'yes 3',
            "we don't have pickup today" => 'no', 'aaja pickup hudaina' => 'no', 'rider pathaunus na' => 'yes',
            // A greeting is not a time, and a time is not a count.
            'Good morning' => 'other', 'Good morning, no pickup today' => 'no', 'good morning, cha' => 'yes', 'pickup 2 baje aaunus' => 'yes',
            // Two halves of the day, two answers.
            'morning chaina, afternoon cha' => 'yes a', 'bihana chaina diuso aaunus' => 'unclear', 'not in the morning' => 'unclear',
            // Not today's answer, or not a plain one.
            'bholi cha' => 'unclear', 'aaja chaina, bholi cha' => 'no', 'ok' => 'unclear', 'hajur' => 'unclear', 'no no yes' => 'unclear',
            'pickup kahile aaucha?' => 'unclear',
            // About something else.
            'mero parcel kaha pugyo' => 'other', 'AB12CD34 kaha pugyo' => 'other', 'cod payment bhayo?' => 'other', 'Thank you' => 'other', '9841000001' => 'other',
        ];

        return array_combine(array_keys($all), array_map(fn ($m, $w) => [(string) $m, $w], array_keys($all), $all));
    }

    #[DataProvider('messages')]
    public function test_it_reads_what_vendors_write(string $message, string $wanted): void
    {
        $r = AnswerReader::read($message);
        $got = trim($r['answer'].' '.implode('', array_map(fn ($s) => $s[0], $r['slots'])).($r['parcels'] === null ? '' : ' '.$r['parcels']));

        $this->assertSame($wanted, str_replace('  ', ' ', $got));
    }

    public function test_the_first_rider_who_is_in_goes(): void
    {
        $names = ['a' => 'Asha', 'b' => 'Bina', 'c' => 'Chandra', 'd' => 'Dev', 'r' => 'Ram'];
        $area = ['name' => 'Imadol', 'rider' => 'c', 'backup' => null, 'delivers' => ['a', 'd'], 'covers' => ['b']];
        $pick = fn (array $away) => (new RiderPicker($names, array_fill_keys($away, true), ['r']))->pick(['rider' => 'a', 'backup' => 'b'], $area);

        $this->assertSame(['rider' => 'a', 'why' => 'Usual rider for this vendor'], $pick([]));
        $this->assertSame(['rider' => 'b', 'why' => 'Backup for this vendor, because Asha is away'], $pick(['a']));
        $this->assertSame(['rider' => 'c', 'why' => 'Pickup rider for Imadol, because Asha and Bina are away'], $pick(['a', 'b']));
        $this->assertSame('d', $pick(['a', 'b', 'c'])['rider']);
        $this->assertSame('Relief rider, because Asha, Bina, Chandra and Dev are away', $pick(['a', 'b', 'c', 'd'])['why']);
        $this->assertNull($pick(['a', 'b', 'c', 'd', 'r'])['rider']);
    }

    public function test_riders_of_one_area_share_its_pickups(): void
    {
        $picker = new RiderPicker(['a' => 'Asha', 'd' => 'Dev'], [], [], ['a' => 1]);
        $area = ['name' => 'Imadol', 'rider' => null, 'backup' => null, 'delivers' => ['a', 'd'], 'covers' => []];
        $nobody = ['rider' => null, 'backup' => null];

        $this->assertSame(['d', 'a', 'd'], [$picker->pick($nobody, $area)['rider'], $picker->pick($nobody, $area)['rider'], $picker->pick($nobody, $area)['rider']]);
    }
}

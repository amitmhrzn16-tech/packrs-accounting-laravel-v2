<?php

namespace Tests\Feature;

use App\Services\Dms\VendorName;
use Tests\TestCase;

/**
 * Two systems name the same shop and neither is wrong.
 *
 * We hold "AMORELLE"; the courier's panel files it as "AMORELLE (Head Office)",
 * because it writes the branch into the name it displays. Compared literally
 * those are different vendors — which is how a connection fetched 62 packages
 * and recognised none of them as its own, reporting a shop's own money as
 * somebody else's.
 */
class DmsVendorNameMatchingTest extends TestCase
{
    public function test_the_couriers_branch_suffix_is_not_part_of_the_name(): void
    {
        $this->assertTrue(VendorName::same('AMORELLE', 'AMORELLE (Head Office)'));
        $this->assertTrue(VendorName::same('Girliyapa', 'girliyapa (Chabahil)'));
        $this->assertSame('amorelle', VendorName::key('AMORELLE (Head Office)'));
    }

    public function test_spacing_and_case_do_not_make_a_different_shop(): void
    {
        $this->assertTrue(VendorName::same('  Sushelle   Fashion ', 'sushelle fashion'));
    }

    /** Only a trailing parenthetical, and only a balanced one. */
    public function test_brackets_that_are_part_of_the_name_survive(): void
    {
        $this->assertSame('threads (nepal) pvt ltd', VendorName::key('Threads (Nepal) Pvt Ltd'));
        $this->assertFalse(VendorName::same('Threads (Nepal) Pvt Ltd', 'Threads Pvt Ltd'));
    }

    /** Two genuinely different shops must not collapse into one. */
    public function test_different_shops_stay_different(): void
    {
        $this->assertFalse(VendorName::same('AMORELLE', 'Shoesmandu'));
        $this->assertFalse(VendorName::same('Zariya Wears', 'Zariya Wears Nepal'));
    }

    /** Nothing matches nothing: an unnamed row is not everybody's. */
    public function test_an_empty_name_matches_nothing(): void
    {
        $this->assertFalse(VendorName::same('', ''));
        $this->assertFalse(VendorName::same(null, 'AMORELLE'));
        $this->assertFalse(VendorName::same('AMORELLE', null));
        // A name that is only a branch has nothing left, and must not match.
        $this->assertFalse(VendorName::same('(Head Office)', '(Chabahil)'));
    }
}

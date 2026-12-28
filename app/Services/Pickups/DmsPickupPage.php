<?php

namespace App\Services\Pickups;

use App\Services\Dms\RiderStaffMatcher;
use App\Services\Dms\VendorName;
use App\Services\Vendors\NewVendor\DmsPanel;
use App\Services\Vendors\NewVendor\NotReached;
use App\Services\Vendors\NewVendor\SaidNo;

/**
 * The DMS's Vendor Pickup pages: "Today's Pickup", where a finished pickup is
 * written down, and "Pickup List", where all of them stay.
 *
 * The first takes today's pickups only, and takes the same one twice. The
 * second shows no way to change or remove a row. So whoever calls add() looks
 * at written() first, and sends nothing it isn't sure of.
 */
class DmsPickupPage extends DmsPanel
{
    private const TODAY = '/dmsadmin/vendor-pickup-list/today';

    private const LIST = '/dmsadmin/vendor-pickup-list';

    /** Without these it is not the form this was written for. */
    private const NEEDED = ['scheduling_id', 'vendor_id', 'time_slot', 'rider_id', 'inside_valley', 'out_of_valley'];

    private const HEADS = ['Date', 'Vendor', 'Slot', 'Picked By (Rider)', 'Inside Valley', 'Out of Valley'];

    private ?\DOMXPath $form = null;

    /** The shop's number in the DMS, or nothing is sent. */
    public function vendor(string $name, ?string $ref): string
    {
        $same = array_filter($this->choices('vendor_id'), fn ($label) => VendorName::same($label, $name));

        return match (true) {
            count($same) === 1 => (string) array_key_first($same),
            isset($same[$ref]) => (string) $ref,
            default => throw new SaidNo($same === [] ? 'The DMS has no vendor with this name.' : 'The DMS has '.count($same).' vendors with this name.'),
        };
    }

    /** The rider's number in the DMS, whose spelling is often another. */
    public function rider(string $staffId, RiderStaffMatcher $staff): string
    {
        // "aashish magar · 98…": the phone is only there to tell two of them apart.
        $same = array_filter($this->choices('rider_id'), fn ($label) => $staff->staffIdFor(preg_split('/\s+·\s+/u', $label)[0]) === $staffId);

        return count($same) === 1 ? (string) array_key_first($same)
            : throw new SaidNo($same === [] ? 'The DMS has no rider who fits this one.' : 'The DMS has '.count($same).' riders who fit this one.');
    }

    /**
     * What the DMS has for a shop on a day.
     *
     * @return list<array{slot: string, rider: string, inside: int, outside: int}>
     */
    public function written(string $vendorId, string $name, string $day): array
    {
        $x = $this->page(self::LIST, ['vendor' => $vendorId, 'from_date' => $day, 'to_date' => $day, 'limit' => 50]);
        $at = array_flip(array_map(fn ($h) => trim($h->textContent), iterator_to_array($x->query('//table//th'))));
        if (array_diff(self::HEADS, array_keys($at)) !== []) {
            throw new NotReached('The DMS answered without its pickup list.');
        }
        $rows = [];
        foreach ($x->query('//table/tbody/tr') as $tr) {
            $c = array_map(fn ($cell) => trim((string) preg_replace('/\s+/u', ' ', $cell->textContent)), iterator_to_array($x->query('td', $tr)));
            // The last row adds them up, and an empty list says so in one wide cell.
            if (! preg_match('/^\d{4}-\d\d-\d\d$/', $c[0] ?? '')) {
                continue;
            }
            if ($c[$at['Date']] !== $day || ! VendorName::same($c[$at['Vendor']], $name)) {
                throw new NotReached('The DMS did not search by vendor and day, so it is not known what is there.');
            }
            $rows[] = ['slot' => mb_strtolower($c[$at['Slot']]), 'rider' => preg_split('/\s+·\s+/u', $c[$at['Picked By (Rider)']])[0],
                'inside' => (int) $c[$at['Inside Valley']], 'outside' => (int) $c[$at['Out of Valley']]];
        }

        return $rows;
    }

    /** Sends the form once. Whether it was taken is settled by looking at the list. */
    public function add(string $day, string $vendorId, string $slot, string $riderId, int $inside, int $outside): void
    {
        // Fetched afresh: the form's token is good for one sending.
        $this->form = null;
        $x = $this->form();
        // The form has no date of its own. It writes the day the DMS thinks it is.
        if (! str_contains($x->document->textContent, $day)) {
            throw new NotReached('The DMS is on another day.');
        }
        $this->form = null;
        $this->send(self::TODAY.'/save', $x, [
            'csrf_test_name' => $this->value($x, 'time_slot', 'csrf_test_name'), 'scheduling_id' => '', 'vendor_id' => $vendorId,
            'time_slot' => $this->pick($x, 'time_slot', $slot), 'rider_id' => $riderId, 'inside_valley' => $inside, 'out_of_valley' => $outside,
        ], 'time_slot', 'pickup');
    }

    private function form(): \DOMXPath
    {
        try {
            return $this->form ??= $this->formWith(self::TODAY, self::NEEDED);
        } catch (SaidNo $e) {
            // Not about one pickup: no page, no form, nothing goes in.
            throw new NotReached($e->getMessage());
        }
    }

    /** @return array<int|string, string> value => label */
    private function choices(string $select): array
    {
        $x = $this->form();
        $all = [];
        foreach ($x->query("//select[@name=\"{$select}\"]/option") as $o) {
            if ($o->getAttribute('value') !== '') {
                $all[$o->getAttribute('value')] = trim((string) preg_replace('/\s+/u', ' ', $o->textContent));
            }
        }

        return $all;
    }
}

<?php

namespace App\Services\Dms\LabelEntry;

use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\VendorName;

/**
 * Which DMS client a WhatsApp group is, told from its labels.
 *
 * The office typed some of a group's labels in already, so the client those
 * parcels were booked under is the group's client. The names alone never decide:
 * "Packers and us" can be any shop. Alike, they need less proof.
 *
 * One client well ahead of the others is sure. Anything closer is only offered,
 * because a customer can buy from two shops in the same days. Pure.
 */
final class GroupMatch
{
    /** Labels needed when the group is called something else than the client. */
    private const WITHOUT_THE_NAME = 3;

    private const OFFERS = 2;

    /** @var array<string, array<string, true>> phone => the clients' names, comparable */
    private array $phones = [];

    /** @var array<string, list<string>> comparable name => DMS ids */
    private array $ids = [];

    /**
     * @param  array<string, string>  $clients  DMS id => name
     * @param  iterable<StatusReportPackage>  $parcels  everybody's, of the last days
     */
    public function __construct(private readonly array $clients, iterable $parcels)
    {
        foreach ($clients as $id => $name) {
            $this->ids[VendorName::key($name)][] = (string) $id;
        }
        foreach ($parcels as $parcel) {
            foreach (SameParcel::phones($parcel) as $phone) {
                $this->phones[$phone][VendorName::key($parcel->vendor)] = true;
            }
        }
    }

    /**
     * @param  list<list<string>>  $labels  each label's phones
     * @return array{sure: bool, offers: list<array{id: string, name: string, why: string}>} the first offer is the sure one
     */
    public function of(string $group, array $labels): array
    {
        $votes = [];
        $counted = [];
        foreach ($labels as $phones) {
            // The same label photographed again says nothing new.
            if ($phones === [] || array_intersect($phones, $counted) !== []) {
                continue;
            }
            array_push($counted, ...$phones);
            $names = array_merge([], ...array_map(fn ($p) => array_keys($this->phones[$p] ?? []), $phones));
            foreach (array_unique($names) as $name) {
                // Array keys that look like numbers come back as numbers.
                if (isset($this->ids[$name])) {
                    $votes[$name] = ($votes[$name] ?? 0) + 1;
                }
            }
        }
        arsort($votes);
        [$first, $second] = [...array_values($votes), 0, 0];
        $top = (string) array_key_first($votes);

        $sure = $first > 0 && count($this->ids[$top]) === 1 && (self::alike($group, $top)
            ? $first >= 2 * $second && $first > $second
            : $first >= self::WITHOUT_THE_NAME && $first >= 4 * $second);

        $offers = [];
        foreach ($votes as $name => $count) {
            foreach ($this->ids[$name] as $id) {
                $offers[] = ['id' => $id, 'name' => $this->clients[$id],
                    'why' => $count === 1 ? 'A label of this group is this client\'s in the DMS' : "{$count} of its labels are this client's in the DMS"];
            }
        }
        // No parcel tells: a client of that name is worth asking about.
        if ($offers === []) {
            foreach ($this->clients as $id => $name) {
                if (self::alike($group, $name)) {
                    $offers[] = ['id' => (string) $id, 'name' => $name, 'why' => 'The names are alike'];
                }
            }
        }

        return ['sure' => $sure, 'offers' => array_slice($offers, 0, self::OFFERS)];
    }

    /** "BRIGHT SHOP X packrs" and "bright shopp" are, "Gift House" and "Gift Corner" aren't. */
    public static function alike(string $group, string $client): bool
    {
        // "Lotus X packrs" and "lotus footwear": the first word is the shop's own.
        $first = fn (string $name) => VendorName::looseKey(preg_split('/[^\p{L}\p{M}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
        if (mb_strlen($first($group)) >= 5 && $first($group) === $first($client)) {
            return true;
        }
        $group = VendorName::looseKey($group);
        $client = VendorName::looseKey($client);
        if (mb_strlen($group) < 5 || mb_strlen($client) < 5) {
            return false;
        }

        return str_contains($group, $client) || str_contains($client, $group)
            || (mb_strlen($client) >= 8 && VendorName::distance($group, $client) <= 2);
    }
}

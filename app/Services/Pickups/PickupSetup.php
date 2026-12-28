<?php

namespace App\Services\Pickups;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\DmsVendorAccount;
use App\Models\PickupVendor;
use App\Models\Staff;
use App\Services\Dms\VendorName;
use Illuminate\Support\Collection;

/**
 * Riders and backups for many vendors at once, pasted from a sheet.
 *
 * A line each: vendor, rider, backup, area. Commas or tabs. An empty cell
 * leaves what is there. A name that fits nobody, or two people, changes nothing
 * and comes back in the list of lines to look at.
 */
final class PickupSetup
{
    public function __construct(private readonly PickupDay $day) {}

    /** @return array{set: int, problems: list<string>} */
    public function paste(Company $company, string $text): array
    {
        $vendors = DmsVendorAccount::where('company_id', $company->id)->where('is_active', true)->get(['id', 'vendor_name']);
        $riders = $this->day->riders($company, $company->now()->toDateString());
        $areas = DeliveryArea::where('company_id', $company->id)->get(['id', 'name']);

        $set = 0;
        $problems = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $i => $line) {
            $cells = array_map('trim', str_getcsv($line, str_contains($line, "\t") ? "\t" : ',', '"', ''));
            [$name, $rider, $backup, $area] = $cells + ['', '', '', ''];
            if ($name === '' || ($i === 0 && preg_match('/^(vendor|shop)( name)?$/i', $name))) {
                continue;
            }

            $vendor = $vendors->filter(fn ($v) => VendorName::same($v->vendor_name, $name));
            $change = [];
            $wrong = $vendor->count() === 1 ? [] : [$vendor->isEmpty() ? 'no vendor with this name' : 'two vendors with this name'];
            foreach (['rider_id' => [$rider, $riders], 'backup_id' => [$backup, $riders], 'area_id' => [$area, $areas]] as $field => [$typed, $all]) {
                if ($typed === '') {
                    continue;
                }
                $found = self::named($typed, $all);
                $found === null ? $wrong[] = "\"{$typed}\" is not one ".($field === 'area_id' ? 'area' : 'rider') : $change[$field] = $found;
            }
            if ($change === [] && $wrong === []) {
                $wrong[] = 'no rider, backup or area';
            }
            if ($wrong !== []) {
                $problems[] = "{$name}: ".implode(', ', $wrong).'.';

                continue;
            }

            $v = $this->day->of((string) $company->id, (string) $vendor->first()->id);
            // A vendor somebody gives a rider is one to ask.
            $v->update($change + ($v->ask === PickupVendor::NEVER ? ['ask' => PickupVendor::ASK] : []));
            $set++;
        }

        return ['set' => $set, 'problems' => array_slice($problems, 0, 100)];
    }

    /** The whole name, or a first name that only one of them has. @param Collection<int, Staff|DeliveryArea> $all */
    private static function named(string $typed, Collection $all): ?string
    {
        $key = fn (string $s) => trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s)));
        $typed = $key($typed);
        $same = $all->filter(fn ($x) => $key((string) $x->name) === $typed);
        if ($same->isEmpty()) {
            $same = $all->filter(fn ($x) => str_starts_with($key((string) $x->name).' ', $typed.' '));
        }

        return $same->count() === 1 ? (string) $same->first()->id : null;
    }
}

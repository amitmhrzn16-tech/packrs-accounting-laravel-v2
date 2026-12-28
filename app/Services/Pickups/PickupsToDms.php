<?php

namespace App\Services\Pickups;

use App\Models\DmsSyncConfig;
use App\Models\Pickup;
use App\Models\PickupSetting;
use App\Services\Dms\RiderStaffMatcher;
use App\Services\Dms\ScrapingDmsClient;
use App\Services\Vendors\NewVendor\NoAnswer;
use App\Services\Vendors\NewVendor\NotReached;
use App\Services\Vendors\NewVendor\SaidNo;
use Illuminate\Support\Facades\Cache;

/**
 * Writes today's finished pickups into the DMS, so nobody types them there.
 *
 * Only one the office has checked: the DMS shows no way to correct a row. What
 * keeps a pickup from being written twice:
 *   - the DMS's own list is read for that shop and day right before sending
 *   - it is kept as "sending" before the form goes out. With no answer, the
 *     list is read again. Not there means a person looks, and it is never sent
 *     a second time by itself
 *
 * In practice mode everything is looked up and nothing is sent.
 */
class PickupsToDms
{
    /** The DMS answers slowly; the rest waits for the next run. */
    private const PER_RUN = 15;

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    public function run(PickupSetting $setting): void
    {
        if (! in_array($setting->dms_mode, [PickupSetting::DMS_PRACTICE, PickupSetting::DMS_LIVE], true)) {
            return;
        }
        // Never two at once: that is one of the things that keeps a pickup from being written twice.
        Cache::lock("pickups-to-dms:{$setting->company_id}", 1800)->get(fn () => $this->work($setting));
    }

    private function work(PickupSetting $setting): void
    {
        $day = $setting->company->now()->toDateString();
        $live = $setting->dms_mode === PickupSetting::DMS_LIVE;
        $live && $this->tooLate($setting, $day);

        $due = $this->open($setting)->whereDateOn('day', $day)->whereNotNull('verified_at')
            ->where(fn ($q) => $q->whereNull('dms_state')->orWhere('dms_state', Pickup::DMS_SENDING)
                ->when($live, fn ($q) => $q->orWhere('dms_state', Pickup::DMS_WOULD)))
            ->with(['vendor:id,vendor_name,dms_vendor_ref', 'rider:id,name'])->orderBy('verified_at')->limit(self::PER_RUN)->get();
        if ($due->isEmpty()) {
            return;
        }

        $page = new DmsPickupPage($this->panel, DmsSyncConfig::where('company_id', $setting->company_id)->first());
        $staff = RiderStaffMatcher::forCompany((string) $setting->company_id);
        $note = null;
        $failed = 0;
        foreach ($due as $p) {
            try {
                $this->one($page, $staff, $p, $day, $live);
            } catch (SaidNo $e) {
                $this->keep($p, Pickup::DMS_PERSON, $e->getMessage());
            } catch (NotReached|NoAnswer $e) {
                // Nothing is lost: the next run looks again. Twice, and it is the DMS and not the pickup.
                $note = $e->getMessage();
                if (++$failed === 2) {
                    break;
                }
            }
        }
        $setting->update(['dms_note' => $note]);
    }

    private function one(DmsPickupPage $page, RiderStaffMatcher $staff, Pickup $p, string $day, bool $live): void
    {
        if ($p->rider_id === null) {
            throw new SaidNo('No rider is written on this pickup.');
        }
        $name = (string) $p->vendor?->vendor_name;
        $sent = $p->dms_state === Pickup::DMS_SENDING;
        $vendorId = $page->vendor($name, $p->vendor?->dms_vendor_ref);
        $there = fn () => array_values(array_filter($page->written($vendorId, $name, $day), fn ($r) => $r['slot'] === $p->slot));

        $rows = $there();
        if ($rows !== []) {
            $this->settle($p, $rows, $staff, $sent);

            return;
        }
        if ($sent) {
            throw new SaidNo('It was sent once and is not in the DMS list. Look there before it is written by hand.');
        }
        $riderId = $page->rider((string) $p->rider_id, $staff);
        if (! $live) {
            $this->keep($p, Pickup::DMS_WOULD, null);

            return;
        }

        // Kept before the form goes out, so a crash in between can't lead to a second one.
        $this->keep($p, Pickup::DMS_SENDING, null);
        $no = null;
        try {
            $page->add($day, $vendorId, $p->slot, $riderId, (int) $p->inside, (int) $p->outside);
        } catch (NotReached $e) {
            $this->keep($p, null, null);
            throw $e;
        } catch (SaidNo $no) {
            // Only the list knows whether it was taken.
        }
        $rows = $there();
        if ($rows === []) {
            throw $no ?? new SaidNo('It was sent, but it is not in the DMS list. Look there before it is written by hand.');
        }
        $this->settle($p, $rows, $staff, true);
    }

    /** It is in the DMS: the same as here, or for a person to look at. @param list<array{slot: string, rider: string, inside: int, outside: int}> $rows */
    private function settle(Pickup $p, array $rows, RiderStaffMatcher $staff, bool $ours): void
    {
        $r = $rows[0];
        $why = match (true) {
            count($rows) > 1 => 'The DMS has this pickup '.count($rows).' times.',
            $r['inside'] !== (int) $p->inside || $r['outside'] !== (int) $p->outside => "The DMS says {$r['inside']} inside and {$r['outside']} outside.",
            $staff->staffIdFor($r['rider']) !== (string) $p->rider_id => "The DMS says {$r['rider']} picked it up.",
            default => null,
        };
        $this->keep($p, $why === null ? Pickup::DMS_DONE : Pickup::DMS_PERSON, $why ?? ($ours ? null : 'It was in the DMS already.'));
    }

    /** The DMS takes today's pickups only, so one that missed its day is for a person to know. */
    private function tooLate(PickupSetting $setting, string $day): void
    {
        $this->open($setting)->where('day', '<', $day)->where('day', '>=', date('Y-m-d', strtotime("{$day} -2 days")))
            ->where(fn ($q) => $q->whereNull('dms_state')->orWhereIn('dms_state', [Pickup::DMS_SENDING, Pickup::DMS_WOULD]))->get()
            ->each(fn (Pickup $p) => $this->keep($p, Pickup::DMS_PERSON, $p->dms_state === Pickup::DMS_SENDING
                ? 'It was sent, and it is not known whether the DMS took it.'
                : 'It did not go in on its day, and the DMS takes only today\'s pickups.'));
    }

    private function open(PickupSetting $setting)
    {
        return Pickup::where('company_id', $setting->company_id)->where('status', Pickup::PICKED);
    }

    private function keep(Pickup $p, ?string $state, ?string $note): void
    {
        $p->update(['dms_state' => $state, 'dms_note' => $note === null ? null : mb_substr($note, 0, 300)]);
    }
}

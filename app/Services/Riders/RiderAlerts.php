<?php

namespace App\Services\Riders;

use App\Models\DailyCollection;
use App\Models\Pickup;
use App\Models\RiderAlert;
use App\Models\Staff;
use App\Services\Dms\RiderHandIn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What riders are told, and when.
 *
 * An alert shows in the rider portal and, on the phone app, as a phone
 * notification: the app's tracking service asks for it each time it sends the
 * rider's location, so it arrives within about a minute with the app closed,
 * for as long as the shift is on.
 */
final class RiderAlerts
{
    /** Older than this is no longer news for a phone. It stays in the list. */
    private const FRESH_HOURS = 12;

    /** At most this many phone notifications in one go. */
    private const AT_ONCE = 5;

    private const KEEP_DAYS = 30;

    /** A pickup was made, moved to another rider, or called off. */
    public function pickup(Pickup $p): void
    {
        if (! $p->wasRecentlyCreated && ! $p->wasChanged(['rider_id', 'status'])) {
            return;
        }
        $vendor = $p->vendor?->vendor_name ?? 'A shop';
        $on = $p->status !== Pickup::CANCELLED;
        $told = RiderAlert::where('about', "pickup:{$p->id}")->get();

        foreach ($told as $alert) {
            if ($on && $alert->staff_id === $p->rider_id) {
                continue;
            }
            // Only a rider who may have seen it needs to hear that it is off.
            if ($alert->shown_at !== null || $alert->read_at !== null) {
                $this->tell($alert->staff, 'pickup_off', "pickup-off:{$p->id}", 'Pickup no longer yours',
                    "{$vendor} is off your pickup list today.", '/r/pickups');
            }
            $alert->delete();
        }

        // Read again: the relation may still hold the rider it had before.
        $rider = $p->rider_id === null ? null : Staff::with('company')->find($p->rider_id);
        if (! $on || $p->status !== Pickup::SCHEDULED || $rider === null
            || $p->day->toDateString() !== $rider->company->today()->toDateString()) {
            return;
        }
        RiderAlert::where('staff_id', $p->rider_id)->where('about', "pickup-off:{$p->id}")->delete();
        $parcels = $p->expected ? ", about {$p->expected} ".Str::plural('parcel', $p->expected) : '';
        $this->tell($rider, 'pickup', "pickup:{$p->id}", 'New pickup',
            "{$vendor}, this {$p->slot}{$parcels}.", '/r/pickups');
    }

    /** The office turned a submission down, so the rider has to send it again. */
    public function reviewed(DailyCollection $c): void
    {
        if (! $c->wasChanged('status') || $c->status !== 'rejected' || $c->staff === null) {
            return;
        }
        $why = trim((string) $c->review_comment);
        $this->tell($c->staff, 'rejected', "rejected:{$c->id}", 'Submission rejected',
            $c->date->format('j M').', Rs '.number_format($c->totalIn()).'. '.($why !== '' ? Str::limit($why, 150) : 'Please check it and send it again.'),
            '/r/collections');
    }

    /** One reminder a day while a rider has days to hand in. */
    public function missed(Staff $staff): ?RiderAlert
    {
        $days = collect((new RiderHandIn($staff))->days())
            ->whereIn('status', [RiderHandIn::MISSED, RiderHandIn::DUE]);
        RiderAlert::where('staff_id', $staff->id)->where('kind', 'missed')
            ->where('about', '!=', $about = 'missed:'.$staff->company->today()->toDateString())->delete();
        if ($days->isEmpty()) {
            return null;
        }
        $oldest = CarbonImmutable::parse($days->min('date'))->format('j M');
        $n = $days->count();

        return $this->tell($staff, 'missed', $about, $n === 1 ? 'A day to hand in' : "{$n} days to hand in",
            ($n === 1 ? "Your collection for {$oldest} is not in yet." : "The oldest is {$oldest}.").' The DMS figures are filled in for you.', '/r');
    }

    /**
     * What the phone still has to show.
     *
     * @param  list<string>  $shown  ids the phone has just shown
     * @return Collection<int, array{id: string, title: string, body: string}>
     */
    public function forPhone(Staff $staff, array $shown = []): Collection
    {
        if ($shown !== []) {
            RiderAlert::where('staff_id', $staff->id)->whereIn('id', $shown)->whereNull('shown_at')->update(['shown_at' => now()]);
        }

        return RiderAlert::where('staff_id', $staff->id)->whereNull('shown_at')->whereNull('read_at')
            ->where('created_at', '>=', now()->subHours(self::FRESH_HOURS))
            ->oldest()->limit(self::AT_ONCE)->get(['id', 'title', 'body'])
            ->map(fn (RiderAlert $a) => $a->only(['id', 'title', 'body']))->values()->toBase();
    }

    public function forget(): int
    {
        return RiderAlert::where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    private function tell(?Staff $staff, string $kind, string $about, string $title, string $body, string $link): ?RiderAlert
    {
        if ($staff === null || ! $staff->is_active) {
            return null;
        }

        return RiderAlert::firstOrCreate(['staff_id' => $staff->id, 'about' => $about], [
            'company_id' => $staff->company_id, 'kind' => $kind, 'title' => $title, 'body' => Str::limit($body, 290), 'link' => $link,
        ]);
    }
}

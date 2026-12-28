<?php

namespace App\Services\Pickups;

use App\Models\Company;
use App\Models\DeliveryArea;
use App\Models\DmsVendorAccount;
use App\Models\Pickup;
use App\Models\PickupArea;
use App\Models\PickupAsk;
use App\Models\PickupSetting;
use App\Models\PickupVendor;
use App\Models\Staff;
use App\Models\User;
use App\Models\VendorMessageSettings;
use App\Services\Dms\Sorting\RidersIn;
use App\Services\VendorMessages\MessageRefused;
use App\Services\VendorMessages\Outbox;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One morning of pickups: ask, ask once more, close, and turn each yes into a
 * pickup with a rider.
 *
 * Messages leave through the vendor Outbox and nowhere else, so its practice
 * and test modes, daily limits and "stop" hold here too.
 */
class PickupDay
{
    /** The template WhatsApp has to approve. Its words are in docs/vendor-pickups.md. */
    public const TEMPLATE = 'packrs_pickup_ask';

    private const PER_RUN = 40;

    public function __construct(private readonly Outbox $outbox, private readonly PickupList $list) {}

    /** Once a minute. Nothing at all for a company that has it off. */
    public function run(PickupSetting $setting): void
    {
        $now = $setting->company->now();
        $time = $now->format('H:i');
        if (! $setting->enabled || ($now->isSaturday() && ! $setting->saturdays) || $time < $setting->ask_at || $time > '20:00') {
            return;
        }

        $day = $now->toDateString();
        $setting->last_note = null;
        try {
            if ($time < $setting->close_at) {
                $this->ask($setting, $day);
                if ($setting->ask_again && $time >= $setting->again_at) {
                    $this->askAgain($setting, $day);
                }
            } else {
                PickupAsk::where('company_id', $setting->company_id)->whereDateOn('day', $day)
                    ->where('status', PickupAsk::WAITING)->update(['status' => PickupAsk::SILENT]);
            }
        } catch (MessageRefused $e) {
            // The account is the trouble, so the next message would fail the same way.
            $setting->last_note = mb_substr($e->getMessage(), 0, 500);
        }

        $this->moveFromAway($setting->company, $day);
        try {
            $this->list->postIfDue($setting, $day, $time);
        } catch (\RuntimeException $e) {
            $setting->last_note = mb_substr($e->getMessage(), 0, 500);
        }
        $setting->isDirty() && $setting->save();
    }

    /** Whoever has no row for the day yet. */
    private function ask(PickupSetting $setting, string $day): void
    {
        $vendors = PickupVendor::with('vendor')->where('company_id', $setting->company_id)
            ->whereIn('ask', [PickupVendor::ASK, PickupVendor::ALWAYS])
            ->whereHas('vendor', fn ($q) => $q->where('is_active', true))
            ->whereNotIn('vendor_id', PickupAsk::where('company_id', $setting->company_id)->whereDateOn('day', $day)->select('vendor_id'))
            ->orderBy('created_at')->limit(self::PER_RUN)->get();

        foreach ($vendors as $v) {
            // Written before anything is sent: a crash, or a second run, can't ask twice.
            try {
                $ask = PickupAsk::create(['company_id' => $v->company_id, 'vendor_id' => $v->vendor_id, 'day' => $day]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            if ($v->ask === PickupVendor::ALWAYS) {
                $this->answer($ask, ['answer' => AnswerReader::YES, 'slots' => [], 'parcels' => null], 'standing', 'A pickup every day.');

                continue;
            }
            $ask->update(['asked_at' => now(), 'note' => $this->send($setting, $v, $day)]);
        }
    }

    /** One more time to whoever said nothing, and only to somebody the app itself asked. */
    private function askAgain(PickupSetting $setting, string $day): void
    {
        if ($setting->send_by === PickupSetting::LINK) {
            return;
        }
        $asks = PickupAsk::where('company_id', $setting->company_id)->whereDateOn('day', $day)
            ->where('status', PickupAsk::WAITING)->whereNull('asked_again_at')
            ->whereNotNull('asked_at')->where('asked_at', '<=', now()->subMinutes(30))
            ->limit(self::PER_RUN)->get();
        $vendors = PickupVendor::with('vendor')->whereIn('vendor_id', $asks->pluck('vendor_id'))->get()->keyBy('vendor_id');

        foreach ($asks as $ask) {
            $ask->update(['asked_again_at' => now()]);
            if ($v = $vendors->get($ask->vendor_id)) {
                $ask->update(['note' => $this->send($setting, $v, $day)]);
            }
        }
    }

    /** @return string|null why it did not go, or did not leave the server */
    private function send(PickupSetting $setting, PickupVendor $v, string $day): ?string
    {
        if ($setting->send_by === PickupSetting::LINK) {
            return null;
        }
        $s = VendorMessageSettings::with('company')->where('company_id', $setting->company_id)->first();
        if ($s === null) {
            return 'Messages to vendors are not set up under Integrations.';
        }
        $date = date('j M', strtotime($day));

        return ($setting->send_by === PickupSetting::SMS
            ? $this->outbox->sms($s, $v->vendor, "Packrs: do you have a pickup today, {$date}? Tap yes or no: {$v->link()}")
            : $this->outbox->notice($s, $v->vendor, self::TEMPLATE, [$v->vendor->vendor_name, $date], self::text($v->vendor->vendor_name, $date))
        )->note;
    }

    /** The template as the vendor sees it, above its three buttons. */
    public static function text(string $vendor, string $date): string
    {
        return "Namaste {$vendor}, good morning from Packrs Courier. Do you have a pickup today, {$date}? "
            .'Reply MORNING, AFTERNOON, BOTH or NO.';
    }

    /**
     * A message from a vendor's own number, if it is about today's pickup.
     *
     * @param  Collection<int, DmsVendorAccount>  $vendors  every vendor on that number
     * @return string|null what to answer, '' for nothing to say, null when the message is about something else
     */
    public function heard(Company $company, Collection $vendors, string $text): ?string
    {
        $asks = PickupAsk::where('company_id', $company->id)->whereIn('vendor_id', $vendors->modelKeys())
            ->whereDateOn('day', $company->now()->toDateString())->whereNotNull('asked_at')->get();
        if ($asks->isEmpty()) {
            return null;
        }
        $read = AnswerReader::read($text);
        if ($read['answer'] === AnswerReader::OTHER) {
            return null;
        }
        if ($asks->count() > 1) {
            // One owner, two shops: nobody but them knows which one it is about.
            $asks->where('status', PickupAsk::WAITING)
                ->each(fn (PickupAsk $a) => $this->answer($a, ['answer' => AnswerReader::UNCLEAR, 'slots' => [], 'parcels' => null], 'whatsapp', $text));

            return null;
        }
        $ask = $asks->first();
        // After a plain answer, "ok" and "thanks" change nothing.
        if ($read['answer'] === AnswerReader::UNCLEAR && in_array($ask->status, [PickupAsk::YES, PickupAsk::NO], true)) {
            return null;
        }
        $this->answer($ask, $read, 'whatsapp', $text);

        return match (true) {
            $read['answer'] === AnswerReader::UNCLEAR => null,
            ! PickupSetting::for((string) $company->id)->confirm_on => '',
            $read['answer'] === AnswerReader::NO => 'Thank you. No pickup today. If that changes, reply MORNING or AFTERNOON.',
            default => 'Thank you. Your pickup is noted for this '.str_replace(',', ' and ', (string) $ask->slots).'.',
        };
    }

    /**
     * Write an answer down, and make or take back its pickups.
     *
     * @param  array{answer: string, slots: list<string>, parcels: ?int}  $read
     */
    public function answer(PickupAsk $ask, array $read, string $by, ?string $words = null, ?User $user = null): PickupAsk
    {
        return DB::transaction(function () use ($ask, $read, $by, $words, $user) {
            $v = $this->of($ask->company_id, $ask->vendor_id);
            $slots = $read['answer'] === AnswerReader::YES ? ($read['slots'] ?: [$v->slot]) : [];
            $ask->update([
                'status' => $read['answer'], 'slots' => $slots === [] ? null : implode(',', $slots), 'parcels' => $read['parcels'],
                'answered_at' => now(), 'answered_by' => $by, 'answer' => $words === null ? null : mb_substr($words, 0, 300),
            ]);
            if ($read['answer'] === AnswerReader::UNCLEAR) {
                return $ask;
            }

            $have = Pickup::where('vendor_id', $ask->vendor_id)->whereDateOn('day', $ask->day)->get()->keyBy('slot');
            // A rider who has been there has been there, whatever is written later.
            $have->whereIn('status', [Pickup::SCHEDULED])->reject(fn (Pickup $p) => in_array($p->slot, $slots, true))
                ->each(fn (Pickup $p) => $p->update(['status' => Pickup::CANCELLED, 'note' => 'The answer changed.']));

            $company = Company::findOrFail($ask->company_id);
            foreach ($slots as $slot) {
                $p = $have->get($slot);
                if ($p !== null && $p->status !== Pickup::CANCELLED) {
                    $read['parcels'] !== null && $p->update(['expected' => $read['parcels']]);

                    continue;
                }
                $pick = $this->picker($company, $ask->day->toDateString())->pick(...$this->places($v));
                $values = [
                    'status' => Pickup::SCHEDULED, 'rider_id' => $pick['rider'], 'rider_why' => mb_substr($pick['why'], 0, 200),
                    'chosen_by' => null, 'expected' => $read['parcels'], 'note' => null,
                ];
                $p !== null ? $p->update($values) : Pickup::create([
                    'company_id' => $ask->company_id, 'vendor_id' => $ask->vendor_id, 'day' => $ask->day->toDateString(), 'slot' => $slot,
                ] + $values);
            }

            return $ask;
        });
    }

    /** A leave that is approved, or an absence marked, after the pickup was made. */
    public function moveFromAway(Company $company, string $day): int
    {
        $open = Pickup::where('company_id', $company->id)->whereDateOn('day', $day)
            ->where('status', Pickup::SCHEDULED)->whereNull('chosen_by')->get();
        if ($open->isEmpty()) {
            return 0;
        }
        $away = $this->away($company, $day);
        $moved = 0;
        // One with no rider is tried again too: somebody may have set one since.
        foreach ($open->filter(fn (Pickup $p) => $p->rider_id === null || isset($away[$p->rider_id])) as $p) {
            $pick = $this->picker($company, $day)->pick(...$this->places($this->of($p->company_id, $p->vendor_id)));
            if ($pick['rider'] === $p->rider_id) {
                continue;
            }
            $p->update(['rider_id' => $pick['rider'], 'rider_why' => mb_substr($pick['why'], 0, 200)]);
            $moved++;
        }

        return $moved;
    }

    /** The vendor's own settings, made the first time they are needed. */
    public function of(string $companyId, string $vendorId): PickupVendor
    {
        return PickupVendor::firstOrCreate(['vendor_id' => $vendorId], ['company_id' => $companyId])->refresh();
    }

    /** @return array{array{rider: ?string, backup: ?string}, ?array<string, mixed>} */
    private function places(PickupVendor $v): array
    {
        $area = $v->area_id === null ? null : DeliveryArea::with('riders:staff.id')->find($v->area_id);
        if ($area !== null) {
            $set = PickupArea::where('area_id', $area->id)->first();
            $covers = DeliveryArea::with('riders:staff.id')->whereIn('id', $area->cover_area_ids ?? [])->get();
            $area = [
                'name' => $area->name, 'rider' => $set?->rider_id, 'backup' => $set?->backup_id,
                'delivers' => $area->riders->map(fn ($r) => (string) $r->id)->all(),
                'covers' => $covers->flatMap->riders->map(fn ($r) => (string) $r->id)->unique()->values()->all(),
            ];
        }

        return [['rider' => $v->rider_id, 'backup' => $v->backup_id], $area];
    }

    private function picker(Company $company, string $day): RiderPicker
    {
        $riders = $this->riders($company, $day);

        return new RiderPicker(
            $riders->mapWithKeys(fn ($r) => [(string) $r->id => (string) $r->name])->all(),
            RidersIn::notIn($company, $day, $riders)[0],
            $riders->where('is_relief_rider', true)->map(fn ($r) => (string) $r->id)->values()->all(),
            Pickup::where('company_id', $company->id)->whereDateOn('day', $day)->where('status', '!=', Pickup::CANCELLED)
                ->whereNotNull('rider_id')->pluck('rider_id')->countBy()->all(),
        );
    }

    /** @return array<string, true> */
    public function away(Company $company, string $day): array
    {
        return RidersIn::notIn($company, $day, $this->riders($company, $day))[0];
    }

    /** @return Collection<int, Staff> */
    public function riders(Company $company, string $day): Collection
    {
        return Staff::where('company_id', $company->id)->where('is_active', true)->workingOn($day)
            ->whereRaw('LOWER(position) LIKE ?', ['%rider%'])
            ->orderBy('name')->get(['id', 'name', 'is_relief_rider', 'weekly_off_days']);
    }
}

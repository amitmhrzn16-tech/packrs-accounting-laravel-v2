<?php

namespace App\Services\Dms\LabelEntry;

use App\Models\DmsStatusReport;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LabelParcel;
use App\Models\LabelPhoto;
use App\Models\LabelReport;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Every half hour: decides the labels that came in, and enters the certain ones.
 *
 * What keeps a parcel from being entered twice:
 *   - a photo or label seen before is not decided again
 *   - the client's own list in the DMS is read right before entering
 *   - a row is marked "sending" first, and nothing that was ever sent is sent
 *     again: if the answer didn't come, the list is looked at and a person told
 *
 * In practice mode it stops short of entering, and compares what it would have
 * entered with what the office typed.
 *
 * In both, a new WhatsApp group is matched to its DMS client when its parcels
 * show which it is, and every label left for staff is looked for in the DMS.
 * That only reads. At noon, 3 and 6 PM the day's labels are summed up: which
 * new parcels aren't in the DMS. It is kept and shown, and sent nowhere.
 */
class LabelEntryRunner
{
    private const EVERY_MINUTES = 28;

    private const FROM = '08:00';

    private const UNTIL = '20:00';

    /** An older label was most likely handled by now. */
    private const TOO_OLD_HOURS = 30;

    /** The same customer with the same client within these days is looked at. */
    private const SAME_PHONE_DAYS = 7;

    private const KEEP_DAYS = 45;

    /** How long a label is still looked for in the DMS. */
    private const LOOK_DAYS = 3;

    /** So many missing labels are looked for on earlier days, one question each. */
    private const LOOK_BACK_FOR = 40;

    private const MAX_MINUTES = 18;

    /** The DMS turning down this many in a row is not about the parcels. */
    private const GIVE_UP_AFTER = 3;

    /** @var array<string, list<StatusReportPackage>> */
    private array $lists = [];

    /** @var list<StatusReportPackage>|null everybody's parcels of the last days, read once a run */
    private ?array $everybodys = null;

    /** @var array<string, list<StatusReportPackage>> the same, by client */
    private array $byClient = [];

    private CarbonImmutable $now;

    private CarbonImmutable $local;

    public function __construct(private readonly DmsForm $dms) {}

    /** @return list<string> what was done, a line each */
    public function work(CarbonImmutable $now): array
    {
        $done = [];
        foreach (LabelEntrySetting::with('company')->where('mode', '!=', LabelEntrySetting::OFF)->get() as $setting) {
            $this->now = $now;
            $this->local = $now->setTimezone($setting->company->timezoneName());
            if (! $this->due($setting)) {
                continue;
            }
            // First, so a run that fails waits its turn.
            $asked = $setting->run_requested_at !== null;
            $setting->update(['run_requested_at' => null, 'last_run_at' => $now]);

            try {
                $note = $this->run($setting, $asked);
            } catch (\Throwable $e) {
                Log::warning('Entering labels failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
                $note = 'Stopped: '.$e->getMessage();
            }
            $setting->update(['last_run_note' => mb_substr($note, 0, 500)]);
            $done[] = $note;
        }

        return $done;
    }

    private function due(LabelEntrySetting $setting): bool
    {
        if ($setting->run_requested_at !== null) {
            return true;
        }
        // A check is made at its hour, not up to half an hour later.
        $check = LabelReport::due($setting->company_id, $this->local);
        if ($check !== null && $setting->last_run_at?->lt($check)) {
            return true;
        }
        $time = $this->local->format('H:i');

        return $time >= self::FROM && $time <= self::UNTIL
            && ($setting->last_run_at === null || $setting->last_run_at->lte($this->now->subMinutes(self::EVERY_MINUTES)));
    }

    private function run(LabelEntrySetting $setting, bool $asked): string
    {
        $this->lists = $this->byClient = [];
        $this->everybodys = null;
        LabelPhoto::where('company_id', $setting->company_id)
            ->where('posted_at', '<', $this->now->subDays(self::KEEP_DAYS))->delete();
        LabelReport::where('company_id', $setting->company_id)->where('made_at', '<', $this->now->subDays(self::KEEP_DAYS))->delete();

        $config = (new DmsStatusReport(['company_id' => $setting->company_id]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');
        $this->dms->open($config);
        $setting->update(['form_lists' => $this->dms->lists()]);

        // Left by a run that was cut off. Nobody knows whether these were saved.
        $this->settle($this->rows($setting, LabelParcel::SENDING), 'The last run was cut off while entering this.');

        $matched = $this->matchGroups($setting);
        $counts = $this->judge($setting);

        $note = $setting->mode === LabelEntrySetting::LIVE
            ? $this->enter($setting)." {$counts['staff']} left for staff."
            : $this->practise($setting)." {$counts['staff']} would be left for staff.";
        $this->lookForTheRest($setting);
        $check = LabelReport::due($setting->company_id, $this->local);
        if ($asked || $check !== null) {
            $this->report($setting, $check);
        }

        return $note.($matched > 0 ? " New groups matched to their client: {$matched}." : '');
    }

    /**
     * Give each new group its DMS client when its parcels leave no doubt, and
     * otherwise keep the likely ones for a person to choose from.
     *
     * @return int how many were matched
     */
    private function matchGroups(LabelEntrySetting $setting): int
    {
        $groups = LabelClient::where('company_id', $setting->company_id)->whereNull('dms_vendor_id')->where('by_hand', false)
            ->whereHas('parcels', fn ($q) => $q->where('posted_at', '>=', $this->now->subDays(self::LOOK_DAYS)))
            ->with(['parcels' => fn ($q) => $q->where('posted_at', '>=', $this->now->subDays(self::LOOK_DAYS))])->get();
        if ($groups->isEmpty()) {
            return 0;
        }

        $match = new GroupMatch($setting->list('vendors'), $this->everybodys());
        $found = $groups->map(fn (LabelClient $g) => [$g, $match->of((string) $g->chat_name, $g->parcels->map->phones()->all())]);
        // Two groups for one client can be right, but a person should say so.
        $taken = LabelClient::where('company_id', $setting->company_id)->whereNotNull('dms_vendor_id')->pluck('dms_vendor_id')
            ->concat($found->filter(fn ($f) => $f[1]['sure'])->map(fn ($f) => $f[1]['offers'][0]['id']))->countBy();

        $matched = 0;
        foreach ($found as [$group, ['sure' => $sure, 'offers' => $offers]]) {
            // Cleared by a person: not chosen again behind their back.
            if (! $sure || $group->matched_by === LabelClient::BY_PERSON || $taken[$offers[0]['id']] > 1) {
                $group->update(['offers' => $offers]);

                continue;
            }
            // Asked in the same breath, in case somebody chose while the DMS was read.
            $matched += $done = LabelClient::whereKey($group->id)->whereNull('dms_vendor_id')->whereNull('matched_by')->update([
                'dms_vendor_id' => $offers[0]['id'], 'dms_vendor_name' => $offers[0]['name'],
                'matched_by' => LabelClient::BY_APP, 'match_why' => $offers[0]['why'], 'offers' => null,
            ]);
            if ($done) {
                self::askAgain($group);
            }
        }

        return $matched;
    }

    /**
     * Labels a person has or had to enter: whether they are in the DMS by now.
     * Looked at again each run, so a parcel typed or corrected since shows.
     */
    private function lookForTheRest(LabelEntrySetting $setting): void
    {
        $rows = LabelParcel::with('client')->where('company_id', $setting->company_id)
            ->whereIn('state', [LabelParcel::STAFF, LabelParcel::DONE])
            ->where('posted_at', '>=', $this->now->subDays(self::LOOK_DAYS))
            ->whereHas('client', fn ($q) => $q->whereNotNull('dms_vendor_id'))->get();

        foreach ($rows as $row) {
            $row->update(['compared' => $this->compare($row, $setting), 'looked_at' => $this->now]);
        }
    }

    /**
     * The check that would go to Slack: the labels since yesterday's last one,
     * and what the check before this one still missed. The corrections and the
     * messages to clients in it are what would be done, and no more than that.
     */
    private function report(LabelEntrySetting $setting, ?CarbonImmutable $check): void
    {
        $places = PlaceRule::forTowns($setting->list('towns'));
        $open = LabelReport::where('company_id', $setting->company_id)->where('made_at', '>=', $this->now->subDays(self::LOOK_DAYS))
            ->latest('made_at')->first()?->open ?? [];
        $from = $this->local->subDay()->setTimeFromTimeString(LabelReport::SLOTS[2])->utc();
        $rows = LabelParcel::with(['client', 'photo'])->where('company_id', $setting->company_id)
            ->where('state', '!=', LabelParcel::REPEAT)
            ->where(fn ($q) => $q->where('posted_at', '>=', $from)
                ->orWhere(fn ($q) => $q->whereKey($open)->where('posted_at', '>=', $this->now->subDays(self::LOOK_DAYS))))
            ->orderBy('posted_at')->orderBy('bag')->get();
        [$known, $unknown] = $rows->partition(fn (LabelParcel $r) => filled($r->client->dms_vendor_id));

        $asks = self::LOOK_BACK_FOR;
        $still = $clients = [];
        foreach ($known->groupBy(fn (LabelParcel $r) => $r->client->dms_vendor_id) as $own) {
            $c = ['name' => LabelReportText::plain((string) $own[0]->client->dms_vendor_name), 'labels' => 0, 'entered' => 0,
                'missing' => [], 'since' => [], 'phones' => [], 'changes' => [], 'ask' => [], 'texts' => [], 'cod' => [], 'asked' => [],
                'fix' => [], 'older' => [], 'unsure' => []];
            $told = [];
            foreach ($own as $row) {
                $there = $this->compare($row, $setting);
                if ($there === null && $row->phones() !== [] && $asks-- > 0) {
                    $there = $this->onAnyDay($row, $setting);
                }
                $label = $row->reading();
                $kind = LabelKind::of($row->photo?->sent ?? [], ! $label->unclear && $label->readAlike && $row->phones() !== [],
                    $there !== null, $there['made'] ?? null, $this->day($row->posted_at)->toDateString(), (bool) ($row->chat['new'] ?? false));
                $who = LabelReportText::plain((string) $row->customer_name) ?: 'No name';
                $place = $row->town !== null ? ucwords(mb_strtolower($row->town)) : $places->named((string) $row->address);
                $short = $who.($place !== '' ? ", {$place}" : '');

                if ($kind->kind === LabelKind::OLDER) {
                    $c['older'][] = "{$short}: ".LabelReportText::plain($there['status']).($there['made'] !== null
                        ? ', in the DMS since '.CarbonImmutable::parse($there['made'])->format('M j') : '').'.';

                    continue;
                }
                if (in_array($kind->kind, [LabelKind::MISSING, LabelKind::UNSURE], true)) {
                    $still[] = $row->id;
                    $line = $short.', '.$this->cod($row).($row->phone !== null ? ', phone ending '.substr($row->phone, -4) : '')
                        .', photo at '.$row->posted_at->setTimezone($this->local->getTimezone())->format('g:i A').'.';
                    if ($kind->kind === LabelKind::UNSURE) {
                        $c['unsure'][] = $line.' '.ucfirst($kind->why).'.';

                        continue;
                    }
                    $c['missing'][] = $line;
                }
                $c['labels']++;
                if ($kind->kind === LabelKind::ENTERED) {
                    $c['entered']++;
                    if (in_array($row->id, $open, true)) {
                        $c['since'][] = "{$short}.";
                    }
                }
                foreach ($this->rules($row, $kind->kind === LabelKind::ENTERED ? $there : null, $own, $who) as $list => $said) {
                    foreach ($said as $what) {
                        // Two labels for one phone say the same thing once.
                        $told[$list.json_encode($what)] ??= $c[$list][] = $what;
                    }
                }
            }
            $clients[] = $c;
        }
        usort($clients, fn (array $a, array $b) => [count($b['missing']), $a['name']] <=> [count($a['missing']), $b['name']]);

        $number = $check === null ? null : array_search($check->format('H:i'), LabelReport::SLOTS, true) + 1;
        LabelReport::create([
            'company_id' => $setting->company_id, 'day' => $this->local->toDateString(), 'slot' => $check?->format('H:i'),
            'made_at' => $this->now, 'clients' => $clients, 'open' => $still,
            'messages' => LabelReportText::of(($number === null ? 'Asked for' : "Check {$number} of 3").', '.$this->local->format('M j, g:i A').'.', $clients,
                ['labels' => $unknown->count(), 'groups' => $unknown->unique('label_client_id')->count()],
                rtrim((string) config('app.url'), '/')."/dashboard/companies/{$setting->company_id}/label-entry"),
        ]);
    }

    /** The client's parcel with this phone from before the last days: what a question is about. */
    private function onAnyDay(LabelParcel $row, LabelEntrySetting $setting): ?array
    {
        $name = VendorName::key($this->clientName($row, $setting));
        $theirs = array_filter($this->dms->withPhone($row->phones()[0]), fn ($p) => VendorName::key($p->vendor) === $name);
        $parcel = SameParcel::byPhone($row->phones(), $theirs, CarbonImmutable::createFromTimestamp(0))[0] ?? null;

        return $parcel === null ? null : ['found' => true, 'differs' => [], 'tracking' => [$parcel->tracking],
            'phone' => $parcel->phone, 'status' => $parcel->status, 'made' => $parcel->createdAt?->format('Y-m-d'), 'cod' => SameParcel::amount($parcel)];
    }

    /**
     * What the rules would do about one label. Nothing here is carried out.
     *
     * @param  array<string, mixed>|null  $there  its parcel in the DMS
     * @param  Collection<int, LabelParcel>  $own  the client's labels
     * @return array<string, list<mixed>> to add to the client's lists
     */
    private function rules(LabelParcel $row, ?array $there, Collection $own, string $who): array
    {
        $to = [];
        $label = $row->reading();
        $number = $there['tracking'][0] ?? null;
        $name = $who.($number !== null ? " ({$number})" : '');

        $phone = LabelRules::phone($label, $there['phone'] ?? '', $there['status'] ?? '', $row->chat['phone'] ?? null);
        $digits = fn (int $n) => $n.' digit'.($n === 1 ? '' : 's');
        if (($phone['do'] ?? null) === LabelRules::CHANGE) {
            $to['phones'][] = "{$name}: {$digits($phone['digits'])} off.";
            $to['changes'][] = ['name' => $who, 'number' => $number, 'from' => $there['phone'], 'to' => $phone['to']];
        } elseif (($phone['do'] ?? null) === LabelRules::ASK) {
            $to['ask'][] = "{$name}: the label's phone has {$digits($phone['digits'])}.";
            $to['texts'][] = LabelRules::askForPhone($who, (string) LabelRules::oddPhone($label), $number);
        } elseif ($phone !== null) {
            $to['fix'][] = "{$name}: the phone differs, and {$phone['why']}.";
        }
        if ($there === null) {
            return $to;
        }

        $rs = fn (?int $amount) => $amount === null ? 'nothing' : number_format($amount);
        $cod = LabelRules::cod($row->owed(), $row->chat['cod'] ?? null, $there['cod']);
        if ($cod !== null) {
            $to[$cod['asked'] ? 'asked' : 'cod'][] = $cod['asked']
                ? "{$name}: the client asked for COD {$rs($cod['should'])}, the DMS still says {$rs($there['cod'])}."
                : "{$name}: the label says COD {$rs($cod['should'])}, the DMS says {$rs($there['cod'])}.";
        }
        // Two bags, two labels, two parcels: that is right.
        $labels = $own->filter(fn (LabelParcel $r) => array_intersect($r->phones(), $row->phones()) !== [])->count();
        if (count($there['tracking']) > $labels) {
            $to['fix'][] = "{$who} is in the DMS ".count($there['tracking']).' times: '.implode(', ', $there['tracking']).'.';
        }

        return $to;
    }

    private function cod(LabelParcel $row): string
    {
        $owed = $row->expected();

        return match (true) {
            $owed === null => 'no COD on the label',
            $owed === 0 => 'paid',
            default => 'COD Rs '.number_format($owed).(isset($row->chat['cod']) ? ' from the chat' : ''),
        };
    }

    /** @return array{found: true, differs: list<string>, tracking: list<string>, phone: string, status: string, made: string|null, cod: int|null}|null */
    private function compare(LabelParcel $row, LabelEntrySetting $setting): ?array
    {
        $since = $this->day($row->posted_at)->subDay();
        $theirs = $this->recentOf($row, $setting);
        $owed = $row->expected();
        $found = SameParcel::byPhone($row->phones(), $theirs, $since);
        $close = $found === [] ? $this->almost($row, $owed, $theirs, $since) : null;
        if ($found === [] && $close === null) {
            return null;
        }
        // Of several, the one with the same amount.
        $parcel = $close ?? collect($found)->first(fn ($p) => SameParcel::amount($p) === $owed, $found[0]);
        $differs = [];
        if ($close !== null || SameParcel::phoneIsOff($parcel)) {
            $differs[] = 'phone';
        }
        if ($owed !== null && SameParcel::amount($parcel) !== $owed) {
            $differs[] = 'COD';
        }

        return ['found' => true, 'differs' => $differs, 'tracking' => array_column($found ?: [$parcel], 'tracking'),
            'phone' => $parcel->phone, 'status' => $parcel->status, 'made' => $parcel->createdAt?->format('Y-m-d'), 'cod' => SameParcel::amount($parcel)];
    }

    /** @param list<StatusReportPackage> $theirs */
    private function almost(LabelParcel $row, ?int $owed, array $theirs, CarbonImmutable $since): ?StatusReportPackage
    {
        return SameParcel::nearly($row->phones(), (string) $row->customer_name, $owed, $theirs, $since)
            ?? SameParcel::byName((string) $row->customer_name, $owed, $theirs, $since);
    }

    /** @return array{ready: int, staff: int} */
    private function judge(LabelEntrySetting $setting): array
    {
        $judge = new LabelJudge(PlaceRule::forTowns($setting->list('towns')), config('label_places.other_couriers'));
        $counts = ['ready' => 0, 'staff' => 0];

        foreach ($this->rows($setting, LabelParcel::FRESH) as $row) {
            if ($row->posted_at->lt($this->now->subHours(self::TOO_OLD_HOURS))) {
                $this->leave($row, 'The label is more than a day old.');
                $counts['staff']++;

                continue;
            }
            $verdict = $judge->judge($row->reading(), $row->client->rule());
            if ($verdict->ready && isset($row->chat['cod']) && $row->chat['cod'] !== $verdict->amount) {
                $verdict = Verdict::staff('The client gave another COD in the chat.');
            }
            $same = $verdict->ready ? $this->sameBefore($row, $verdict) : null;
            if ($same !== null) {
                $row->update($same);
                $counts['staff'] += $same['state'] === LabelParcel::STAFF ? 1 : 0;

                continue;
            }
            $row->update([
                'state' => $verdict->ready ? LabelParcel::READY : LabelParcel::STAFF,
                'reason' => $verdict->why ?: null,
                'side' => $verdict->side, 'town_id' => $verdict->townId, 'town' => $verdict->town,
                'delivery_type' => $verdict->deliveryType, 'amount' => $verdict->amount,
            ]);
            $counts[$verdict->ready ? 'ready' : 'staff']++;
        }

        return $counts;
    }

    /**
     * Another label of this client's for the same phone, decided earlier.
     *
     * Posted again in another photo within two days, with the same amount: the
     * same label. Anything else may be a second parcel, and a person knows.
     *
     * @return array{state: string, reason: string}|null
     */
    private function sameBefore(LabelParcel $row, Verdict $verdict): ?array
    {
        $before = LabelParcel::where('label_client_id', $row->label_client_id)
            ->whereKeyNot($row->id)
            ->whereIn('state', [LabelParcel::READY, LabelParcel::SENDING, LabelParcel::ENTERED, LabelParcel::ALREADY,
                LabelParcel::WOULD, LabelParcel::STAFF, LabelParcel::DONE])
            ->where('posted_at', '>=', $row->posted_at->subDays(self::SAME_PHONE_DAYS))
            ->where(fn ($q) => $q->whereIn('phone', $row->phones())->orWhereIn('second_phone', $row->phones()))
            ->orderByDesc('posted_at')->get();
        // Of several, the one that says the same.
        $before = $before->firstWhere('amount', $verdict->amount) ?? $before->first();
        if ($before === null) {
            return null;
        }
        $day = $before->posted_at->setTimezone($this->local->getTimezone())->format('j M');
        if ($before->label_photo_id !== $row->label_photo_id && $before->amount === $verdict->amount
            && $before->posted_at->gte($row->posted_at->subDays(2))) {
            return ['state' => LabelParcel::REPEAT, 'reason' => "The same label was posted on {$day}."];
        }

        return ['state' => LabelParcel::STAFF, 'reason' => $before->label_photo_id === $row->label_photo_id
            ? 'Two labels in one photo have this phone. Is it one parcel or two?'
            : "This client had a label for the same phone on {$day}. Is this a second parcel?"];
    }

    private function enter(LabelEntrySetting $setting): string
    {
        if (blank($setting->branch_id) || blank($setting->from_location_id)) {
            throw new RuntimeException('Choose the branch and where parcels leave from first.');
        }
        $entered = $already = $sent = $refused = 0;
        $end = CarbonImmutable::now()->addMinutes(self::MAX_MINUTES);

        foreach ($this->rows($setting, LabelParcel::READY)->groupBy(fn ($r) => $r->client->dms_vendor_id) as $vendorId => $rows) {
            $tried = new Collection;
            $stop = null;

            foreach ($rows as $row) {
                // Asked before each one: switching it off stops it at once.
                if ($setting->fresh()?->mode !== LabelEntrySetting::LIVE) {
                    $stop = 'Switched off, so it stopped.';
                    break;
                }
                if ($sent >= $setting->max_per_run || CarbonImmutable::now()->gte($end)) {
                    $stop = 'The rest go in the next run.';
                    break;
                }
                if ($this->inTheDms($row)) {
                    $already++;

                    continue;
                }
                // Not decided any more: a person changed or handled it meanwhile.
                if ($row->state !== LabelParcel::READY || LabelParcel::whereKey($row->id)
                    ->where('state', LabelParcel::READY)->update(['state' => LabelParcel::SENDING]) === 0) {
                    continue;
                }
                $row->refresh();
                $sent++;
                try {
                    if ($row->town_id !== null && ! $this->dms->goes($setting->from_location_id, $row->town_id, $row->delivery_type)) {
                        throw new NotSaved("The DMS doesn't send that way to {$row->town}.");
                    }
                } catch (NotSaved $e) {
                    $this->leave($row, $e->getMessage());

                    continue;
                } catch (RuntimeException $e) {
                    // Nothing was sent yet, so it may wait for the next run.
                    $row->update(['state' => LabelParcel::READY]);
                    throw $e;
                }
                try {
                    $this->dms->add($this->parcel($setting, $row));
                    $tried->push($row);
                    $refused = 0;
                } catch (NotSaved $e) {
                    $this->leave($row, $e->getMessage());
                    if (++$refused >= self::GIVE_UP_AFTER) {
                        $stop = 'The DMS turned down '.self::GIVE_UP_AFTER.' in a row, so it stopped.';
                        break;
                    }
                } catch (RuntimeException $e) {
                    $tried->push($row);
                    $stop = $e->getMessage().' It stopped there.';
                    break;
                }
            }

            unset($this->lists[$vendorId]);
            $entered += $this->settle($tried, 'It was sent to the DMS but isn\'t in its list.');
            if ($stop !== null) {
                return "{$entered} entered, {$already} were in already. {$stop}";
            }
        }

        return "{$entered} entered, {$already} were in already.";
    }

    /** Whether the office has it in, or something close to it that a person should see. */
    private function inTheDms(LabelParcel $row): bool
    {
        $posted = $this->day($row->posted_at);
        $found = SameParcel::byPhone($row->phones(), $this->listOf($row), $posted->subDays(self::SAME_PHONE_DAYS));
        if ($found === []) {
            return false;
        }
        $parcel = $found[0];
        $theirs = SameParcel::amount($parcel);
        // The day before as well: some shops post the photo after booking.
        $recent = $parcel->createdAt === null || $parcel->createdAt->format('Y-m-d') >= $posted->subDay()->format('Y-m-d');

        if ($recent && $theirs === $row->amount) {
            $row->update(['state' => LabelParcel::ALREADY, 'package_number' => $parcel->tracking, 'reason' => null]);

            return true;
        }
        $row->update(['package_number' => $parcel->tracking]);
        $this->leave($row, $recent
            ? "The DMS has {$parcel->tracking} for this phone with COD {$theirs}, and the label says {$row->amount}."
            : "The DMS has {$parcel->tracking} for this phone from ".$parcel->createdAt->format('j M').'. Is this a second parcel?');

        return false;
    }

    /**
     * Read back what was sent. Only a parcel seen in the list counts as entered.
     *
     * @param  Collection<int, LabelParcel>  $rows
     */
    private function settle(Collection $rows, string $notThere): int
    {
        $entered = 0;
        foreach ($rows as $row) {
            $found = SameParcel::byPhone($row->phones(), $this->listOf($row), $this->day($row->posted_at)->subDay());
            // A digit the DMS dropped or changed would hide it from its own phone.
            $parcel = $found[0] ?? SameParcel::byName((string) $row->customer_name, $row->amount, $this->listOf($row), $this->local);
            if ($parcel === null) {
                $this->leave($row, $notThere.' Look in the DMS before entering it by hand.');

                continue;
            }
            $row->update(['package_number' => $parcel->tracking]);
            // Somebody typed it in the same minutes.
            if (count($found) > 1) {
                $this->leave($row, 'It is in the DMS twice: '.implode(' and ', array_column($found, 'tracking')).'. Cancel one there.');

                continue;
            }
            $wrong = $this->differs($row, $parcel);
            if ($wrong !== []) {
                $this->leave($row, "It is in the DMS as {$parcel->tracking}, but the ".implode(' and ', $wrong).' there differs. Correct it in the DMS.');

                continue;
            }
            $row->update(['state' => LabelParcel::ENTERED, 'reason' => null, 'entered_at' => $this->now]);
            $entered++;
        }

        return $entered;
    }

    /** @return list<string> what the DMS has differently */
    private function differs(LabelParcel $row, StatusReportPackage $parcel): array
    {
        $wrong = [];
        if (! in_array($row->phone, SameParcel::phones($parcel), true)) {
            $wrong[] = 'phone';
        }
        if (SameParcel::amount($parcel) !== $row->amount) {
            $wrong[] = 'COD';
        }
        $outside = $row->side === PlaceAnswer::OUTSIDE;
        if ($parcel->area !== '' && str_contains(strtolower($parcel->area), 'inside') === $outside) {
            $wrong[] = 'inside or outside valley';
        } elseif ($outside && ($how = $this->dms->howItGoes($parcel)) !== null && $how['town_id'] !== '') {
            if ($how['town_id'] !== $row->town_id) {
                $wrong[] = 'town';
            }
            if ($how['delivery_type'] !== $row->delivery_type) {
                $wrong[] = 'home or branch delivery';
            }
        }

        return $wrong;
    }

    /** Nothing is entered. What would have been is compared with what the office typed. */
    private function practise(LabelEntrySetting $setting): string
    {
        $would = LabelParcel::where('company_id', $setting->company_id)->where('state', LabelParcel::READY)
            ->update(['state' => LabelParcel::WOULD]);
        $end = CarbonImmutable::now()->addMinutes(self::MAX_MINUTES);
        $compared = 0;

        foreach ($this->rows($setting, LabelParcel::WOULD)->whereNull('compared') as $row) {
            if (CarbonImmutable::now()->gte($end)) {
                break;
            }
            $since = $this->day($row->posted_at)->subDay();
            $theirs = $this->recentOf($row, $setting);
            $parcel = SameParcel::byPhone($row->phones(), $theirs, $since)[0] ?? $this->almost($row, $row->amount, $theirs, $since);
            $row->looked_at = $this->now;
            if ($parcel === null) {
                // The office may still be typing. After two days it isn't coming.
                if ($row->posted_at->lt($this->now->subDays(2))) {
                    $row->compared = ['found' => false, 'differs' => []];
                }
                $row->save();

                continue;
            }
            $row->update([
                'package_number' => $parcel->tracking,
                'compared' => ['found' => true, 'differs' => $this->differs($row, $parcel)],
            ]);
            $compared++;
        }

        return "Practice, nothing entered. {$would} would have been, {$compared} compared with the DMS.";
    }

    private function parcel(LabelEntrySetting $setting, LabelParcel $row): NewParcel
    {
        $outside = $row->side === PlaceAnswer::OUTSIDE;

        return new NewParcel(
            vendorId: (string) $row->client->dms_vendor_id,
            branchId: (string) $setting->branch_id,
            name: (string) ($row->customer_name ?: 'Customer'),
            phone: (string) $row->phone,
            secondPhone: $row->second_phone,
            address: (string) $row->address,
            amount: (int) $row->amount,
            remarks: $row->reading()->note,
            fromId: $outside ? $setting->from_location_id : null,
            townId: $outside ? $row->town_id : null,
            deliveryType: $outside ? $row->delivery_type : null,
        );
    }

    /** @return Collection<int, LabelParcel> oldest first */
    private function rows(LabelEntrySetting $setting, string $state): Collection
    {
        return LabelParcel::with('client')->where('company_id', $setting->company_id)->where('state', $state)
            ->orderBy('posted_at')->orderBy('bag')->get();
    }

    /** @return list<StatusReportPackage> the client's parcels, read once a run */
    private function listOf(LabelParcel $row): array
    {
        $vendor = (string) $row->client->dms_vendor_id;

        return $vendor === '' ? [] : $this->lists[$vendor] ??= $this->dms->parcelsOf(
            $vendor, $this->local->subDays(self::SAME_PHONE_DAYS + 2), $this->local,
        );
    }

    /**
     * Everybody's parcels in one go: fewer questions to the DMS than a list for
     * each client. Not what decides whether one is entered, which asks afresh.
     *
     * @return list<StatusReportPackage>
     */
    private function everybodys(): array
    {
        return $this->everybodys ??= $this->dms->parcels($this->local->subDays(self::LOOK_DAYS + 1), $this->local);
    }

    /** @return list<StatusReportPackage> the client's parcels of the last days */
    private function recentOf(LabelParcel $row, LabelEntrySetting $setting): array
    {
        if ($this->byClient === []) {
            foreach ($this->everybodys() as $parcel) {
                $this->byClient[VendorName::key($parcel->vendor)][] = $parcel;
            }
        }

        return $this->byClient[VendorName::key($this->clientName($row, $setting))] ?? [];
    }

    /** The name as the DMS has it now: its list says whose a parcel is by name. */
    private function clientName(LabelParcel $row, LabelEntrySetting $setting): ?string
    {
        return $setting->list('vendors')[$row->client->dms_vendor_id ?? ''] ?? $row->client->dms_vendor_name;
    }

    private function leave(LabelParcel $row, string $why): void
    {
        $row->update(['state' => LabelParcel::STAFF, 'reason' => mb_substr($why, 0, 500)]);
    }

    private function day(\DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone($this->local->getTimezone())->startOfDay();
    }

    /** A group that was just given its client: its labels are decided again. */
    public static function askAgain(LabelClient $client): void
    {
        LabelParcel::where('label_client_id', $client->id)->where('state', LabelParcel::STAFF)
            ->whereNull('package_number')->where('posted_at', '>=', now()->subHours(self::TOO_OLD_HOURS))
            ->update(['state' => LabelParcel::FRESH, 'reason' => null, 'compared' => null, 'looked_at' => null]);
    }
}

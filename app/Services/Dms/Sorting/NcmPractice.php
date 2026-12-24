<?php

namespace App\Services\Dms\Sorting;

use App\Models\DmsStatusReport;
use App\Models\DmsSyncConfig;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\NcmDispatch;
use App\Models\ParcelSortingSetting;
use App\Services\Dms\LabelEntry\DmsForm;
use App\Services\Dms\LabelEntry\PlaceAnswer;
use App\Services\Dms\LabelEntry\PlaceRule;
use App\Services\Dms\StatusReport\StatusReportReader;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Picks the outside-valley parcels the app would send with NCM without asking
 * anybody, and keeps score against what the team did.
 *
 * Practice only. Giving a parcel to NCM in the DMS makes a real order at NCM,
 * so it is not built until its request has been tried with the owner's yes.
 *
 * How a client's parcels go is the rule the WhatsApp labels use, so there is
 * one place to say that a client sends outside parcels some other way.
 */
final class NcmPractice
{
    public const OFF = 'off';

    public const PRACTICE = 'practice';

    private const COURIER = 'NCM';

    /** How long a parcel is followed before it is given up on. */
    private const FOLLOW_DAYS = 14;

    public function __construct(private readonly StatusReportReader $reader, private readonly DmsForm $form) {}

    /** @param ?\DateTimeInterface $before the run before this one */
    public function run(ParcelSortingSetting $setting, CarbonImmutable $local, ?\DateTimeInterface $before = null): ?string
    {
        if ($setting->ncm_mode !== self::PRACTICE) {
            return null;
        }

        $company = (string) $setting->company_id;
        $today = $local->toDateString();
        $config = (new DmsStatusReport(['company_id' => $company]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');

        $waiting = $this->reader->outsideNotYetSent($config, $local);
        $this->follow($company, $config, array_map(fn ($p) => $p->tracking, $waiting), $local, $before);

        $places = PlaceRule::forTowns($this->towns($company, $config));
        $away = $this->sentAnotherWay($company);
        $known = NcmDispatch::where('company_id', $company)->pluck('tracking')->flip();
        $room = $setting->ncm_daily_limit
            - NcmDispatch::where('company_id', $company)->whereDateOn('day', $today)->count();
        $picked = $unsure = $other = 0;

        foreach ($waiting as $p) {
            if ($known->has($p->tracking)) {
                continue;
            }
            if (isset($away[VendorName::key($p->vendor)])) {
                $other++;

                continue;
            }
            $place = $places->decide($p->address);
            if ($place->side !== PlaceAnswer::OUTSIDE) {
                $unsure++;

                continue;
            }
            if ($picked >= $room) {
                continue;
            }
            NcmDispatch::create([
                'company_id' => $company, 'tracking' => $p->tracking,
                'vendor_name' => $p->vendor ?: null, 'town' => $place->town, 'day' => $today,
            ]);
            $picked++;
        }

        $note = "Practice: {$picked} it would have sent with NCM, {$unsure} with an unclear address, {$other} of clients that use another way.";
        $setting->update(['ncm_note' => $note]);

        return $note;
    }

    /** What the team did with the ones picked before. */
    private function follow(string $company, DmsSyncConfig $config, array $stillWaiting, CarbonImmutable $local, ?\DateTimeInterface $before): void
    {
        $open = NcmDispatch::where('company_id', $company)->whereNull('went')
            ->whereDateFrom('day', $local->subDays(self::FOLLOW_DAYS)->toDateString())
            ->whereNotIn('tracking', $stillWaiting)->get();
        if ($open->isEmpty()) {
            return;
        }

        // They left since the last run, so the DMS changed them since then. The
        // courier's whole list is about two pages a day, and a page takes the
        // panel half a minute, so no further back than that.
        $from = $local->subDay();
        if ($before !== null && $before < $from) {
            $from = CarbonImmutable::instance($before)->max($local->subDays(self::FOLLOW_DAYS));
        }
        $sent = array_flip(array_map(fn ($p) => $p->tracking,
            $this->reader->sentWith($config, self::COURIER, $from, $local)));
        foreach ($open as $row) {
            $row->update(['went' => isset($sent[$row->tracking]) ? NcmDispatch::NCM : NcmDispatch::OTHER]);
        }
    }

    /** @return array<string, string> the DMS form's towns, read once and kept with the labels' lists */
    private function towns(string $company, DmsSyncConfig $config): array
    {
        $labels = LabelEntrySetting::for($company);
        if ($labels->list('towns') === []) {
            $this->form->open($config);
            $labels->fill(['form_lists' => $this->form->lists()])->save();
        }

        return $labels->list('towns');
    }

    /**
     * Clients whose outside parcels are not NCM's, or are left to a person.
     * One with several groups counts when any of them says so.
     *
     * @return array<string, true>
     */
    private function sentAnotherWay(string $company): array
    {
        return LabelClient::where('company_id', $company)->whereNotNull('dms_vendor_name')
            ->where(fn ($q) => $q->where('outside_by_ncm', false)->orWhere('by_hand', true))
            ->pluck('dms_vendor_name')->mapWithKeys(fn ($name) => [VendorName::key($name) => true])->all();
    }

    /**
     * The last 14 days.
     *
     * @return array{picked: int, checked: int, same: int, different: list<array<string, mixed>>, note: ?string}
     */
    public function score(string $companyId): array
    {
        $rows = NcmDispatch::where('company_id', $companyId)
            ->whereDateFrom('day', now()->subDays(self::FOLLOW_DAYS)->toDateString())
            ->orderByDesc('day')->orderBy('tracking')->get();
        $different = $rows->where('went', NcmDispatch::OTHER);

        return [
            'picked' => $rows->count(),
            'checked' => $rows->whereNotNull('went')->count(),
            'same' => $rows->where('went', NcmDispatch::NCM)->count(),
            'different' => $different->take(50)->map(fn ($r) => [
                'tracking' => $r->tracking, 'day' => $r->day->toDateString(), 'vendor' => $r->vendor_name, 'town' => $r->town,
            ])->values()->all(),
            'note' => ParcelSortingSetting::for($companyId)->ncm_note,
        ];
    }
}

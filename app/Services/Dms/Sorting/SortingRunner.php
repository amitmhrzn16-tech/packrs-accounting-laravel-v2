<?php

namespace App\Services\Dms\Sorting;

use App\Models\DmsStatusReport;
use App\Models\ParcelSortingSetting;
use App\Models\SortedParcel;
use App\Services\Dms\StatusReport\StatusReportReader;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sorts when it is time to, and posts the day's list once.
 *
 * Called every five minutes. Hourly through the working day is enough: the
 * office hands parcels out once, at about 2 PM, and each read asks a slow
 * panel for a few hundred rows.
 */
class SortingRunner
{
    private const EVERY_MINUTES = 55;

    private const FROM = '09:00';

    private const UNTIL = '19:00';

    public function __construct(
        private readonly StatusReportReader $reader,
        private readonly ParcelSorter $sorter,
        private readonly DispatchPractice $dispatch,
        private readonly NcmPractice $ncm,
    ) {}

    /** @return list<string> what was done, a line each */
    public function work(CarbonImmutable $now): array
    {
        $done = [];
        foreach (ParcelSortingSetting::with('company')->where('enabled', true)->get() as $setting) {
            $local = $now->setTimezone($setting->company->timezoneName());

            try {
                if ($this->due($setting, $local)) {
                    $done[] = $this->sort($setting, $now);
                }
                if ($this->postDue($setting, $local)) {
                    $this->post($setting, $local);
                    $done[] = 'Posted to Slack.';
                }
            } catch (\Throwable $e) {
                Log::warning('Parcel sorting failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
                $setting->update(['last_run_note' => mb_substr($e->getMessage(), 0, 500)]);
                $done[] = 'Failed: '.$e->getMessage();
            }
        }

        return $done;
    }

    private function due(ParcelSortingSetting $setting, CarbonImmutable $local): bool
    {
        if ($setting->run_requested_at !== null) {
            return true;
        }
        $time = $local->format('H:i');
        if ($time < self::FROM || $time > self::UNTIL) {
            return false;
        }
        $last = $setting->last_run_at;

        return $last === null
            || $last->lte($local->subMinutes(self::EVERY_MINUTES))
            // The post should not go out on an hour-old list.
            || ($this->postDue($setting, $local) && $last->lte($local->subMinutes(10)));
    }

    private function sort(ParcelSortingSetting $setting, CarbonImmutable $now): string
    {
        // First, so a read that fails waits its turn instead of trying every
        // five minutes against a panel that is already struggling.
        $before = $setting->last_run_at;
        $setting->update(['run_requested_at' => null, 'last_run_at' => $now]);

        $config = (new DmsStatusReport(['company_id' => $setting->company_id]))->dmsConfig()
            ?? throw new RuntimeException('No DMS connection is set up for this company.');

        $local = $now->setTimezone($setting->company->timezoneName());
        $counts = $this->sorter->sort($setting->company, $this->reader->notYetSorted($config, $local), $now);

        $note = array_sum($counts)." parcels read: {$counts['home']} to their own rider, {$counts['cover']} covered, "
            ."{$counts['wait']} waiting, {$counts['person']} for a person.";
        if ($picked = $this->dispatch->run($setting, $local)) {
            $note .= " Practice: {$picked} it would have given to a rider by itself.";
        }
        $setting->update(['last_run_note' => $note]);

        // After the sort is stored: a failure here must not lose it.
        try {
            $this->ncm->run($setting, $local, $before);
        } catch (\Throwable $e) {
            Log::warning('NCM practice failed', ['company' => $setting->company_id, 'error' => $e->getMessage()]);
            $setting->update(['ncm_note' => mb_substr('Stopped: '.$e->getMessage(), 0, 500)]);
        }

        return $note;
    }

    private function postDue(ParcelSortingSetting $setting, CarbonImmutable $local): bool
    {
        $at = $local->setTimeFromTimeString($setting->slack_at);

        return $setting->slack_enabled
            && $setting->slack_posted_on?->toDateString() !== $local->toDateString()
            && $local->gte($at) && $local->lt($at->addHours(2));
    }

    private function post(ParcelSortingSetting $setting, CarbonImmutable $local): void
    {
        $token = DmsStatusReport::where('company_id', $setting->company_id)->first()?->slack_bot_token;
        if (blank($token) || blank($setting->slack_channel_id)) {
            throw new RuntimeException('The Slack post needs the bot token from Settings and a channel.');
        }

        $today = $local->toDateString();
        $parcels = SortedParcel::with(['staff:id,name', 'area:id,name'])
            ->where('company_id', $setting->company_id)->where('is_open', true)
            ->whereDateOn('sorted_for', $today)->orderBy('booked_on')->get();
        $away = array_column(RidersIn::on($setting->company, $today)->away, 'name');

        // Marked first: twice in the channel is worse than once too few, and
        // a failure is written on the settings card.
        $setting->update(['slack_posted_on' => $today]);
        (new SlackBot($token, $setting->slack_channel_id))
            ->post(SortingMessage::build($setting->company, $today, $parcels, $away));
    }
}

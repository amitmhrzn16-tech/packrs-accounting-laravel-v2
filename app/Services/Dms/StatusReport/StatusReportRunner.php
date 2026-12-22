<?php

namespace App\Services\Dms\StatusReport;

use App\Models\DmsStatusReport;
use App\Models\DmsStatusReportFollowup;
use App\Models\DmsStatusReportRun;
use App\Slack\SlackBot;
use App\Slack\SlackBotException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Sends the DMS status report when it is due, and keeps at it when it fails.
 *
 * Called every minute. A slot becomes a run; a run is tried, and tried again
 * a few minutes later if the DMS or Slack was not there, and ends as posted,
 * skipped or failed. Every one of those is a row somebody can look at.
 *
 * Two things must never happen twice, posting and forgetting:
 *
 *  - What was built is stored before the first message goes, with a count of
 *    how many Slack has taken, so a retry finishes the report instead of
 *    starting it over in the channel.
 *  - What is still open is only written down once the whole report is out, so
 *    a change nobody was told about is still a change next time.
 */
class StatusReportRunner
{
    /** A run that has said nothing for this long was killed, not slow. */
    private const STUCK_AFTER_MINUTES = 40;

    /** Slack takes about one message a second per channel. */
    private const BETWEEN_MESSAGES_MS = 1200;

    /** How far back to look for the last report. */
    private const LOOK_BACK_DAYS = 7;

    public function __construct(
        private readonly StatusReportReader $reader,
        private readonly StatusReportChecks $checks,
        private readonly StatusReportMessages $messages,
        private readonly StatusReportPdf $pdf,
        private readonly StatusReportHistory $history,
    ) {}

    /** Make a run for every slot that is due and does not have one. */
    public function schedule(CarbonImmutable $now): void
    {
        $reports = DmsStatusReport::with('company')->where('enabled', true)->get();

        foreach ($reports as $report) {
            foreach ($report->dueSlots($now) as $slot) {
                DmsStatusReportRun::firstOrCreate(
                    ['report_id' => $report->id, 'slot_at' => $slot->utc()],
                    ['status' => DmsStatusReportRun::QUEUED],
                );
            }
        }
    }

    /** @return DmsStatusReportRun[] the runs worked on, as they ended up */
    public function work(CarbonImmutable $now): array
    {
        $runs = DmsStatusReportRun::query()
            ->where(fn ($q) => $q
                ->where('status', DmsStatusReportRun::QUEUED)
                ->orWhere(fn ($q) => $q->where('status', DmsStatusReportRun::RETRYING)->where('next_attempt_at', '<=', $now->utc()))
                ->orWhere(fn ($q) => $q->where('status', DmsStatusReportRun::RUNNING)
                    ->where('started_at', '<=', $now->utc()->subMinutes(self::STUCK_AFTER_MINUTES))))
            ->orderBy('slot_at')
            ->get();

        foreach ($runs as $run) {
            $this->attempt($run);
        }

        return $runs->all();
    }

    private function attempt(DmsStatusReportRun $run): void
    {
        $report = $run->report;

        if ($run->status === DmsStatusReportRun::RUNNING && $run->attempts > count(DmsStatusReportRun::RETRY_AFTER)) {
            $this->finish($run, DmsStatusReportRun::FAILED, 'Stopped part-way every time it was tried. '
                .'The server may be ending long jobs.');

            return;
        }

        // Taken by comparing with what we read, so two processes cannot both have it.
        $taken = DmsStatusReportRun::whereKey($run->id)
            ->where('status', $run->status)->where('attempts', $run->attempts)
            ->update([
                'status' => DmsStatusReportRun::RUNNING,
                'attempts' => $run->attempts + 1,
                'started_at' => now(),
                'next_attempt_at' => null,
            ]);
        if ($taken === 0) {
            return;
        }
        $run->refresh();

        // Switched off between the slot and now: a retry does not outlive the switch.
        if (! $report->enabled && ! $run->manual) {
            $this->finish($run, DmsStatusReportRun::SKIPPED, 'The report was switched off.');

            return;
        }

        try {
            $this->send($run, $report);
        } catch (\Throwable $e) {
            $this->failed($run, $report, $e);
        }
    }

    private function send(DmsStatusReportRun $run, DmsStatusReport $report): void
    {
        if (blank($report->slack_bot_token)) {
            throw new RuntimeException('No Slack bot token is saved.');
        }
        $bot = new SlackBot($report->slack_bot_token, $report->channelId());

        if ($run->outbox === null) {
            if ($this->alreadyThere($bot, $run, $report)) {
                return;
            }
            $this->build($run, $report);
        }

        // Looked for again: reading the DMS takes minutes, and so does waiting
        // to retry, which is long enough for the Mac to have posted.
        if ($run->sent === 0 && $this->alreadyThere($bot, $run, $report)) {
            return;
        }

        $outbox = $run->outbox;
        foreach (array_slice($outbox['messages'], $run->sent) as $n => $message) {
            if ($n > 0) {
                Sleep::for(self::BETWEEN_MESSAGES_MS)->milliseconds();
            }
            $bot->post($message);
            $run->increment('sent');
        }

        $this->remember($report, array_map(fn ($i) => new StatusReportFollowup(
            tracking: $i['tracking'],
            flaggedStatus: $i['status'],
            since: new CarbonImmutable($i['since']),
            by: $i['by'],
            url: $i['url'],
        ), $outbox['open']));

        // The report is out. A PDF that will not attach is worth a note, not
        // the whole report again.
        $note = null;
        try {
            $bot->upload($outbox['pdf_name'], (string) base64_decode($outbox['pdf']), ':page_facing_up: Detailed report (PDF)');
        } catch (SlackBotException $e) {
            $note = 'Posted without the PDF. '.$e->getMessage();
        }

        $this->finish($run, DmsStatusReportRun::POSTED, $note);
    }

    /** Read the DMS and store what is to be sent. */
    private function build(DmsStatusReportRun $run, DmsStatusReport $report): void
    {
        if (! config('services.dms.live_sync')) {
            throw new RuntimeException('Reading the DMS is switched off on this server (DMS_LIVE_SYNC_ENABLED).');
        }
        $config = $report->dmsConfig()
            ?? throw new RuntimeException('No DMS login is saved for this company. Add it under DMS Sync.');

        $now = CarbonImmutable::now($report->company->timezoneName());
        $before = $report->followups()->get()->map(fn (DmsStatusReportFollowup $f) => new StatusReportFollowup(
            tracking: $f->tracking,
            flaggedStatus: $f->status,
            since: $f->since->toImmutable(),
            by: (string) $f->set_by,
            url: (string) $f->url,
        ))->all();

        $read = $this->reader->read($config, array_map(fn ($f) => $f->tracking, $before), $now);
        $result = $this->checks->run($read['packages'], $before, $now, $read['not_asked']);

        $run->update([
            'scanned' => $result->scanned,
            'counts' => [
                'not_warehoused' => count($result->notWarehoused),
                'out_for_delivery' => count($result->outForDelivery),
                'changed' => count($result->changed),
                'open' => count($result->open),
            ],
            'outbox' => [
                'messages' => $this->messages->build($result),
                'pdf_name' => StatusReportPdf::filename($result),
                'pdf' => base64_encode($this->pdf->render($result)),
                'open' => array_map(fn (StatusReportFollowup $i) => [
                    'tracking' => $i->tracking,
                    'status' => $i->flaggedStatus,
                    'since' => $i->since->format(DATE_ATOM),
                    'by' => $i->by,
                    'url' => $i->url,
                ], $result->open),
            ],
        ]);
    }

    /**
     * Whether this slot's report is in the channel already.
     *
     * Also catches up on a newer report than our own last one, whoever posted
     * it, so "changed" always means changed since the last report people saw.
     * On the very first run that is the Mac mini's latest.
     *
     * A channel we may not read is not a reason to stay silent: the report
     * goes out, and "Check connection" on the settings card names the missing
     * permission. A report that broke off half way does not count as there.
     */
    private function alreadyThere(SlackBot $bot, DmsStatusReportRun $run, DmsStatusReport $report): bool
    {
        try {
            $latest = $this->history->latest($bot->historySince(now()->subDays(self::LOOK_BACK_DAYS)));
        } catch (SlackBotException $e) {
            if ($e->reason !== 'missing_scope') {
                throw $e;
            }

            return false;
        }

        if ($latest === null) {
            return false;
        }

        $newer = $report->followups_at === null || $latest['at'] > $report->followups_at;
        if ($newer && $latest['open'] !== null) {
            $this->remember($report, $latest['open'], CarbonImmutable::instance($latest['at']));
        }

        if ($run->manual || ! $latest['complete'] || $latest['at'] < $run->slot_at) {
            return false;
        }

        $this->finish($run, DmsStatusReportRun::SKIPPED, 'Already in the channel, so it was not posted again.');

        return true;
    }

    /** @param StatusReportFollowup[] $open */
    private function remember(DmsStatusReport $report, array $open, ?CarbonImmutable $at = null): void
    {
        DB::transaction(function () use ($report, $open, $at) {
            $known = $report->followups()->get()->keyBy(fn ($f) => 'p:'.$f->tracking);
            $keep = [];

            foreach ($open as $item) {
                $old = $known->get('p:'.$item->tracking);
                $same = $old && StatusReportParser::key($old->status) === StatusReportParser::key($item->flaggedStatus);
                $since = CarbonImmutable::instance($item->since)->utc();

                $keep[] = $report->followups()->updateOrCreate(['tracking' => $item->tracking], [
                    'status' => $item->flaggedStatus,
                    'set_by' => $item->by ?: ($same ? $old->set_by : null),
                    'url' => $item->url ?: $old?->url,
                    // A time read back from Slack is rounded ("13d"); ours is not.
                    'since' => $same && $old->since < $since ? $old->since : $since,
                ])->id;
            }

            $report->followups()->whereNotIn('id', $keep)->delete();
            $report->forceFill(['followups_at' => $at ?? now()])->save();
        });
    }

    private function failed(DmsStatusReportRun $run, DmsStatusReport $report, \Throwable $e): void
    {
        $note = mb_substr($e->getMessage(), 0, 1000);
        Log::warning('DMS status report failed', ['run' => $run->id, 'attempt' => $run->attempts, 'error' => $note]);

        $wait = DmsStatusReportRun::RETRY_AFTER[$run->attempts - 1] ?? null;
        if ($wait !== null) {
            $run->update([
                'status' => DmsStatusReportRun::RETRYING,
                'next_attempt_at' => now()->addMinutes($wait),
                'note' => $note,
            ]);

            return;
        }

        $this->finish($run, DmsStatusReportRun::FAILED, $note);

        // Said in the channel too, where people are waiting for it. If Slack
        // is what failed this goes nowhere, and the run above is the record.
        if ($e instanceof SlackBotException || blank($report->slack_bot_token)) {
            return;
        }
        try {
            (new SlackBot($report->slack_bot_token, $report->channelId()))->post(['text' => ':rotating_light: The '
                .$run->slot_at->setTimezone($report->company->timezoneName())->format('H:i')
                .' DMS report could not be made: the DMS could not be read after '.$run->attempts
                .' tries. The reason is in the accounting app under Settings → Integrations.']);
        } catch (SlackBotException) {
            // Recorded on the run already.
        }
    }

    private function finish(DmsStatusReportRun $run, string $status, ?string $note = null): void
    {
        $run->update([
            'status' => $status,
            'note' => $note,
            'finished_at' => now(),
            'next_attempt_at' => null,
            'outbox' => null,
        ]);
    }
}

<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\MoneyFeed;
use App\Models\StatementFile;
use App\Services\Banking\StatementFile as Reader;
use App\Slack\SlackBot;
use App\Slack\SlackBotException;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Picks up bank statements people drop in one Slack channel.
 *
 * A statement goes where an upload on Bank Reconciliation puts it, and a line
 * already there is not added again. It adds no income or expense.
 *
 * Anybody in the channel can drop a file, so one is taken only when it proves
 * itself: its balances add up, and it is plain which account it is for. The bot
 * answers under the file, without an amount, so whoever sent it knows.
 */
class SlackStatements
{
    public const SCOPES = [
        'channels:history' => 'see the files in the channel',
        'files:read' => 'open them',
        'chat:write' => 'answer under them',
    ];

    /** How far back it looks each time. A file is read once, however often it is seen. */
    private const LOOK_BACK_DAYS = 3;

    private const LARGEST = 10 * 1024 * 1024;

    private const TRIES = 5;

    public function __construct(private readonly StatementInbox $inbox) {}

    /** @return int files dealt with */
    public function read(MoneyFeed $feed): int
    {
        $token = $feed->token();
        if ($token === null || blank($feed->slack_channel_id)) {
            throw new RuntimeException('Slack needs a bot token and a channel.');
        }
        // Before looking, so a file sent too early is not turned away for good.
        if (! BankAccount::where('company_id', $feed->company_id)->exists()) {
            $feed->update(['note' => 'Add the bank account under Bank Reconciliation first. Then it reads what is waiting in Slack.']);

            return 0;
        }
        $bot = new SlackBot($token, $feed->slack_channel_id);
        $known = StatementFile::where('company_id', $feed->company_id)->where('status', '!=', StatementFile::TRYING)->pluck('slack_file_id')->flip();

        $done = 0;
        foreach ($this->files($bot, now()->subDays(self::LOOK_BACK_DAYS)) as $file) {
            if (! $known->has($file['id'])) {
                $this->one($feed, $bot, $file);
                $done++;
            }
        }
        $feed->update(['heard_at' => now(), 'note' => null]);

        return $done;
    }

    /** @return list<array<string, mixed>> what people put in the channel or under a message, oldest first */
    private function files(SlackBot $bot, \DateTimeInterface $since): array
    {
        $files = [];
        foreach ($bot->historySince($since) as $message) {
            $all = ($message['reply_count'] ?? 0) > 0 ? $bot->thread((string) $message['ts']) : [$message];
            foreach ($all as $m) {
                // A bot's own files, the DMS report among them, are not statements.
                if (isset($m['bot_id']) || ! isset($m['user'])) {
                    continue;
                }
                foreach ($m['files'] ?? [] as $f) {
                    if (isset($f['id']) && ($f['mode'] ?? '') !== 'tombstone' && in_array(self::type($f), Reader::TYPES, true)) {
                        $files[$f['id']] = $f + ['ts' => (string) $m['ts'], 'under' => (string) ($m['thread_ts'] ?? $m['ts']), 'by' => (string) $m['user']];
                    }
                }
            }
        }
        usort($files, fn ($a, $b) => $a['ts'] <=> $b['ts']);

        return $files;
    }

    private function one(MoneyFeed $feed, SlackBot $bot, array $file): void
    {
        $row = StatementFile::firstOrNew(['company_id' => $feed->company_id, 'slack_file_id' => $file['id']]);
        $row->fill([
            'name' => mb_substr((string) ($file['name'] ?? 'statement'), 0, 255), 'uploaded_by' => mb_substr($file['by'], 0, 40),
            'posted_at' => CarbonImmutable::createFromTimestampUTC((int) $file['ts']), 'attempts' => (int) $row->attempts + 1,
        ]);

        try {
            if (($file['is_external'] ?? false) || (int) ($file['size'] ?? 0) > self::LARGEST) {
                throw new RuntimeException('It is larger than 10 MB, or only a link to somewhere else.');
            }
            $contents = $bot->download((string) ($file['url_private_download'] ?? $file['url_private'] ?? ''), self::LARGEST);
            $row->fill($this->inbox->put($feed, (string) $row->name, self::type($file), $contents) + ['status' => StatementFile::READ, 'note' => null]);
            $answer = $row->added > 0
                ? "Read. {$row->added} new ".($row->added === 1 ? 'line' : 'lines').', '.self::days($row).($row->already_there ? ". {$row->already_there} were already there." : '.')
                : 'Read. All of it was already there, '.self::days($row).'.';
        } catch (SlackBotException $e) {
            // Slack's trouble, not the file's: try again next time, and say so on the page meanwhile.
            $gaveUp = $row->attempts >= self::TRIES;
            $row->fill(['status' => $gaveUp ? StatementFile::REFUSED : StatementFile::TRYING, 'note' => $e->getMessage()])->save();
            if (! $gaveUp) {
                return;
            }
            $answer = 'I could not get this file from Slack. Please upload it under Bank Reconciliation.';
        } catch (RuntimeException $e) {
            $row->fill(['status' => StatementFile::REFUSED, 'note' => mb_substr($e->getMessage(), 0, 500)]);
            $answer = 'I could not use this file. '.$e->getMessage().' Nothing was added.';
        }
        // Kept first, so an answer that fails does not have the file read again.
        $row->save();

        try {
            $bot->post(['text' => strtr($answer, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']), 'thread_ts' => $file['under']]);
        } catch (SlackBotException) {
            // It is read either way, and the page says so.
        }
    }

    private static function type(array $file): string
    {
        return strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    }

    private static function days(StatementFile $row): string
    {
        [$from, $to] = [$row->from_day->format('j M'), $row->to_day->format('j M')];

        return $from === $to ? $from : "{$from} to {$to}";
    }
}

<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\MoneyFeed;
use App\Models\StatementFile;
use App\Services\Banking\AccountHeading;
use App\Services\Banking\BankMatchService;
use App\Services\Banking\StatementFile as Reader;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The bank statements CorporatePAY mails, handed in by the script in that
 * mailbox. Each is read once. It finds its bank account, or adds it from what
 * the statement says, and marks the lines that are certain. Anything else stays
 * a suggestion, and no entry is changed. One with no account to go to waits,
 * and is asked for again after an account changes, or the day after.
 */
class MailStatements
{
    public function __construct(private readonly StatementInbox $inbox, private readonly BankMatchService $matches, private readonly AccountHeading $headings) {}

    /**
     * @param  list<string>  $ids
     * @return list<string> those still to be sent
     */
    public function wanted(MoneyFeed $feed, array $ids): array
    {
        $known = StatementFile::where('company_id', $feed->company_id)
            ->whereIn('slack_file_id', array_map(fn ($id) => StatementFile::MAILED.$id, $ids))->get()->keyBy('slack_file_id');
        $changed = BankAccount::where('company_id', $feed->company_id)->max('updated_at');

        return array_values(array_filter($ids, function (string $id) use ($known, $changed) {
            $row = $known[StatementFile::MAILED.$id] ?? null;

            return $row === null
                || ($row->status === StatementFile::TRYING && ($row->updated_at->lt(now()->subDay())
                    || ($changed !== null && CarbonImmutable::parse($changed)->gte($row->updated_at))));
        }));
    }

    /** @param array{id: string, at: string, name: string, data: string, subject?: ?string} $file */
    public function take(MoneyFeed $feed, array $file): StatementFile
    {
        $row = StatementFile::firstOrNew(['company_id' => $feed->company_id, 'slack_file_id' => StatementFile::MAILED.$file['id']]);
        if ($row->exists && $row->status !== StatementFile::TRYING) {
            return $row;
        }
        $row->fill(['name' => $file['name'], 'posted_at' => CarbonImmutable::parse($file['at'])->utc(), 'attempts' => (int) $row->attempts + 1]);

        try {
            $type = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $contents = base64_decode($file['data'], true);
            if ($contents === false || ! in_array($type, Reader::TYPES, true)) {
                throw new RuntimeException('It is not a PDF, Excel or CSV file.');
            }
            // "Account Statement (Some Bank Limited)": the PDF itself does not name its bank.
            preg_match('/\(([^()]{3,100})\)/', (string) ($file['subject'] ?? ''), $bank);
            $did = $this->inbox->put($feed, $file['name'], $type, $contents, trim($bank[1] ?? '') ?: AccountHeading::NAMELESS);
            $ends = substr((string) $did['account']->account_number, -4);
            $row->fill($did + ['status' => StatementFile::READ, 'note' => $did['new_account'] ? "The account ending {$ends} was added from this statement." : null]);
            $row->matched = $this->mark($did);
            $this->headings($feed);
        } catch (NoSuchBankAccount $e) {
            $row->fill(['status' => StatementFile::TRYING, 'note' => $e->getMessage().' It is read by itself after that.']);
        } catch (RuntimeException $e) {
            $row->fill(['status' => StatementFile::REFUSED, 'note' => mb_substr($e->getMessage(), 0, 500)]);
        }
        // Also when nothing changed, so the time of this try is kept.
        $row->exists ? $row->touch() : $row->save();

        return $row;
    }

    /** Ties each account to its heading in the books, where that is plain. At every look, so one that was unclear is settled as entries are matched. */
    public function headings(MoneyFeed $feed): void
    {
        try {
            BankAccount::where('company_id', $feed->company_id)->get()->each(fn (BankAccount $account) => $this->headings->settle($account));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The statement is in either way, so trouble here is told to the log and not to the mailbox. */
    private function mark(array $did): int
    {
        try {
            return $this->matches->markCertain($did['account'], CarbonImmutable::parse($did['from_day']), CarbonImmutable::parse($did['to_day']));
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }
}

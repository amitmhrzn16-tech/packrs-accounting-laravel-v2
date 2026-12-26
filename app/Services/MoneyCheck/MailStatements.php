<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\MoneyFeed;
use App\Models\StatementFile;
use App\Services\Banking\StatementFile as Reader;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The bank statements CorporatePAY mails, handed in by the script in that
 * mailbox. Each is read once. One that came before its bank account was in the
 * app is asked for again after an account is added or changed.
 */
class MailStatements
{
    public function __construct(private readonly StatementInbox $inbox) {}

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
                || ($row->status === StatementFile::TRYING && $changed !== null && CarbonImmutable::parse($changed)->gte($row->updated_at));
        }));
    }

    /** @param array{id: string, at: string, name: string, data: string} $file */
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
            $row->fill($this->inbox->put($feed, $file['name'], $type, $contents) + ['status' => StatementFile::READ, 'note' => null]);
        } catch (NoSuchBankAccount $e) {
            $row->fill(['status' => StatementFile::TRYING, 'note' => $e->getMessage().' It is read by itself after you add it.']);
        } catch (RuntimeException $e) {
            $row->fill(['status' => StatementFile::REFUSED, 'note' => mb_substr($e->getMessage(), 0, 500)]);
        }
        // Also when nothing changed, so the time of this try is kept.
        $row->exists ? $row->touch() : $row->save();

        return $row;
    }
}

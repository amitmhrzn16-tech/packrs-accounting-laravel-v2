<?php

namespace App\Services\MoneyCheck;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\MoneyFeed;
use App\Services\Banking\StatementFile as Reader;
use App\Services\Banking\StatementLines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Takes in a bank statement nobody uploaded by hand, from Slack or a mail.
 *
 * It goes where an upload on Bank Reconciliation puts it, and a line already
 * there is not added again. It is taken only when it proves itself: its
 * balances add up, and it is plain which account it is for. What stops it is
 * thrown as a RuntimeException in words for the person who sent it.
 */
class StatementInbox
{
    public function __construct(private readonly Reader $reader, private readonly StatementLines $lines) {}

    /**
     * @param  ?string  $bank  the bank that sent it, when the way it came is good enough to add its account
     * @return array{import_batch_id: ?string, added: int, already_there: int, from_day: string, to_day: string, account: BankAccount, new_account: bool}
     */
    public function put(MoneyFeed $feed, string $name, string $type, string $contents, ?string $bank = null): array
    {
        $disk = Storage::disk('local');
        $path = 'imports/slack-'.bin2hex(random_bytes(12)).".{$type}";
        $disk->put($path, $contents);

        $kept = false;
        try {
            if ($this->reader->isLocked($disk->path($path))) {
                throw new RuntimeException('It is locked with a password. Save a copy without the password and send that.');
            }
            try {
                $read = $this->reader->read($disk->path($path), $type);
            } catch (\Throwable $e) {
                // What a library says about a broken file helps nobody, and may name a path.
                throw $e instanceof RuntimeException && ! $e instanceof \PhpOffice\PhpSpreadsheet\Exception
                    ? $e : new RuntimeException('It can not be opened as a bank statement.');
            }
            if ($read['header_row'] === null || $read['lines'] === []) {
                throw new RuntimeException('I found no table with dates and amounts in it. I can read the statement as PDF from CorporatePAY, or as Excel or CSV.');
            }
            $latest = max(array_column($read['lines'], 'date'));
            if ($latest > $feed->company->today()->toDateString()) {
                throw new RuntimeException('It has lines dated in the future.');
            }
            if (! Reader::addsUp($read['lines'])) {
                throw new RuntimeException('Its amounts do not add up to its own balance, so a line may be missing. The PDF from CorporatePAY is the safest.');
            }

            $result = DB::transaction(function () use ($feed, $name, $type, $path, $read, $bank, $latest, &$kept) {
                try {
                    $account = $this->account($feed->company_id, $read['account'], $read['top']);
                } catch (NoSuchBankAccount $e) {
                    $account = $bank === null ? null : $this->add($feed->company, $bank, $read['account'], $read['about']);
                    if ($account === null) {
                        throw $e;
                    }
                }
                $batch = ImportBatch::create([
                    'company_id' => $feed->company_id, 'file_name' => $name, 'file_type' => $type, 'file_url' => $path,
                    'imported_by' => $feed->enabled_by ?? $feed->company->created_by_id, 'imported_at' => now(),
                ]);
                $did = $this->lines->add($account, $batch, $read['lines']);
                $kept = $did['added'] > 0;
                if (! $kept) {
                    $batch->delete();
                }

                return $did + ['import_batch_id' => $kept ? $batch->id : null,
                    'from_day' => min(array_column($read['lines'], 'date')), 'to_day' => $latest,
                    'account' => $account, 'new_account' => $account->wasRecentlyCreated];
            });
        } catch (\Throwable $e) {
            $kept = false;
            throw $e;
        } finally {
            if (! $kept) {
                $disk->delete($path);
            }
        }

        return $result;
    }

    /**
     * The account a PDF describes, when it is this company's own. Statements of
     * a sister company can reach the same mailbox, so the holder's name decides.
     */
    private function add(Company $company, string $bank, ?string $number, array $about): ?BankAccount
    {
        $plain = fn (?string $name) => preg_replace('/[^a-z0-9]/', '', preg_replace('/\b(private|pvt|limited|ltd|p|the)\b/', ' ', strtolower((string) $name)));
        $holder = $plain($about['holder']);
        if ($number === null || $holder === '' || ! in_array($holder, [$plain($company->name), $plain($company->legal_name)], true)) {
            return null;
        }
        if (BankAccount::where('account_number', $number)->exists()) {
            throw new RuntimeException('The account ending '.substr($number, -4).' is under another company here.');
        }

        return BankAccount::create([
            'company_id' => $company->id, 'account_name' => $about['holder'], 'account_number' => $number, 'bank_name' => $bank,
            'branch' => $about['branch'], 'account_type' => stripos((string) $about['type'], 'saving') === false ? 'current' : 'savings',
            // What was in it before the books began is not on a statement.
            'opening_balance' => 0,
        ]);
    }

    /** Never guessed. A PDF prints its account, and a sheet does above its table; with one account there is no question. */
    private function account(string $companyId, ?string $number, string $top): BankAccount
    {
        $accounts = BankAccount::where('company_id', $companyId)->get();
        if ($accounts->isEmpty()) {
            throw new NoSuchBankAccount('Add the bank account under Bank Reconciliation first.');
        }
        $digits = fn (BankAccount $a) => preg_replace('/\D/', '', (string) $a->account_number);
        if ($number !== null) {
            // The whole number when the app has it. Somebody may have typed only its end.
            $whole = $accounts->filter(fn ($a) => $digits($a) === $number);
            $fits = $whole->isNotEmpty() ? $whole : $accounts->filter(fn ($a) => strlen($digits($a)) >= 4
                && strlen($digits($a)) < strlen($number) && str_ends_with($number, $digits($a)));
            if ($fits->count() !== 1) {
                throw new NoSuchBankAccount('It is for the account ending '.substr($number, -4).', and no bank account here has that number.');
            }

            return $fits->first();
        }
        $fits = $accounts->filter(fn ($a) => strlen($digits($a)) >= 6 && str_contains(preg_replace('/[\s-]/', '', $top), $digits($a)));
        if ($fits->count() === 1) {
            return $fits->first();
        }
        if ($accounts->count() === 1) {
            return $accounts->first();
        }
        throw new RuntimeException('I can not tell which bank account it is for. Send the PDF from CorporatePAY, or upload it under Bank Reconciliation.');
    }
}

<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\PaymentMethod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds which heading in the books, a payment method, a bank account is.
 *
 * Two things can say so: the bank's name, when the mail gave one, and the
 * entries its lines were matched to, which already carry a heading. They must
 * point at one heading and not disagree. Otherwise a person is asked.
 *
 * It ties the two together and gives an account without a name the heading's.
 * No entry is moved, and no balance changes: those go by the heading alone.
 */
class AccountHeading
{
    /** What an account is called when its bank is not known. */
    public const NAMELESS = 'Bank';

    /** Enough matched entries to go by, and nearly all of them the same. */
    private const ENTRIES = 20;

    private const SHARE = .9;

    /** The heading this account is tied to, if any. */
    public function of(BankAccount $account): ?PaymentMethod
    {
        return PaymentMethod::where('company_id', $account->company_id)->where('bank_account_id', $account->id)->orderBy('id')->first();
    }

    /** @return Collection<int, PaymentMethod> headings that could be a bank account and are not another one's */
    public function choices(string $companyId): Collection
    {
        return PaymentMethod::where('company_id', $companyId)->where('is_active', true)->whereNull('bank_account_id')->orderBy('label')->get()
            ->reject(fn (PaymentMethod $m) => preg_match(BankMatchService::NOT_A_BANK, $m->key.' '.$m->label) || $this->words($m->label) === [])->values();
    }

    /** Ties the account once. What a person chose, or undid, stands. */
    public function settle(BankAccount $account): void
    {
        $heading = $this->of($account);
        if ($heading === null && $account->heading_set_at === null && ($heading = $this->find($account)) !== null) {
            $heading->update(['bank_account_id' => $account->id]);
            $account->heading_set_at = now();
        }
        if ($heading !== null && $account->bank_name === self::NAMELESS) {
            $account->bank_name = $heading->label;
        }
        if ($account->isDirty()) {
            $account->save();
        }
    }

    private function find(BankAccount $account): ?PaymentMethod
    {
        $choices = $this->choices($account->company_id);
        $used = $this->used($account);
        $most = $used->sortDesc()->keys()->first();
        $byEntries = $used->sum() >= self::ENTRIES && $used->max() >= self::SHARE * $used->sum() ? $choices->firstWhere('key', $most) : null;
        if ($account->bank_name === self::NAMELESS) {
            return $byEntries;
        }

        $named = $choices->filter(fn (PaymentMethod $m) => $this->sameName($m->label, (string) $account->bank_name));

        return $named->count() === 1 && ($byEntries === null || $byEntries->is($named->first())) ? $named->first() : null;
    }

    /** @return Collection<string, int> payment method → matched entries that carry it */
    private function used(BankAccount $account): Collection
    {
        $matched = fn (string $kind) => DB::table('bank_match_entries')->join('bank_matches', 'bank_matches.id', '=', 'bank_match_entries.bank_match_id')
            ->where('bank_matches.bank_account_id', $account->id)->where('entry_type', $kind);
        $count = fn ($query, string $column) => $query->whereNotNull($column)->groupBy($column)->selectRaw("{$column} as method, count(*) as times")->pluck('times', 'method');

        $sums = collect($count($matched('cod_cashout')->join('cod_cashouts', 'cod_cashouts.id', '=', 'entry_id')->where('payment_method', '!=', 'mixed'), 'payment_method'));
        foreach (['from_method', 'to_method'] as $side) {
            foreach ($count($matched('contra')->join('contra_entries', 'contra_entries.id', '=', 'entry_id'), $side) as $method => $times) {
                // The other side of a transfer is the cash or the wallet it came from.
                if (! preg_match(BankMatchService::NOT_A_BANK, $method)) {
                    $sums[$method] = ($sums[$method] ?? 0) + $times;
                }
            }
        }

        // Plain "bank" does not say which one.
        return $sums->filter(fn ($times, string $method) => $this->words(str_replace('_', ' ', $method)) !== []);
    }

    private function sameName(string $a, string $b): bool
    {
        [$a, $b] = [$this->words($a), $this->words($b)];

        return $a !== [] && $b !== [] && (array_diff($a, $b) === [] || array_diff($b, $a) === []);
    }

    /** @return list<string> what tells one bank from another */
    private function words(string $name): array
    {
        return array_values(array_diff(preg_split('/[^a-z0-9]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY),
            ['bank', 'limited', 'ltd', 'pvt', 'private', 'the', 'of', 'nepal', 'account', 'cheque']));
    }
}

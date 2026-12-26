<?php

namespace App\Services\OnlineOrders;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\OnlinePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Banking\BankMatchService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bank pays a shop's Fonepay in lumps, a few a day, and the statement shows
 * only those. The same money must not be in the books as a lump and as single
 * payments too.
 *
 * What is paid from 3 PM on comes with the next day's first lump. What is paid
 * before 10 AM, and from then to 3 PM, makes that day's other two.
 */
class BankLumps
{
    private const TEXT = '/fone ?pay|fpqr/i';

    public function __construct(private readonly BankMatchService $matches) {}

    /** @return string bank day and which lump of it */
    public static function lump(CarbonImmutable $paid): string
    {
        return match (true) {
            $paid->hour >= 15 => $paid->addDay()->toDateString().' 1',
            $paid->hour < 10 => $paid->toDateString().' 2',
            default => $paid->toDateString().' 3',
        };
    }

    /**
     * Marks payments whose lump somebody already entered from the statement.
     *
     * @param  Collection<int, OnlinePayment>  $payments  every payment of the days concerned
     */
    public function coverWhatIsEntered(string $companyId, Collection $payments): void
    {
        $lumps = $this->lumps($payments)->filter(fn (Collection $l) => $l->every(fn (OnlinePayment $p) => ! $p->entryIds() && ! $p->covered_by));
        if ($lumps->isEmpty()) {
            return;
        }
        $days = $lumps->keys()->map(fn ($k) => substr($k, 0, 10));
        $used = OnlinePayment::where('company_id', $companyId)->whereNotNull('covered_by')->pluck('covered_by')->all();
        $entered = Transaction::where('company_id', $companyId)->where('type', 'income')->where('status', '!=', 'rejected')
            ->where('source', '!=', OnlineOrderBooks::SOURCE)->whereNotIn('id', $used)
            ->whereDateFrom('date', $days->min())->whereDateUpTo('date', $days->max())
            ->get(['id', 'date', 'amount', 'particulars'])
            ->filter(fn (Transaction $t) => preg_match(self::TEXT, (string) $t->particulars))->keyBy('id');

        foreach ($lumps as $key => $lump) {
            $entry = $entered->first(fn (Transaction $t) => $t->date->toDateString() === substr($key, 0, 10)
                && abs((float) $t->amount - $lump->sum('amount')) < .01);
            if ($entry) {
                $entered->forget($entry->id);
                OnlinePayment::whereIn('id', $lump->pluck('id'))->update(['covered_by' => $entry->id]);
                $lump->each(fn (OnlinePayment $p) => $p->covered_by = $entry->id);
            }
        }
    }

    /** Matches the statement's open Fonepay lines to the payments entered one by one. Returns how many. */
    public function matchLines(string $companyId, User $by, ?string $only = null): int
    {
        $lines = BankTransaction::where('company_id', $companyId)->where('is_matched', false)->where('credit', '>', 0)
            ->whereNotNull('bank_account_id')->when($only, fn ($q) => $q->whereKey($only))
            ->orderBy('date')->orderBy('created_at')->get()
            ->filter(fn (BankTransaction $l) => preg_match(self::TEXT, (string) $l->description));
        if ($lines->isEmpty()) {
            return 0;
        }

        $matched = DB::table('bank_match_entries')->select('entry_id')->where('entry_type', 'income');
        $payments = OnlinePayment::where('company_id', $companyId)
            ->where('paid_at', '>=', CarbonImmutable::parse($lines->min('date'))->subDay()->startOfDay())
            ->where('paid_at', '<', CarbonImmutable::parse($lines->max('date'))->addDay()->startOfDay())
            ->get();
        // Only a lump whose every payment is an entry still in the books, and on no line yet.
        $live = Transaction::whereIn('id', $payments->flatMap(fn (OnlinePayment $p) => $p->entryIds()))->where('status', '!=', 'rejected')
            ->whereNotIn('id', $matched)->pluck('id')->flip();
        $lumps = $this->lumps($payments)->filter(fn (Collection $l) => $l->every(fn (OnlinePayment $p) => $p->entryIds() && $live->has($p->entryIds())));

        $done = 0;
        foreach ($lines as $line) {
            $key = $lumps->search(fn (Collection $l, string $key) => substr($key, 0, 10) === $line->date->toDateString()
                && abs($l->sum('amount') - (float) $line->credit) < .01);
            if ($key === false) {
                continue;
            }
            $result = $this->matches->confirm(BankAccount::findOrFail($line->bank_account_id), [[
                'lines' => [$line->id],
                'entries' => $lumps[$key]->flatMap(fn (OnlinePayment $p) => $p->entryIds())->map(fn (string $id) => ['type' => 'income', 'id' => $id])->values()->all(),
            ]], $by);
            $lumps->forget($key);
            $done += $result['confirmed'];
        }

        return $done;
    }

    /** @param Collection<int, OnlinePayment> $payments @return Collection<string, Collection<int, OnlinePayment>> */
    private function lumps(Collection $payments): Collection
    {
        return $payments->groupBy(fn (OnlinePayment $p) => self::lump(CarbonImmutable::parse($p->paid_at)));
    }
}

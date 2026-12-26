<?php

namespace App\Services\MoneyCheck;

use App\Models\MoneyFeed;
use App\Models\PaymentMail;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Reads payment mails that a mailbox's own script sends in, each payment once.
 *
 *   Fonepay       "Received Rs.500 from 981****000 for RRN 100000000001, ravi."
 *   CorporatePAY  a transfer was started, by whom and for how much. No payee
 *   CorporatePAY  a batch failed, with its number and remark
 *
 * Fonepay mails one payment two or three times, with the same RRN. A started
 * transfer has no number of its own, so there the mail is what is counted.
 */
class PaymentMails
{
    /** Fonepay went quiet for longer than any night or Saturday. Then the mails are missing, not the money. */
    private const QUIET_HOURS = 28;

    /**
     * @param  list<array{id: string, at: string, text: string}>  $mails
     * @return array{new: int, known: int, unreadable: int}
     */
    public function store(MoneyFeed $feed, array $mails): array
    {
        $did = ['new' => 0, 'known' => 0, 'unreadable' => 0];
        foreach ($mails as $mail) {
            $said = $feed->kind === MoneyFeed::FONEPAY ? self::fonepay($mail['text']) : self::corporatePay($mail['text'], $mail['id']);
            if ($said === null) {
                $did['unreadable']++;

                continue;
            }
            $at = CarbonImmutable::parse($mail['at'])->utc();
            $row = PaymentMail::firstOrCreate(
                ['company_id' => $feed->company_id, 'kind' => $said['kind'], 'reference' => $said['reference']],
                $said + ['at' => $at],
            );
            $did[$row->wasRecentlyCreated ? 'new' : 'known']++;
            // The first of its mails is the one that came with the payment.
            if (! $row->wasRecentlyCreated && $at->lt($row->at)) {
                $row->update(['at' => $at]);
            }
        }

        return $did;
    }

    /** @return ?array{kind: string, reference: string, amount: float, party: string, remark: ?string} */
    public static function fonepay(string $text): ?array
    {
        if (! preg_match('/Received Rs\.?\s*([\d,]+(?:\.\d+)?)\s+from\s+(\S+)\s+for\s+RRN\s+([A-Za-z0-9]{4,40})\s*,?\s*(.*?)\s*\.?\s*Download:/i', self::plain($text), $m)) {
            return null;
        }

        return [
            'kind' => PaymentMail::FONEPAY, 'reference' => $m[3], 'amount' => self::money($m[1]),
            'party' => mb_substr($m[2], 0, 100), 'remark' => mb_substr($m[4], 0, 255) ?: null,
        ];
    }

    /** @return ?array<string, mixed> */
    public static function corporatePay(string $text, string $id): ?array
    {
        $text = self::plain(str_replace('*', '', $text));
        if (preg_match('/Batch Id:\s*(\S+)\s+Total Failed Transaction:\s*(\d+)\s+Total Failed Transaction Amount:\s*NRs\.?\s*([\d,]+(?:\.\d+)?)\s*(?:Remarks:\s*(.*?)\s*)?(?:For More Information|$)/i', $text, $m)) {
            return [
                'kind' => PaymentMail::FAILED, 'reference' => mb_substr($m[1], 0, 100), 'amount' => self::money($m[3]),
                'remark' => mb_substr($m[4] ?? '', 0, 255) ?: null, 'payments' => min(65535, (int) $m[2]),
            ];
        }
        if (preg_match('/initiated by\s+(.{1,100}?)\s+using CORPORATEPAY.*?Transaction Type:\s*(.{1,60}?)\s*Payment Channel:\s*(.{1,60}?)\s*Transaction Amount:\s*NRs\.?\s*([\d,]+(?:\.\d+)?)/i', $text, $m)) {
            return [
                'kind' => PaymentMail::STARTED, 'reference' => mb_substr($id, 0, 100), 'amount' => self::money($m[4]),
                'party' => $m[1], 'remark' => $m[2], 'channel' => $m[3],
            ];
        }

        return null;
    }

    /**
     * The days Fonepay's mails speak for, on the company's clock.
     *
     * Its mails have stopped for a day and more while people went on paying.
     * The days around such a silence are left out, whole.
     *
     * @param  Collection<int, CarbonInterface>  $times  of the payments, oldest first
     * @return list<array{from: string, to: string}>
     */
    public static function covered(Collection $times, ?CarbonInterface $readTo, string $timezone): array
    {
        if ($times->isEmpty()) {
            return [];
        }
        $day = fn (CarbonInterface $t) => CarbonImmutable::parse($t)->setTimezone($timezone)->startOfDay();
        $ends = $times->values()->all();
        $last = end($ends);
        $stillComing = $readTo !== null && $readTo->gte($last) && $last->diffInHours($readTo, true) <= self::QUIET_HOURS;

        $stretches = [];
        $from = $day($ends[0]);
        foreach ($ends as $i => $time) {
            $next = $ends[$i + 1] ?? null;
            if ($next !== null && $time->diffInHours($next, true) <= self::QUIET_HOURS) {
                continue;
            }
            $to = $next === null && $stillComing ? $day($readTo) : $day($time)->subDay();
            if ($to->gte($from)) {
                $stretches[] = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
            }
            $from = $next !== null ? $day($next)->addDay() : $from;
        }

        return $stretches;
    }

    /** A mail's body reads differently as text and as a table. Only its words count. */
    private static function plain(string $text): string
    {
        return trim(preg_replace('/[\s|#\x{00A0}]+/u', ' ', $text) ?? '');
    }

    private static function money(string $figure): float
    {
        return round((float) str_replace(',', '', $figure), 2);
    }
}

<?php

namespace App\Services\OnlineOrders;

use Carbon\CarbonImmutable;

/** One mail from Fonepay as one payment. Fonepay sends one for each. */
final class FonepayMail
{
    public const SENDER = 'noreply@fonepay.com';

    /**
     * @param  array{from?: string, sent_at?: string, text?: string}  $mail
     * @return array{reference: string, paid_at: string, amount: float, payer: string, remark: string}|null null when it isn't one we can read
     */
    public static function read(array $mail, string $timezone): ?array
    {
        $from = strtolower((string) ($mail['from'] ?? ''));
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($mail['text'] ?? '')));
        if (! preg_match('/(?:^|<)'.preg_quote(self::SENDER, '/').'>?$/', $from)
            || ! preg_match('/Received Rs\.?\s?([\d,]+(?:\.\d+)?) from (\S+) for RRN ([A-Za-z0-9]+), ?(.*?)\. Download:/u', $text, $m)) {
            return null;
        }

        return [
            'reference' => mb_substr($m[3], 0, 60),
            'paid_at' => CarbonImmutable::parse($mail['sent_at'])->setTimezone($timezone)->format('Y-m-d H:i:s'),
            'amount' => (float) str_replace(',', '', $m[1]),
            'payer' => mb_substr($m[2], 0, 30),
            'remark' => mb_substr(trim($m[4]), 0, 255),
        ];
    }
}

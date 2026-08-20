<?php

namespace App\Support;

use App\Models\CodCashout;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Sequential settlement document numbers, `CO-{year}-{00001}` per company.
 *
 * Derived from the highest number already issued for that company and year
 * rather than a row count — a deleted cashout must not let the next one reuse
 * a number somebody has already quoted.
 *
 * Two operators settling at the same instant can still read the same maximum,
 * so the caller retries on the unique constraint. The alternative is a locking
 * table, which is a lot of machinery for a document nobody issues in bulk.
 */
class CashoutInvoiceNumber
{
    private const PREFIX = 'CO';

    private const ATTEMPTS = 5;

    /** Assign a number if the cashout hasn't got one, and save it. */
    public static function assign(CodCashout $cashout): void
    {
        if (filled($cashout->invoice_no)) {
            return;
        }

        $year = $cashout->date
            ? $cashout->date->format('Y')
            : now()->format('Y');

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = self::next($cashout->company_id, $year, $attempt);

            try {
                $cashout->forceFill(['invoice_no' => $candidate])->saveQuietly();

                return;
            } catch (UniqueConstraintViolationException) {
                // Somebody took it between our read and our write. Try the next.
                continue;
            }
        }
    }

    /**
     * The next free number, offset by how many times we've collided.
     */
    private static function next(string $companyId, string $year, int $offset = 0): string
    {
        $prefix = self::PREFIX.'-'.$year.'-';

        $highest = CodCashout::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('invoice_no', 'like', $prefix.'%')
            ->orderByDesc('invoice_no')
            ->value('invoice_no');

        $sequence = $highest
            ? (int) substr($highest, strlen($prefix))
            : 0;

        return sprintf('%s%05d', $prefix, $sequence + 1 + $offset);
    }
}

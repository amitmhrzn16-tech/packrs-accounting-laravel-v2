<?php

namespace App\Support;

use App\Models\ExpenseVoucher;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Sequential voucher numbers, `EV-{year}-{00001}` per company.
 *
 * Same shape and same reasoning as CashoutInvoiceNumber: derived from the
 * highest number already issued rather than a row count, so a deleted voucher
 * never lets the next one reuse a number somebody has already been handed on
 * paper. Two people raising a voucher at the same instant can read the same
 * maximum, so a collision retries with the next number rather than failing
 * the request.
 */
class ExpenseVoucherNumber
{
    private const PREFIX = 'EV';

    private const ATTEMPTS = 5;

    public static function assign(ExpenseVoucher $voucher): void
    {
        if (filled($voucher->voucher_no)) {
            return;
        }

        $year = $voucher->date
            ? $voucher->date->format('Y')
            : now()->format('Y');

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = self::next($voucher->company_id, $year, $attempt);

            try {
                $voucher->forceFill(['voucher_no' => $candidate])->saveQuietly();

                return;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }
    }

    private static function next(string $companyId, string $year, int $offset = 0): string
    {
        $prefix = self::PREFIX.'-'.$year.'-';

        $highest = ExpenseVoucher::withTrashed()
            ->where('company_id', $companyId)
            ->where('voucher_no', 'like', $prefix.'%')
            ->orderByDesc('voucher_no')
            ->value('voucher_no');

        $sequence = $highest
            ? (int) substr($highest, strlen($prefix))
            : 0;

        return sprintf('%s%05d', $prefix, $sequence + 1 + $offset);
    }
}

<?php

namespace App\Services\Dms\Invoices;

use App\Models\CodCashout;

/**
 * The DMS invoice numbers in a cashout's reference.
 *
 * The team has always typed them there: "27722", or "27039/27037" where one
 * payment covered two invoices. Nothing else in the field is a number on its
 * own, so a reference counts only when it is numbers and separators
 * throughout. "DMS-2026-09-01-acme" and a cheque's text are not invoices.
 */
final class InvoiceNumbers
{
    /** @return list<string> */
    public static function in(?string $reference): array
    {
        $reference = trim((string) $reference);
        if (! preg_match('~^\d{3,8}(?:\s*[/,&+]\s*\d{3,8})*$~', $reference)) {
            return [];
        }
        preg_match_all('~\d+~', $reference, $found);

        return array_values(array_unique($found[0]));
    }

    /** @param  list<string>  $numbers */
    public static function join(array $numbers): string
    {
        return implode('/', array_values(array_unique($numbers)));
    }

    /**
     * The cashout that already pays one of these invoices, if there is one.
     * A rejected cashout pays nothing.
     *
     * @param  list<string>  $numbers
     */
    public static function paidBy(string $companyId, array $numbers, ?string $except = null): ?CodCashout
    {
        foreach ($numbers as $number) {
            $found = CodCashout::where('company_id', $companyId)
                ->where('status', '!=', 'cancelled')
                ->where('reference_no', 'like', "%{$number}%")
                ->when($except, fn ($q) => $q->whereKeyNot($except))
                ->get()
                ->first(fn (CodCashout $c) => in_array($number, self::in($c->reference_no), true));
            if ($found) {
                return $found;
            }
        }

        return null;
    }
}

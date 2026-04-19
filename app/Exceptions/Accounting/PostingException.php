<?php

namespace App\Exceptions\Accounting;

use RuntimeException;

class PostingException extends RuntimeException
{
    public static function unbalanced(string $debit, string $credit): self
    {
        return new self("Journal entry is not balanced. Debit total: {$debit}, Credit total: {$credit}.");
    }

    public static function emptyLines(): self
    {
        return new self('Journal entry must contain at least two lines.');
    }

    public static function invalidLine(int $lineNo): self
    {
        return new self("Line #{$lineNo} must have either a debit OR a credit, not both, and it must be non-zero.");
    }

    public static function periodLocked(string $date): self
    {
        return new self("Fiscal period covering {$date} is locked.");
    }

    public static function noPeriodForDate(string $date): self
    {
        return new self("No fiscal period exists for date {$date}. Create a fiscal year first.");
    }

    public static function accountNotFound(int $id): self
    {
        return new self("Account #{$id} does not exist or is inactive.");
    }

    public static function accountWrongCompany(int $id): self
    {
        return new self("Account #{$id} does not belong to this company.");
    }

    public static function immutable(): self
    {
        return new self('Journal entry has been posted and cannot be modified. Post a reversing entry instead.');
    }

    public static function alreadyReversed(): self
    {
        return new self('Journal entry has already been reversed.');
    }

    public static function notPosted(): self
    {
        return new self('Journal entry must be posted before it can be reversed.');
    }
}

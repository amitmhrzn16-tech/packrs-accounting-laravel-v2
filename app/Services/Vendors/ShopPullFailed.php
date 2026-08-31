<?php

namespace App\Services\Vendors;

use RuntimeException;

/**
 * The shop answered, and the answer was not usable.
 *
 * Carries the HTTP status so the event log can say 401 (the token is wrong or
 * expired — the common one) apart from 404 (the shop moved the endpoint) and
 * 500. A pull that only ever logged "failed" would make those look identical,
 * and they need different people to fix them.
 */
class ShopPullFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}

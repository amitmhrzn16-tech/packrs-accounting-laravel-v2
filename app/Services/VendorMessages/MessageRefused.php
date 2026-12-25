<?php

namespace App\Services\VendorMessages;

use RuntimeException;

/** A provider said no, in words somebody can act on and without the key in them. */
class MessageRefused extends RuntimeException
{
    /**
     * @param  bool  $everybody  true when the account is the trouble (key, balance, no answer),
     *                           so the next message would fail the same way
     */
    public function __construct(string $message, public readonly bool $everybody = false)
    {
        parent::__construct($message);
    }
}

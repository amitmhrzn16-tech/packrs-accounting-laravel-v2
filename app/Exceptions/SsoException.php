<?php

namespace App\Exceptions;

use RuntimeException;

class SsoException extends RuntimeException
{
    public function __construct(string $message, private int $status = 403)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}

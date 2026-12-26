<?php

namespace App\Services\MoneyCheck;

use RuntimeException;

/** The statement may be fine: the app has no account it could go to yet. */
class NoSuchBankAccount extends RuntimeException {}

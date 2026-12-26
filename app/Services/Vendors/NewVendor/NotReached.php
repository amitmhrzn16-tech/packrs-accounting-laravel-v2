<?php

namespace App\Services\Vendors\NewVendor;

use RuntimeException;

/** Nothing was sent, or it can't have been saved: safe to try again. */
final class NotReached extends RuntimeException {}

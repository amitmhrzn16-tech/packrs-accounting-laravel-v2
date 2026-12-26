<?php

namespace App\Services\Vendors\NewVendor;

use RuntimeException;

/** It was sent and no clear answer came: it may or may not be saved. */
final class NoAnswer extends RuntimeException {}

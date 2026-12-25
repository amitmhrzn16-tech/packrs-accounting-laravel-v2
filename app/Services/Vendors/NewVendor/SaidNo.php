<?php

namespace App\Services\Vendors\NewVendor;

use RuntimeException;

/** The system said no, so nothing was saved. Its own words are the message. */
final class SaidNo extends RuntimeException {}

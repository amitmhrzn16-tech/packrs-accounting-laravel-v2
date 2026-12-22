<?php

namespace App\Services\Ncm;

use RuntimeException;

/**
 * NCM turned this server away: a rejected sign-in, or its bot protection.
 *
 * Told apart from a slow or changed page because trying again does not help
 * and may cost the account. Whoever reads on a timer has to stop on these.
 */
class NcmRefused extends RuntimeException {}

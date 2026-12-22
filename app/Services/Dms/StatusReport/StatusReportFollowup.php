<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;

/**
 * A parcel somebody marked Call Not Received, Postponed or Cancelled.
 *
 * `newStatus` is set once it has moved on. `missing` means the DMS no longer
 * returns the parcel at all, which is not the same as not having been able to
 * ask: `package` is null for both, `missing` only for the first.
 */
final class StatusReportFollowup
{
    public function __construct(
        public readonly string $tracking,
        public readonly string $flaggedStatus,
        public readonly DateTimeImmutable $since,
        public readonly string $by = '',
        public readonly string $url = '',
        public readonly ?StatusReportPackage $package = null,
        public readonly ?string $newStatus = null,
        public readonly bool $good = false,
        public readonly bool $stale = false,
        public readonly bool $missing = false,
    ) {}
}

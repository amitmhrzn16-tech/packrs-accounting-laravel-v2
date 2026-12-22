<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;

/**
 * One parcel as the status report needs it.
 *
 * `statusBy`, `statusAt` and `remark` come from the parcel's own status log
 * (who set the status it has now, when, and what they wrote). They stay empty
 * for a parcel whose log was not opened.
 */
final class StatusReportPackage
{
    public string $statusBy = '';

    public ?DateTimeImmutable $statusAt = null;

    public string $remark = '';

    public function __construct(
        public readonly string $tracking,
        public readonly string $status,
        public readonly string $area = '',
        public readonly ?DateTimeImmutable $createdAt = null,
        public readonly string $vendor = '',
        public readonly string $customer = '',
        public readonly string $phone = '',
        public readonly string $address = '',
        public readonly string $amount = '',
        public readonly string $url = '',
    ) {}

    /** Status set, or created when that is all there is. */
    public function since(): ?DateTimeImmutable
    {
        return $this->statusAt ?? $this->createdAt;
    }
}

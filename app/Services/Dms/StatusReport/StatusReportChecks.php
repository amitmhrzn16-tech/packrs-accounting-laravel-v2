<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;

/**
 * The daily checks, as the Mac mini's notifier has run them since 8 Dec 2026:
 *
 *   1   inside valley, created 24 hours ago or more, not at Warehouse yet
 *   2   In Transit or Ready to Deliver for 12 hours or more
 *   3a  Call Not Received / Postponed / Cancelled last time, something else now
 *   3b  still Call Not Received / Postponed / Cancelled
 *
 * No I/O. What was open last time comes in, what is open now goes out.
 */
final class StatusReportChecks
{
    public const BEFORE_WAREHOUSE = ['ready to pick', 'pick up', 'picked', 'receive'];

    public const OUT = ['in transit', 'ready to deliver'];

    public const FOLLOW_UP = ['call not received', 'postponed', 'cancelled'];

    /** Good endings, matched on the start: "Invoiced # 27498", "Online Pay (Vendor)". */
    private const GOOD = ['delivered', 'verified', 'invoiced', 'online pay', 'return received', 'return complete'];

    private const BEFORE_WAREHOUSE_HOURS = 24;

    private const OUT_HOURS = 12;

    public const STALE_DAYS = 2;

    /**
     * @param  StatusReportPackage[]  $packages
     * @param  StatusReportFollowup[]  $openBefore
     * @param  string[]  $notAsked  parcels the DMS could not be asked about this time
     */
    public function run(array $packages, array $openBefore, DateTimeImmutable $now, array $notAsked = []): StatusReport
    {
        // Keys are prefixed because PHP turns an all-digit package id into an int.
        $byId = [];
        foreach ($packages as $package) {
            $byId['p:'.$package->tracking] = $package;
        }

        $notWarehoused = $out = $flagged = [];
        foreach ($byId as $package) {
            $status = StatusReportParser::key($package->status);

            if (in_array($status, self::BEFORE_WAREHOUSE, true)
                && StatusReportParser::key($package->area) === 'inside valley'
                && $this->olderThan($package, self::BEFORE_WAREHOUSE_HOURS, $now)) {
                $notWarehoused[] = $package;
            } elseif (in_array($status, self::OUT, true) && $this->olderThan($package, self::OUT_HOURS, $now)) {
                $out[] = $package;
            } elseif (in_array($status, self::FOLLOW_UP, true)) {
                $flagged['p:'.$package->tracking] = $package;
            }
        }

        $changed = $open = [];
        $before = [];
        foreach ($openBefore as $item) {
            $id = 'p:'.$item->tracking;
            $before[$id] = $item;

            if (isset($flagged[$id])) {
                continue; // still open, below
            }

            $package = $byId[$id] ?? null;
            if ($package === null) {
                $open[] = new StatusReportFollowup(
                    tracking: $item->tracking,
                    flaggedStatus: $item->flaggedStatus,
                    since: $item->since,
                    by: $item->by,
                    url: $item->url,
                    stale: $this->stale($item->since, $now),
                    missing: ! in_array($item->tracking, $notAsked, true),
                );

                continue;
            }

            $changed[] = new StatusReportFollowup(
                tracking: $item->tracking,
                flaggedStatus: $item->flaggedStatus,
                since: $item->since,
                by: $package->statusBy ?: $item->by,
                url: $package->url,
                package: $package,
                newStatus: $package->status,
                good: $this->good($package->status),
            );
        }

        foreach ($flagged as $id => $package) {
            $known = $before[$id] ?? null;
            $same = $known !== null
                && StatusReportParser::key($known->flaggedStatus) === StatusReportParser::key($package->status);

            // The DMS knows when it was really set; what we remember only
            // matters when it is older (postponed, tried again, postponed).
            $since = $package->statusAt ?? ($same ? $known->since : $now);
            if ($same && $known->since < $since) {
                $since = $known->since;
            }

            $open[] = new StatusReportFollowup(
                tracking: $package->tracking,
                flaggedStatus: $package->status,
                since: $since,
                by: $package->statusBy ?: ($same ? $known->by : ''),
                url: $package->url,
                package: $package,
                stale: $this->stale($since, $now),
            );
        }

        $oldest = fn (StatusReportPackage $a, StatusReportPackage $b) => ($a->since() ?? $now) <=> ($b->since() ?? $now);
        usort($notWarehoused, $oldest);
        usort($out, $oldest);
        usort($open, fn ($a, $b) => $a->since <=> $b->since);

        return new StatusReport($now, count($packages), $notWarehoused, $out, $changed, $open);
    }

    /** An unknown age is included rather than silently left out. */
    private function olderThan(StatusReportPackage $package, int $hours, DateTimeImmutable $now): bool
    {
        $since = $package->since();

        return $since === null || $now->getTimestamp() - $since->getTimestamp() >= $hours * 3600;
    }

    private function stale(DateTimeImmutable $since, DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $since->getTimestamp() >= self::STALE_DAYS * 86400;
    }

    private function good(string $status): bool
    {
        $status = StatusReportParser::key($status);
        foreach (self::GOOD as $good) {
            if ($status === $good || str_starts_with($status, $good.' ')) {
                return true;
            }
        }

        return false;
    }
}

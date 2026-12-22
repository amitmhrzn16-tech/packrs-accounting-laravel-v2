<?php

namespace App\Services\Dms\StatusReport;

use DateTimeImmutable;

/** What one check of the DMS found. */
final class StatusReport
{
    /**
     * @param  StatusReportPackage[]  $notWarehoused
     * @param  StatusReportPackage[]  $outForDelivery
     * @param  StatusReportFollowup[]  $changed
     * @param  StatusReportFollowup[]  $open
     */
    public function __construct(
        public readonly DateTimeImmutable $generatedAt,
        public readonly int $scanned,
        public readonly array $notWarehoused,
        public readonly array $outForDelivery,
        public readonly array $changed,
        public readonly array $open,
    ) {}

    /**
     * Rows per person, busiest first, then by name.
     *
     * @template T of StatusReportPackage|StatusReportFollowup
     *
     * @param  T[]  $rows
     * @return list<array{name: string, rows: T[]}>
     */
    public static function byPerson(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $name = $row instanceof StatusReportFollowup ? $row->by : $row->statusBy;
            $name = $name === '' ? '(not known)' : $name;
            $key = 'u:'.$name;
            $groups[$key] ??= ['name' => $name, 'rows' => []];
            $groups[$key]['rows'][] = $row;
        }

        $groups = array_values($groups);
        usort($groups, fn ($a, $b) => count($b['rows']) <=> count($a['rows'])
            ?: strcasecmp($a['name'], $b['name']));

        return $groups;
    }

    /** "24d", "19h" or "12m": how long ago, in whole units. */
    public static function age(?DateTimeImmutable $from, DateTimeImmutable $now): string
    {
        if ($from === null) {
            return '?';
        }

        $seconds = max(0, $now->getTimestamp() - $from->getTimestamp());

        return match (true) {
            $seconds < 3600 => intdiv($seconds, 60).'m',
            $seconds < 86400 => intdiv($seconds, 3600).'h',
            default => intdiv($seconds, 86400).'d',
        };
    }
}

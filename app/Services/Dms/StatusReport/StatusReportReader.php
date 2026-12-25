<?php

namespace App\Services\Dms\StatusReport;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Reads what the status report needs from the DMS admin, gently.
 *
 * One request at a time with a pause between them, and never more than a
 * hundred rows a page: several requests at once is what made the panel slow
 * and has taken it down before. Three searches, then one page per parcel for
 * its status log, because the list says neither who set a status nor when.
 */
class StatusReportReader
{
    private const PATH = '/dmsadmin/package';

    private const STATS_PATH = '/dmsadmin/dashboard/stats';

    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 30;

    private const INSIDE_VALLEY = '1';

    /**
     * The panel's status codes. Kept to one family per search: asked for codes
     * from both sides of 100 together, its filter lets everything through.
     */
    private const SEARCHES = [
        // Ready to Pick, Pick Up, Picked, Receive
        ['statuses' => ['1', '2', '3', '4'], 'days' => 30, 'logs' => false],
        // Ready to Deliver, In Transit
        ['statuses' => ['6', '8'], 'days' => 30, 'logs' => true],
        // Cancelled, Call Not Received, Postponed
        ['statuses' => ['102', '103', '104'], 'days' => 60, 'logs' => true],
    ];

    /** Ready to Pick, Pick Up, Picked, Receive, Warehouse */
    private const NOT_WITH_A_RIDER = ['1', '2', '3', '4', '5'];

    /** Between requests. */
    private const PAUSE_MS = 250;

    /** The whole read. Past this the panel is not coping, and pushing on makes it worse. */
    private const BUDGET_SECONDS = 1500;

    private ?PendingRequest $session = null;

    private DmsSyncConfig $config;

    private StatusReportParser $parser;

    private float $deadline = 0;

    public function __construct(private readonly ScrapingDmsClient $panel) {}

    /**
     * @param  string[]  $openBefore  package ids left open by the last report
     * @return array{packages: StatusReportPackage[], not_asked: string[]}
     */
    public function read(DmsSyncConfig $config, array $openBefore, DateTimeImmutable $now): array
    {
        $this->config = $config;
        $this->parser = new StatusReportParser($now->getTimezone());
        $this->deadline = microtime(true) + self::BUDGET_SECONDS;
        $this->session = $this->panel->openSession($config);

        $packages = $needLog = [];
        foreach (self::SEARCHES as $search) {
            $found = $this->search($search['statuses'], $now->modify("-{$search['days']} days"), $now);
            array_push($packages, ...$found);
            if ($search['logs']) {
                array_push($needLog, ...$found);
            }
        }

        // Parcels that were open last time and are in none of the searches now
        // have moved on, or are older than the searches reach.
        $seen = array_fill_keys(array_map(fn ($p) => 'p:'.$p->tracking, $packages), true);
        $notAsked = [];
        foreach ($openBefore as $tracking) {
            if (isset($seen['p:'.$tracking])) {
                continue;
            }
            try {
                $package = $this->find((string) $tracking);
            } catch (StatusReportPageException) {
                $notAsked[] = (string) $tracking;

                continue;
            }
            if ($package !== null) {
                $packages[] = $needLog[] = $package;
            }
        }

        $this->readLogs($needLog);

        return ['packages' => $packages, 'not_asked' => $notAsked];
    }

    /**
     * Inside-valley parcels no rider has yet: booked, picked up, received or
     * in the warehouse. The list only, no status logs, so it is a few pages.
     *
     * @return StatusReportPackage[]
     */
    public function notYetSorted(DmsSyncConfig $config, DateTimeImmutable $now, int $days = 14): array
    {
        $this->config = $config;
        $this->parser = new StatusReportParser($now->getTimezone());
        $this->deadline = microtime(true) + self::BUDGET_SECONDS;
        $this->session = $this->panel->openSession($config);

        return $this->search(self::NOT_WITH_A_RIDER, $now->modify("-{$days} days"), $now);
    }

    /**
     * Every inside-valley parcel booked on one day, whatever became of it.
     *
     * @return StatusReportPackage[]
     */
    public function bookedOn(DmsSyncConfig $config, DateTimeImmutable $day): array
    {
        // One sign-in for a run of days.
        if ($this->session === null || $this->config->isNot($config)) {
            $this->config = $config;
            $this->parser = new StatusReportParser($day->getTimezone());
            $this->session = $this->panel->openSession($config);
        }
        $this->deadline = microtime(true) + self::BUDGET_SECONDS;

        return $this->search([], $day, $day, ['match_with' => 'created']);
    }

    /**
     * Every parcel somebody changed on one day, inside the valley and outside.
     *
     * @return StatusReportPackage[]
     */
    public function changedOn(DmsSyncConfig $config, DateTimeImmutable $day): array
    {
        $this->signIn($config, $day);

        return $this->search([], $day, $day, ['match_with' => 'modified', 'package_type' => null]);
    }

    /**
     * The panel's riders, from the search form.
     *
     * @return array<string, string> the panel's id => name
     */
    public function riders(DmsSyncConfig $config, DateTimeImmutable $now): array
    {
        $this->signIn($config, $now);
        $page = $this->get($this->base().self::PATH, 'packages-list', ['action' => 'search', 'package_id' => 'none', 'limit' => 1]);

        return $this->parser->options($page, 'pickup_rider_id')
            ?: throw new RuntimeException('The DMS search form lists no riders, so the page may have changed.');
    }

    /**
     * Every inside-valley parcel booked on these days that one rider took.
     *
     * @param  string  $rider  the panel's id for the rider
     * @return StatusReportPackage[]
     */
    public function takenBy(DmsSyncConfig $config, string $rider, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->signIn($config, $to);

        return $this->search([], $from, $to, ['match_with' => 'created', 'pickup_rider_id' => $rider]);
    }

    /**
     * What the panel's own dashboard says of one day: one small answer, however
     * long ago the day was.
     *
     * @return array{booked: int, to_riders: int} booked that day, and set Ready to Deliver that day
     */
    public function dayCounts(DmsSyncConfig $config, DateTimeImmutable $day): array
    {
        $this->signIn($config, $day);
        $stats = json_decode($this->get($this->base().self::STATS_PATH, 'totalPackages', ['date' => $day->format('Y-m-d')]), true);
        if (! is_numeric($stats['totalPackages'] ?? null) || ! is_numeric($stats['totalReadyToDeliver'] ?? null)) {
            throw new StatusReportPageException('The DMS dashboard answered without its counts, so the page may have changed.');
        }

        return ['booked' => (int) $stats['totalPackages'], 'to_riders' => (int) $stats['totalReadyToDeliver']];
    }

    /**
     * The status log of some parcels, the newest entry first. One page each.
     *
     * @param  StatusReportPackage[]  $packages
     * @return array<string, list<array{by: string, status: string, remark: string, at: string}>> by tracking
     */
    public function logs(array $packages): array
    {
        $logs = [];
        foreach ($packages as $package) {
            $url = $this->detailUrl($package);
            $log = $url === null ? null : $this->parser->log($this->get($url, 'Package Status'));
            if ($log !== null) {
                $logs[$package->tracking] = $log;
            }
        }

        return $logs;
    }

    /** One sign-in for searches made one after the other. */
    private function signIn(DmsSyncConfig $config, DateTimeImmutable $now): void
    {
        if ($this->session === null || $this->config->isNot($config)) {
            $this->config = $config;
            $this->session = $this->panel->openSession($config);
        }
        $this->parser = new StatusReportParser($now->getTimezone());
        $this->deadline = microtime(true) + self::BUDGET_SECONDS;
    }

    /** @return StatusReportPackage[] */
    private function search(array $statuses, DateTimeImmutable $from, DateTimeImmutable $to, array $also = []): array
    {
        $found = [];
        $previous = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $rows = $this->list($also + [
                'action' => 'search',
                'package_type' => self::INSIDE_VALLEY,
                'package_status' => $statuses,
                'from_date' => $from->format('Y-m-d'),
                'to_date' => $to->format('Y-m-d'),
                'limit' => self::PAGE_SIZE,
                'page' => $page,
            ]);

            // Past the end the panel answers empty, or the last page again.
            $ids = array_map(fn ($p) => $p->tracking, $rows);
            if ($rows === [] || $ids === $previous) {
                break;
            }

            array_push($found, ...$rows);
            $previous = $ids;

            if (count($rows) < self::PAGE_SIZE) {
                break;
            }
        }

        return $found;
    }

    private function find(string $tracking): ?StatusReportPackage
    {
        foreach ($this->list(['action' => 'search', 'package_id' => $tracking]) as $package) {
            if ($package->tracking === $tracking) {
                return $package;
            }
        }

        return null;
    }

    /** @return StatusReportPackage[] */
    private function list(array $query): array
    {
        $url = $this->base().self::PATH;
        $packages = $this->parser->packages($this->get($url, 'packages-list', $query));

        if ($packages === null) {
            throw new StatusReportPageException('The DMS answered without its packages table, so the page may have changed.');
        }

        return $packages;
    }

    /** @param StatusReportPackage[] $packages */
    private function readLogs(array $packages): void
    {
        $failed = 0;
        foreach ($packages as $package) {
            $url = $this->detailUrl($package);
            try {
                if ($url === null || ! $this->parser->applyLog($package, $this->get($url, 'Package Status'))) {
                    $failed++;
                }
            } catch (StatusReportPageException) {
                $failed++;
            }
        }

        // One parcel without a name on it is a gap; a fifth of them is a
        // report that blames nobody and gets every age wrong.
        if ($failed > max(3, count($packages) / 5)) {
            throw new RuntimeException(
                "The DMS did not show the status log for {$failed} of ".count($packages).' packages.'
            );
        }
    }

    /** Only ever a page on the DMS we signed in to, whatever the row links to. */
    private function detailUrl(StatusReportPackage $package): ?string
    {
        return preg_match('#/dmsadmin/package/view/(\d+)$#', $package->url, $m)
            ? $this->base().self::PATH.'/view/'.$m[1]
            : null;
    }

    private function base(): string
    {
        return rtrim((string) $this->config->dms_base_url, '/');
    }

    /**
     * One page, tried twice, signing in again if the session has ended.
     *
     * @param  string  $expect  found on the page we asked for and not on the sign-in form
     */
    private function get(string $url, string $expect, array $query = []): string
    {
        $why = '';
        for ($try = 1; $try <= 2; $try++) {
            if (microtime(true) > $this->deadline) {
                throw new RuntimeException('The DMS was too slow: the report was not read within '
                    .intdiv(self::BUDGET_SECONDS, 60).' minutes.');
            }

            Sleep::for($try === 1 ? self::PAUSE_MS : 5000)->milliseconds();

            try {
                $res = $this->session->timeout(120)->get($url, $query ?: null);
            } catch (ConnectionException) {
                $why = 'The DMS did not answer in time.';

                continue;
            }

            if (! $res->successful()) {
                $why = 'The DMS answered with HTTP '.$res->status().'.';

                continue;
            }

            if (str_contains($res->body(), 'name="password"') && ! str_contains($res->body(), $expect)) {
                $why = 'The DMS signed us out.';
                $this->session = $this->panel->openSession($this->config);

                continue;
            }

            return $res->body();
        }

        throw new StatusReportPageException($why);
    }
}

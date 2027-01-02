<?php

namespace App\Services\Vendors\Parcels;

use App\Models\Company;
use App\Services\Dms\Invoices\CashoutsFromInvoices;
use App\Services\Dms\LabelEntry\DmsForm;
use App\Services\Dms\Parcels\ParcelPage;
use App\Services\Dms\StatusReport\StatusReportPackage;
use App\Services\Dms\StatusReport\StatusReportParser;
use App\Services\Dms\VendorName;
use App\Services\Vendors\ParcelsForSupport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * A vendor's parcels, and everything the DMS has on one, for the marketing site.
 *
 * Asked of the DMS when somebody opens it, shown, and not kept: customers' names
 * and numbers are in it. Only one is read at a time, because several requests at
 * once have taken the panel down. Reads only.
 */
class ParcelsForMarketing
{
    public const PAGE = 50;

    public const MOST_DAYS = 366;

    private const ANSWER_SECONDS = 25;

    /** How long a second person waits for the first one's reading to end. */
    private const WAIT_SECONDS = 20;

    private const VENDORS_KEPT_HOURS = 12;

    public function __construct(private readonly DmsForm $dms, private readonly CodStanding $cod, private readonly ParcelsForSupport $known) {}

    /**
     * @param  list<string>  $vendors  names
     * @return array{parcels: list<array<string, mixed>>, more: bool}
     */
    public function some(Company $company, array $vendors, string $from, string $to, int $page): array
    {
        $zone = $company->timezoneName();

        return $this->alone($company, function () use ($company, $vendors, $from, $to, $page, $zone) {
            $wanted = array_flip(array_map(VendorName::key(...), $vendors));
            $ids = array_keys(array_filter($this->vendorIds($company), fn (string $name) => isset($wanted[VendorName::key($name)])));
            if ($ids === []) {
                throw new RuntimeException('The DMS has no vendor with this name.');
            }
            $rows = [];
            $more = false;
            foreach ($ids as $id) {
                $some = $this->dms->somePage((string) $id, CarbonImmutable::parse($from, $zone), CarbonImmutable::parse($to, $zone), $page, self::PAGE);
                $more = $more || count($some) >= self::PAGE;
                array_push($rows, ...$some);
            }
            // The panel's filters fall open now and then, so each row's own shop decides.
            $rows = array_values(array_filter($rows, fn (StatusReportPackage $p) => isset($wanted[VendorName::key($p->vendor)])));

            return ['parcels' => $this->rows($company, $rows), 'more' => $more];
        });
    }

    /**
     * Everything on one parcel. Null when the DMS has none with this number.
     *
     * @return array<string, mixed>|null
     */
    public function one(Company $company, string $number): ?array
    {
        return $this->alone($company, function () use ($company, $number) {
            $row = $this->dms->withNumber($number);
            if ($row === null) {
                return null;
            }
            $page = (new ParcelPage(new \DateTimeZone($company->timezoneName())))->read($this->dms->pageOf($row));
            if ($page === null || strcasecmp($page['number'], $row->tracking) !== 0) {
                throw new RuntimeException('The DMS page of this parcel has changed, so it can\'t be read.');
            }

            return ['parcel' => $this->row($row, $this->cod->ofParcel($company, $row->status, $this->amount($row), $row->vendor, $this->cameBack($page['log'])))]
                + $page + ['read_at' => now()->toIso8601String()];
        });
    }

    /** What accounting knew before, for when the DMS doesn't answer. No customer in it. @return array<string, mixed>|null */
    public function lastKnown(Company $company, string $number): ?array
    {
        return $this->known->find($company->id, [strtoupper($number)])[0] ?? null;
    }

    /**
     * What happened last decides, whatever paperwork came after it.
     *
     * @param  list<array{status: string}>  $log  newest first
     */
    private function cameBack(array $log): bool
    {
        foreach ($log as $entry) {
            $status = StatusReportParser::key($entry['status']);
            if (! preg_match('/^(invoiced|verified)\b/', $status)) {
                return (bool) preg_match('/return|cancel/', $status);
            }
        }

        return false;
    }

    /** @param list<StatusReportPackage> $rows @return list<array<string, mixed>> */
    private function rows(Company $company, array $rows): array
    {
        $invoice = fn (StatusReportPackage $p): ?string => preg_match('/^invoiced\s*#\s*(\d+)$/i', trim($p->status), $m) ? $m[1] : null;
        $standing = [];
        foreach (collect($rows)->groupBy(fn (StatusReportPackage $p) => VendorName::key($p->vendor)) as $key => $same) {
            $standing[$key] = $this->cod->ofInvoices($company, $same->map($invoice)->filter()->unique()->values()->all(), $same[0]->vendor);
        }

        return array_map(function (StatusReportPackage $p) use ($company, $invoice, $standing) {
            $amount = $this->amount($p);
            $n = $invoice($p);
            $cod = $n !== null && $amount > 0
                ? ['amount' => $amount] + ($standing[VendorName::key($p->vendor)][$n] ?? ['state' => 'unknown', 'invoice' => $n, 'paid_on' => null, 'note' => 'Accounting has no cashout for this invoice, and its DMS mark was not read.'])
                : $this->cod->ofParcel($company, $p->status, $amount, $p->vendor);

            return $this->row($p, $cod);
        }, $rows);
    }

    private function row(StatusReportPackage $p, array $cod): array
    {
        return [
            'number' => $p->tracking, 'vendor' => VendorName::withoutBranch($p->vendor), 'area' => $p->area, 'status' => trim((string) preg_replace('/\s+/u', ' ', $p->status)),
            'made_on' => $p->createdAt?->format('Y-m-d'), 'customer' => $p->customer, 'phone' => $p->phone, 'address' => $p->address, 'cod' => $cod,
        ];
    }

    private function amount(StatusReportPackage $p): float
    {
        return round((float) str_replace([',', ' '], '', $p->amount), 2);
    }

    /** @return array<array-key, string> the DMS's id => name */
    private function vendorIds(Company $company): array
    {
        return Cache::remember("marketing:dms-vendors:{$company->id}", now()->addHours(self::VENDORS_KEPT_HOURS), fn () => $this->dms->lists()['vendors']);
    }

    private function alone(Company $company, \Closure $read): mixed
    {
        if (! config('services.dms.live_sync')) {
            throw new RuntimeException('Reading the DMS is switched off in accounting.');
        }
        $config = CashoutsFromInvoices::courierConfig($company->id) ?? throw new RuntimeException('The DMS connection is not set up in accounting.');
        try {
            return Cache::lock("marketing:parcels:{$company->id}", 120)->block(self::WAIT_SECONDS, function () use ($config, $read) {
                $this->dms->hurry(self::ANSWER_SECONDS)->open($config);

                return $read();
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException('Somebody else is opening a parcel right now. Try again in a moment.');
        }
    }
}

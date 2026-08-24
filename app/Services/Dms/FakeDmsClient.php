<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;
use App\Models\DmsVendorAccount;
use Carbon\CarbonImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * A DMS that isn't there — generates plausible packages instead of calling one.
 *
 * For local demos and manual QA of the vendor/package pipeline before the real
 * API contract is confirmed. Everything downstream (storage, vendor ledgers,
 * reconciliation, posting) runs its normal code path; only the source of the
 * rows is fake, so what you see locally is what the real sync will do.
 *
 * Enabled with DMS_CLIENT=fake. Refuses to run in production — seeding a live
 * company's books with invented COD would be considerably worse than a failed
 * sync.
 *
 * Output is deterministic for a given date: the same date always produces the
 * same packages, so re-running a sync is idempotent in the same way a real
 * re-fetch would be, and a demo can be repeated.
 */
class FakeDmsClient implements DmsVendorClient
{
    private const VENDORS = [
        ['ref' => 'V-1001', 'name' => 'Girliyapa Clothing'],
        ['ref' => 'V-1002', 'name' => 'Amit Store'],
        ['ref' => 'V-1003', 'name' => 'Himalayan Organics'],
        ['ref' => 'V-1004', 'name' => 'Kathmandu Kicks'],
    ];

    private const RIDERS = ['Ram Bahadur', 'Sita Gurung', 'Bikash Tamang'];

    private const CUSTOMERS = [
        ['Sita Rai', '9801000001', 'Baneshwor, Kathmandu'],
        ['Hari Thapa', '9801000002', 'Patan Dhoka, Lalitpur'],
        ['Nabin Shrestha', '9801000003', 'Bhaktapur Durbar Square'],
        ['Anjali Karki', '9801000004', 'Maharajgunj, Kathmandu'],
        ['Prakash Lama', '9801000005', 'Thamel, Kathmandu'],
        ['Sunita Magar', '9801000006', 'Pulchowk, Lalitpur'],
    ];

    private const STATUSES = ['Delivered', 'Delivered', 'Delivered', 'Delivered', 'In Transit', 'Returned'];

    /** Packages generated per day. */
    private const PER_DAY = 18;

    public function __construct()
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'FakeDmsClient must never run in production. Unset DMS_CLIENT=fake.'
            );
        }
    }

    public function fetchDeliveries(DmsSyncConfig $config, string $date): array
    {
        return array_values(array_filter(array_map(
            DmsDeliveryRecord::fromPackage(...),
            $this->fetchPackages($config, $date, $date),
        )));
    }

    public function fetchVendors(DmsSyncConfig $config): array
    {
        return array_map(
            fn (array $v) => new DmsVendorRecord(ref: $v['ref'], name: $v['name']),
            self::VENDORS,
        );
    }

    public function fetchPackages(
        DmsSyncConfig $config,
        string $from,
        string $to,
        ?DmsVendorAccount $vendor = null,
    ): array {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        $packages = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $packages = array_merge($packages, $this->packagesForDay($day, $config));
        }

        if ($vendor) {
            $wanted = mb_strtolower(trim($vendor->vendor_name));
            $packages = array_values(array_filter(
                $packages,
                fn (DmsPackageRecord $p) => mb_strtolower(trim($p->vendorName)) === $wanted,
            ));
        }

        return $packages;
    }

    /** @return DmsPackageRecord[] */
    private function packagesForDay(CarbonImmutable $day, DmsSyncConfig $config): array
    {
        $date = $day->toDateString();

        // Seeded off the date so a re-fetch returns the same day, the same way
        // a real DMS would.
        $rng = new Randomizer(new Mt19937(crc32($date)));

        $packages = [];
        for ($i = 1; $i <= self::PER_DAY; $i++) {
            $vendor = self::VENDORS[$rng->getInt(0, count(self::VENDORS) - 1)];
            $customer = self::CUSTOMERS[$rng->getInt(0, count(self::CUSTOMERS) - 1)];
            $status = self::STATUSES[$rng->getInt(0, count(self::STATUSES) - 1)];
            $delivered = $status === 'Delivered';

            $packages[] = new DmsPackageRecord(
                packageNumber: sprintf('PKG-%s-%03d', $day->format('ymd'), $i),
                // The shop's own order number, travelling on the parcel — the
                // only thing that lets a settlement line be joined to an order.
                orderRef: sprintf('ORD-%s-%03d', $day->format('ymd'), $i),
                vendorName: $vendor['name'],
                vendorRef: $vendor['ref'],
                customerName: $customer[0],
                customerPhone: $customer[1],
                customerAddress: $customer[2],
                branch: $config->branch_name ?: 'Head Office',
                packageType: $rng->getInt(0, 4) === 0 ? 'Prepaid' : 'COD',
                status: $status,
                // Round hundreds, the way real COD amounts tend to land.
                codAmount: (float) ($rng->getInt(3, 60) * 100),
                deliveryCharge: (float) ($rng->getInt(1, 3) * 50),
                riderName: self::RIDERS[$rng->getInt(0, count(self::RIDERS) - 1)],
                riderRef: null,
                createdDate: $day->subDay()->toDateString(),
                // Only a delivered package carries a delivery date — that is
                // the signal the whole COD pipeline keys off.
                deliveryDate: $delivered ? $date : null,
                raw: ['generated' => true, 'seed' => $date],
            );
        }

        return $packages;
    }
}

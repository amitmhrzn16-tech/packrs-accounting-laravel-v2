<?php

namespace App\Services\Dms;

/**
 * Normalised DMS package row — one physical package, with its vendor, customer
 * and COD detail.
 *
 * This is the finer-grained sibling of {@see DmsDeliveryRecord}, which collapses
 * a day into one row per vendor+rider. Everything downstream works against this
 * shape, so no part of the sync depends on the DMS's raw JSON or, in the
 * scraping driver's case, its table layout.
 *
 * `raw` carries the untouched source row so a field nobody anticipated is still
 * recoverable from the database without re-fetching it from the DMS.
 */
class DmsPackageRecord
{
    public function __construct(
        public readonly string $packageNumber,
        public readonly string $vendorName,
        public readonly ?string $vendorRef = null,
        /**
         * The vendor's own order number, as carried on the parcel. This is the
         * only thing that lets a shop join a settlement line back to the order
         * that raised it, so it is worth chasing even when the DMS is vague
         * about which field holds it.
         */
        public readonly ?string $orderRef = null,
        public readonly ?string $customerName = null,
        public readonly ?string $customerPhone = null,
        public readonly ?string $customerAddress = null,
        public readonly ?string $branch = null,
        public readonly ?string $packageType = null,
        public readonly ?string $status = null,
        public readonly float $codAmount = 0.0,
        public readonly ?float $deliveryCharge = null,
        public readonly ?string $riderName = null,
        public readonly ?string $riderRef = null,
        public readonly ?string $createdDate = null,   // Y-m-d
        public readonly ?string $deliveryDate = null,  // Y-m-d, null until delivered
        public readonly array $raw = [],
        /**
         * Y-m-d. For a parcel still out (Ready to Deliver, Postponed and the
         * like): the day the DMS last changed it, which is the day it was put
         * into that status unless somebody edited it since.
         */
        public readonly ?string $statusDate = null,
    ) {}

    /**
     * Statuses that mean the parcel arrived and its COD was collected.
     * Verified and Invoiced are what the office turns Delivered into.
     */
    private const DELIVERED_STATUSES = ['delivered', 'verified', 'invoiced'];

    /**
     * Whether this package's COD has actually been collected.
     *
     * A delivery date is the structural signal — an undelivered package carries
     * a COD amount too, and counting those would inflate both the rider's
     * expected collection and the vendor's payable.
     *
     * The status counts as well, because not every report carries a delivery
     * date. All Packages does not have that column at all: it says "Delivered"
     * in words and dates the row by when it was created. Reading only the date
     * there would file every delivered parcel as still in flight, which is the
     * same COD counted as owing and never collected.
     */
    public function isDelivered(): bool
    {
        return $this->deliveryDate !== null
            || in_array($this->statusLabel(), self::DELIVERED_STATUSES, true);
    }

    /**
     * The status as a word, without whatever the panel hangs off it.
     *
     * It appends a reference to some of them — "Invoiced # 24638" — and pads
     * the cell across several lines. Three places in the scraper stripped that
     * and this did not, so a row reading "Delivered # 24638" was kept as a
     * package and then never counted as a delivered one: the parcel present,
     * its COD absent, and no error anywhere.
     *
     * One normalisation, so the two answers cannot disagree.
     */
    public function statusLabel(): string
    {
        return mb_strtolower($this->statusText());
    }

    /**
     * The same, in the panel's own capitals — for saying it back to a person.
     *
     * Comparing wants one case and reporting wants the other, and a message
     * that lowercases the panel's wording reads like our word rather than its.
     */
    public function statusText(): string
    {
        $status = explode('#', (string) $this->status)[0];

        return trim((string) preg_replace('/\s+/u', ' ', $status));
    }

    /** The number the panel hangs off "Invoiced # 24638"; null for any other status. */
    public function invoiceNumber(): ?string
    {
        return $this->statusLabel() === 'invoiced' && preg_match('/#\s*(\d{1,40})(?!\d)/', (string) $this->status, $found)
            ? $found[1]
            : null;
    }

    /**
     * The same package, attributed to the vendor whose report it came from.
     *
     * A report scoped to one vendor has no reason to print a Vendor Name
     * column, and this panel's does not. The rows are still that vendor's —
     * the login says so — but nothing on the row says it, so it is said here
     * rather than left blank for a name filter to reject.
     */
    public function forVendor(string $vendorName): self
    {
        return new self(
            packageNumber: $this->packageNumber,
            vendorName: $vendorName,
            vendorRef: $this->vendorRef,
            orderRef: $this->orderRef,
            customerName: $this->customerName,
            customerPhone: $this->customerPhone,
            customerAddress: $this->customerAddress,
            branch: $this->branch,
            packageType: $this->packageType,
            status: $this->status,
            codAmount: $this->codAmount,
            deliveryCharge: $this->deliveryCharge,
            riderName: $this->riderName,
            riderRef: $this->riderRef,
            createdDate: $this->createdDate,
            deliveryDate: $this->deliveryDate,
            raw: $this->raw,
            statusDate: $this->statusDate,
        );
    }

    /**
     * The same package, with the rider it was with.
     *
     * All Packages has no rider column; the rider is the search filter that
     * selected the row, so it is said here rather than left blank.
     */
    public function forRider(string $riderName): self
    {
        return new self(
            packageNumber: $this->packageNumber,
            vendorName: $this->vendorName,
            vendorRef: $this->vendorRef,
            orderRef: $this->orderRef,
            customerName: $this->customerName,
            customerPhone: $this->customerPhone,
            customerAddress: $this->customerAddress,
            branch: $this->branch,
            packageType: $this->packageType,
            status: $this->status,
            codAmount: $this->codAmount,
            deliveryCharge: $this->deliveryCharge,
            riderName: $riderName,
            riderRef: $this->riderRef,
            createdDate: $this->createdDate,
            deliveryDate: $this->deliveryDate,
            raw: $this->raw,
        );
    }

    /**
     * The same package, with the date it was delivered on filled in.
     *
     * All Packages has no delivery-date column, so when a search is scoped to a
     * single delivery date every row it returns was delivered on that date and
     * the range itself is the answer. Kept as a copy because the record is
     * readonly, and because a record that has a real delivery date already
     * should never have it overwritten by a range.
     */
    public function deliveredOn(string $date): self
    {
        return new self(
            packageNumber: $this->packageNumber,
            vendorName: $this->vendorName,
            vendorRef: $this->vendorRef,
            orderRef: $this->orderRef,
            customerName: $this->customerName,
            customerPhone: $this->customerPhone,
            customerAddress: $this->customerAddress,
            branch: $this->branch,
            packageType: $this->packageType,
            status: $this->status,
            codAmount: $this->codAmount,
            deliveryCharge: $this->deliveryCharge,
            riderName: $this->riderName,
            riderRef: $this->riderRef,
            createdDate: $this->createdDate,
            deliveryDate: $this->deliveryDate ?? $date,
            raw: $this->raw,
            statusDate: $this->statusDate,
        );
    }

    /** The same package, with the day the DMS last changed its status. */
    public function statusChangedOn(string $date): self
    {
        return new self(...array_merge(get_object_vars($this), ['statusDate' => $date]));
    }

    /** The date this package belongs to for reconciliation purposes. */
    public function effectiveDate(): ?string
    {
        return $this->deliveryDate ?? $this->createdDate;
    }
}

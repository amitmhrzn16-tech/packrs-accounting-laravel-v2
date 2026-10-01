<?php

namespace App\Services\Dms;

/**
 * One line of the DMS panel's COD report.
 *
 * Every column the report is known to carry is optional except the package
 * number, because this is scraped from a page whose layout is not ours and the
 * honest answer to "is there a charge column" is "whatever today's report has".
 *
 * `raw` keeps the whole row as the panel served it, header text to cell text.
 * That is deliberate: a column this mapping does not recognise is still worth
 * having, and without it a layout change loses data that was successfully
 * fetched. It is also what lets somebody see what the report actually said
 * without a second round trip to the panel.
 */
final class DmsCodReportRow
{
    /**
     * @param  array<string, string>  $raw  header text => cell text, as served
     */
    public function __construct(
        public readonly string $packageNo,
        public readonly ?string $vendorName = null,
        public readonly ?string $date = null,
        public readonly ?string $status = null,
        public readonly ?float $codAmount = null,
        public readonly ?float $charge = null,
        public readonly ?float $netAmount = null,
        public readonly ?string $customer = null,
        public readonly ?string $branch = null,
        public readonly array $raw = [],
    ) {}

    /**
     * What the vendor is owed for this line.
     *
     * The report's own net column where it has one, because that is the
     * panel's figure and ours is a derivation of it. Only computed from COD
     * minus charge when the report does not state it — and never guessed when
     * there is no COD amount either, since zero and unknown are different
     * facts and booking one as the other is how a position quietly understates.
     */
    public function net(): ?float
    {
        if ($this->netAmount !== null) {
            return $this->netAmount;
        }

        if ($this->codAmount === null) {
            return null;
        }

        return round($this->codAmount - ($this->charge ?? 0), 2);
    }
}

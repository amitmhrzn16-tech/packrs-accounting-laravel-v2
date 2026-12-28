<?php

namespace App\Services\Dms\Invoices;

use App\Models\CashoutInvoiceSetting;
use App\Models\DmsInvoice;

/**
 * Whether the DMS has made the invoice a cashout is for.
 *
 * While cashouts come from DMS invoices, one typed by hand needs its invoice
 * too: without it the COD is not settled in the DMS, and the same money comes
 * again when it is.
 */
class InvoiceLookup
{
    public function __construct(private readonly InvoiceReader $reader) {}

    /** Only where the cashouts are filled from the DMS, and the DMS can be asked. */
    public static function required(string $companyId): bool
    {
        return config('services.dms.live_sync') && CashoutInvoiceSetting::isOn($companyId)
            && CashoutsFromInvoices::courierConfig($companyId) !== null;
    }

    /**
     * The invoices by number: those already read, and the rest asked for live.
     * One the DMS doesn't have is left out. Throws when the DMS doesn't answer.
     *
     * @param  list<string>  $numbers
     * @return array<string, DmsInvoice>
     */
    public function find(string $companyId, array $numbers): array
    {
        $found = DmsInvoice::where('company_id', $companyId)->whereIn('number', $numbers)->whereNull('gone_at')
            ->get()->keyBy('number')->all();
        $config = CashoutsFromInvoices::courierConfig($companyId);
        $rest = array_values(array_diff($numbers, array_map('strval', array_keys($found))));
        if ($rest !== [] && $config !== null) {
            foreach ($this->reader->find($config, $rest) as $number => $row) {
                $found[$number] = new DmsInvoice(['company_id' => $companyId] + $row);
            }
        }

        return $found;
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CreditorEntry extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'creditor_entries';

    protected $fillable = [
        'company_id',
        'vendor_id',
        'date',
        'total_cod_amount',
        'inside_valley_charges',
        'outside_valley_charges',
        'out_of_country_charges',
        'cancellation_charges',
        'additional_charges',
        'additional_charges_label',
        'description',
        'status',
        'collected_date',
        'collected_amount',
        'collected_payment_method',
        'collected_description',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'collected_date' => 'date',
        'total_cod_amount' => 'decimal:2',
        'inside_valley_charges' => 'decimal:2',
        'outside_valley_charges' => 'decimal:2',
        'out_of_country_charges' => 'decimal:2',
        'cancellation_charges' => 'decimal:2',
        'additional_charges' => 'decimal:2',
        'collected_amount' => 'decimal:2',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Net amount the vendor owes us. Sum of all charge buckets, minus
     * any COD we're holding on their behalf — that COD is *our*
     * obligation back to them, so when they settle their charges they
     * effectively offset against the COD we still owe. Negative result
     * means we still owe the vendor on net (our COD obligation > their
     * charges).
     */
    public function totalToCollect(): float
    {
        $charges = (float) $this->inside_valley_charges
            + (float) $this->outside_valley_charges
            + (float) $this->out_of_country_charges
            + (float) $this->cancellation_charges
            + (float) $this->additional_charges;

        return $charges - (float) $this->total_cod_amount;
    }
}

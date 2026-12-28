<?php

namespace App\Models;

use App\Services\Dms\VendorName;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switch for filling cashouts from DMS invoices. Starts off. */
class CashoutInvoiceSetting extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'enabled', 'start_from', 'banking_charge', 'skip_vendors', 'enabled_by',
        'requested_at', 'last_tried_at', 'last_read_at', 'note',
        'bills_enabled', 'bills_from', 'bills_tried_at', 'report_from', 'report_to', 'bills_note',
        'days_tried_at', 'days_learnt_at', 'making_enabled',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'start_from' => 'date:Y-m-d',
        'banking_charge' => 'float',
        'skip_vendors' => 'array',
        'requested_at' => 'datetime',
        'last_tried_at' => 'datetime',
        'last_read_at' => 'datetime',
        'bills_enabled' => 'boolean',
        'bills_from' => 'date:Y-m-d',
        'bills_tried_at' => 'datetime',
        'report_from' => 'date:Y-m-d',
        'report_to' => 'date:Y-m-d',
        'days_tried_at' => 'datetime',
        'days_learnt_at' => 'datetime',
        'making_enabled' => 'boolean',
    ];

    protected $attributes = ['enabled' => false, 'banking_charge' => 10, 'bills_enabled' => false, 'making_enabled' => false];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public static function isOn(string $companyId): bool
    {
        return self::where('company_id', $companyId)->where('enabled', true)->exists();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function skips(string $vendor): bool
    {
        foreach ($this->skip_vendors ?? [] as $name) {
            if (VendorName::same($name, $vendor)) {
                return true;
            }
        }

        return false;
    }
}

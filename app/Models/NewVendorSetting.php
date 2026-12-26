<?php

namespace App\Models;

use App\Services\Vendors\NewVendor\VendorFlow;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switch for making vendors that come from marketing. Starts off. */
class NewVendorSetting extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'mode', 'dms_messages', 'changed_by', 'changed_at', 'choices', 'choices_read_at', 'last_run_at'];

    protected $casts = [
        'dms_messages' => 'boolean',
        'changed_at' => 'datetime',
        'choices' => 'array',
        'choices_read_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    protected $attributes = ['mode' => VendorFlow::OFF, 'dms_messages' => false];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

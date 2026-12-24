<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switch for entering parcels from WhatsApp labels. Starts off. */
class LabelEntrySetting extends Model
{
    use HasUuids;

    public const OFF = 'off';

    /** Reads, decides and compares. Enters nothing. */
    public const PRACTICE = 'practice';

    public const LIVE = 'live';

    protected $fillable = [
        'company_id', 'mode', 'mode_changed_by', 'mode_changed_at', 'branch_id', 'from_location_id', 'max_per_run',
        'form_lists', 'run_requested_at', 'last_run_at', 'last_run_note', 'last_photo_at',
    ];

    protected $casts = [
        'mode_changed_at' => 'datetime',
        'max_per_run' => 'integer',
        'form_lists' => 'array',
        'run_requested_at' => 'datetime',
        'last_run_at' => 'datetime',
        'last_photo_at' => 'datetime',
    ];

    protected $attributes = ['mode' => self::OFF, 'max_per_run' => 40];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    /** @return array<string, string> id => name, from the DMS form: vendors, branches, from or towns */
    public function list(string $which): array
    {
        return $this->form_lists[$which] ?? [];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

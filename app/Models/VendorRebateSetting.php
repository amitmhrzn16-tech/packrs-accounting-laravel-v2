<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A company's rebate amounts, and which months were read from the DMS. Starts off and without an amount. */
class VendorRebateSetting extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'enabled', 'unit', 'steps', 'version', 'readings'];

    protected $casts = ['enabled' => 'boolean', 'steps' => 'array', 'version' => 'integer', 'readings' => 'array'];

    protected $attributes = ['enabled' => false, 'unit' => 'parcel', 'version' => 1];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return array{read_at: ?string, tried_at: ?string, wanted_at: ?string, problem: ?string} */
    public function reading(string $month): array
    {
        return ($this->readings[$month] ?? []) + ['read_at' => null, 'tried_at' => null, 'wanted_at' => null, 'problem' => null];
    }

    /** @param  array<string, ?string>  $change */
    public function note(string $month, array $change): void
    {
        $this->update(['readings' => [$month => $change + $this->reading($month)] + ($this->readings ?? [])]);
    }
}

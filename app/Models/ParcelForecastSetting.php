<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's switch for predicting busy days. Starts off. */
class ParcelForecastSetting extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'enabled', 'note'];

    protected $casts = ['enabled' => 'boolean'];

    protected $attributes = ['enabled' => false];

    public static function for(string $companyId): self
    {
        return self::firstOrNew(['company_id' => $companyId]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentTemplate extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'key', 'name', 'category', 'description',
        'body_html', 'fields', 'presets', 'is_draft', 'is_active', 'created_by',
    ];

    protected $casts = [
        'fields' => 'array',
        'presets' => 'array',
        'is_draft' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * The templates a company can use: the ones it owns, plus the ones shipped
     * with the app.
     *
     * A company's own copy of a key wins over the shipped one, so editing a
     * preset is a company's own business and does not fork the app's.
     */
    public function scopeUsableBy(Builder $query, string $companyId): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

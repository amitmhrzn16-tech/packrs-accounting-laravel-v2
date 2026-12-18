<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntryLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \RuntimeException('Entry logs are immutable and cannot be deleted.');
        });

        static::updating(function () {
            throw new \RuntimeException('Entry logs are immutable and cannot be updated.');
        });
    }

    protected $fillable = [
        'company_id',
        'module',
        'entry_id',
        'action',
        'field_changes',
        'performed_by',
        'performed_by_staff_id',
        'performed_by_type',
        'performed_by_name',
        'via',
        'via_name',
        'notes',
        'created_at',
    ];

    protected $casts = [
        'field_changes' => 'json',
        'created_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function performedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}

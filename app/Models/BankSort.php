<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bank lines sorted as one kind of money in one go. */
class BankSort extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $fillable = [
        'company_id', 'bank_account_id', 'kind', 'label', 'line_count', 'total', 'contra_ids', 'sorted_by',
    ];

    protected $casts = ['total' => 'decimal:2', 'line_count' => 'integer', 'contra_ids' => 'array'];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}

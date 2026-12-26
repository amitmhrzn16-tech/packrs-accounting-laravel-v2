<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One match, confirmed by a person or marked by itself when it was certain: the statement lines on one side, the entries on the other. */
class BankMatch extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'bank_matches';

    protected $fillable = [
        'company_id', 'bank_account_id', 'kind', 'label',
        'bank_total', 'entry_total', 'difference', 'note', 'confirmed_by', 'automatic',
    ];

    protected $casts = [
        'bank_total' => 'decimal:2',
        'entry_total' => 'decimal:2',
        'difference' => 'decimal:2',
        'automatic' => 'boolean',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(BankMatchEntry::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}

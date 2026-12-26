<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankTransaction extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'import_batch_id',
        'bank_account_id',
        'date',
        'description',
        'debit',
        'credit',
        'balance',
        'is_matched',
        'matched_txn_id',
        'match_confidence',
        'bank_match_id',
        'bank_sort_id',
        'by_hand',
    ];

    protected $casts = [
        'date' => 'date',
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
        'balance' => 'decimal:2',
        'is_matched' => 'boolean',
        'by_hand' => 'boolean',
        'match_confidence' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    /** The match a person confirmed for it, when it is more than one income or expense. */
    public function bankMatch(): BelongsTo
    {
        return $this->belongsTo(BankMatch::class);
    }

    public function matchedTransaction()
    {
        return $this->belongsTo(Transaction::class, 'matched_txn_id', 'id');
    }
}

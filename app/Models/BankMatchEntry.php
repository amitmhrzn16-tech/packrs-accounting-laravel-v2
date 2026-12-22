<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry a bank match covers. `entry_type` is one of BankMatchService::KINDS
 * and `entry_id` the row in that kind's own table.
 */
class BankMatchEntry extends Model
{
    public $timestamps = false;

    protected $fillable = ['bank_match_id', 'entry_type', 'entry_id'];

    public function bankMatch(): BelongsTo
    {
        return $this->belongsTo(BankMatch::class);
    }
}

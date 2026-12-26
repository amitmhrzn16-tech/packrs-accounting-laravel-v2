<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something a client raised in its WhatsApp group: the kind and the time, not the words. */
class GroupProblem extends Model
{
    use HasUuids;

    /** As the marketing site knows them (its App\Support\ProblemWords). */
    public const KINDS = ['cod', 'pickup', 'where', 'damage', 'wrong', 'return', 'complaint'];

    protected $fillable = ['company_id', 'label_client_id', 'kind', 'times', 'said_at', 'parcels'];

    protected $casts = ['times' => 'integer', 'said_at' => 'datetime', 'parcels' => 'array'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(LabelClient::class, 'label_client_id');
    }
}

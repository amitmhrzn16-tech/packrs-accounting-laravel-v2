<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    use HasUuids;

    protected $fillable = [
        'sender_id',
        'recipient_id',
        'company_id',
        'content',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // The column is `content`, but the API/clients use `message`. Expose it so
    // responses include `message` without renaming the column.
    protected $appends = ['message'];

    public function getMessageAttribute(): ?string
    {
        return $this->content;
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}

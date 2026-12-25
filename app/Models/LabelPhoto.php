<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A WhatsApp photo that was looked at. The picture itself is never stored. */
class LabelPhoto extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'label_client_id', 'photo_key', 'file_hash', 'posted_at', 'labels', 'sent'];

    protected $casts = ['posted_at' => 'datetime', 'labels' => 'integer', 'sent' => 'array'];
}

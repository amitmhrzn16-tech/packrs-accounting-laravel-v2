<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use HasUuids;

    protected $fillable = [
        'entity_type',
        'entity_id',
        'company_id',
        'url',
        'disk',
        'path',
        'file_name',
        'file_size',
        'file_type',
        'created_by_id',
        'created_by_staff_id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // Internal storage details — never leak the on-disk location to clients.
    protected $hidden = [
        'disk',
        'path',
    ];

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * A URL the client can actually open. Files stored on the private `local`
     * disk get a short-lived signed URL (the signature is the capability, so
     * it works for both cookie and Bearer-token clients without leaking the
     * file publicly). Legacy rows that only have a public `url` fall back to it.
     */
    public function resolveDownloadUrl(): ?string
    {
        if ($this->disk === 'local' && $this->path) {
            return Storage::disk('local')->temporaryUrl($this->path, now()->addHours(2));
        }

        return $this->url;
    }
}

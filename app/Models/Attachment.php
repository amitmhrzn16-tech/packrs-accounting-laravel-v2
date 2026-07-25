<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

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
        'content_hash',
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
     * A URL the client can actually open. Files on the private disk get a
     * short-lived signed URL to the dedicated /api/files download route (the
     * signature is the capability, so it works for both cookie and Bearer
     * clients without leaking the file). We deliberately DON'T use the local
     * disk's /storage/{path} temporaryUrl here: the SPA catch-all route
     * (`/{any}` where any='.*') swallows /storage paths and returns index.html
     * instead of the file. Legacy rows with only a public `url` fall back to it.
     */
    public function resolveDownloadUrl(): ?string
    {
        if ($this->disk && $this->path) {
            return URL::temporarySignedRoute(
                'attachments.download',
                now()->addHours(2),
                ['attachment' => $this->id],
            );
        }

        return $this->url;
    }
}

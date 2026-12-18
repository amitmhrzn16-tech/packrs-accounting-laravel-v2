<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BiometricPunch extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'device_id', 'device_user_id', 'punched_at', 'staff_id',
        'photo_path', 'clip_path', 'media_missing_reason', 'media_received_at',
    ];

    protected $hidden = ['photo_path', 'clip_path'];

    protected $appends = ['has_photo', 'has_clip'];

    protected $casts = [
        'punched_at' => 'datetime:Y-m-d H:i:s',
        'media_received_at' => 'datetime',
    ];

    public function getHasPhotoAttribute(): bool
    {
        return (bool) $this->photo_path;
    }

    public function getHasClipAttribute(): bool
    {
        return (bool) $this->clip_path;
    }

    public function device()
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}

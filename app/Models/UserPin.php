<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UserPin extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'pin_hash', 'is_set'];

    protected $hidden = ['pin_hash'];

    protected $casts = ['is_set' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}

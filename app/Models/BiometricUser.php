<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BiometricUser extends Model
{
    use HasUuids;

    protected $fillable = ['company_id', 'device_id', 'device_user_id', 'name', 'staff_id'];

    public function device()
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}

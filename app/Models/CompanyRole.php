<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyRole extends Model
{
    protected $fillable = [
        'company_id',
        'key',
        'label',
        'is_system',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];
}

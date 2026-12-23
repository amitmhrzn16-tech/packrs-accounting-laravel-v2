<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One vendor phone's conversation with the company. */
class VendorChat extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'phone', 'vendor_name', 'last_in_at', 'staff_at', 'needs_person_at', 'needs_person_why', 'stopped_at',
    ];

    protected $casts = [
        'last_in_at' => 'datetime',
        'staff_at' => 'datetime',
        'needs_person_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    public function handOver(string $why): void
    {
        $this->update([
            'needs_person_at' => $this->needs_person_at ?? now(),
            'needs_person_why' => mb_substr($why, 0, 250),
        ]);
    }
}

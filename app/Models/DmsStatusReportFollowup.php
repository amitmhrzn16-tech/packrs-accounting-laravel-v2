<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A parcel the last status report left as Call Not Received, Postponed or Cancelled. */
class DmsStatusReportFollowup extends Model
{
    use HasUuids;

    protected $fillable = ['report_id', 'tracking', 'status', 'set_by', 'url', 'since'];

    protected $casts = ['since' => 'datetime'];
}

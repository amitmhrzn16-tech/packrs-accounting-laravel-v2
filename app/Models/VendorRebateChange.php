<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One change of a rebate amount: who, in accounting or marketing, and from what to what. */
class VendorRebateChange extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'vendor_name', 'was', 'now', 'changed_by', 'changed_in'];
}

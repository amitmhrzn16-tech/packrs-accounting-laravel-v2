<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One call made with a vendor's key: which tool, and how it ended. Never what was asked or answered. */
class VendorKeyUse extends Model
{
    public const UPDATED_AT = null;

    public const KEEP_DAYS = 90;

    protected $fillable = ['vendor_key_id', 'tool', 'outcome', 'ip'];
}

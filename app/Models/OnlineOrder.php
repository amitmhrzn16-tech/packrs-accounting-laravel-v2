<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One order in a shop's sheet. */
class OnlineOrder extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'tab', 'order_key', 'sheet_row', 'ordered_on', 'customer', 'phone_ends', 'goods', 'online', 'cod',
        'status', 'cod_state', 'invoice_no', 'cod_paid_at', 'cod_paid_by', 'refund_noted', 'refund_hint',
    ];

    protected $casts = [
        'ordered_on' => 'date', 'phone_ends' => 'array', 'online' => 'float', 'cod' => 'float', 'cod_paid_at' => 'datetime',
        'refund_noted' => 'boolean', 'refund_hint' => 'float',
    ];
}

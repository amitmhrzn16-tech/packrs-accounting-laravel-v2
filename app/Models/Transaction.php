<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Transaction extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected $fillable = [
        'company_id', 'type', 'amount', 'category_id', 'particulars',
        'date', 'payment_method', 'reference_no', 'attachment_url',
        'is_reconciled', 'bank_account_id', 'bank_txn_id',
        'created_by_id', 'source', 'source_id', 'status',
        'approved_by',
        'approved_at',
        'staff_id',
        'vehicle_id',
        'vendor_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'date' => 'date',
        'is_reconciled' => 'boolean',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function comments()
    {
        return $this->hasMany(TransactionComment::class);
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'entity');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    /** The supplier an expense was paid to. Null for expenses with no vendor. */
    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    /** Fixed asset (typically a vehicle) this expense is attributed to. */
    public function vehicle()
    {
        return $this->belongsTo(FixedAsset::class, 'vehicle_id');
    }
}
